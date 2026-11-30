<?php

declare(strict_types=1);

namespace app\common\service\security;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\http\DnsResolverInterface;
use app\common\service\http\SystemDnsResolver;
use app\common\util\ClientIp;
use app\common\util\Clock;
use think\Cache;
use think\cache\Driver;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * IP 封禁的创建/解封/查询/生效判断（阶段 17「监控与安全」计划任务包
 * 17D，取舍 5/6）。
 *
 * **`ip_block` 表只用于审计与管理端查询**（`GET /admin/ip-blocks`、
 * 验收标准 7），**不是放行判定的兜底数据源**。放行判定（`isBlocked()`/
 * `isWhitelisted()`/`isThrottled()`）的唯一数据源是 Valkey：正常情况下
 * 读 Valkey 判定，**Valkey 不可达时同样不查库**，直接 fail-open 放行——
 * 不存在"Valkey 挂了就退回查库"这一层。也就是说 Valkey 故障期间，
 * `ip_block` 表里记着的封禁对当前请求完全不生效，`IpAccessGuard::
 * handle()` 也不做任何补偿性查库。这条边界要看清楚：下面第 2 点解释的
 * 是"为什么不做查库兜底"，不是"查库兜底存在、只是有延迟"。
 *
 * ** 补充**：表仍不是请求路径上的判定兜底，但提供了一条**从表重建 Valkey 的路径**
 * （`syncActiveFromDb()`，命令 `security:ip-block-sync`，每小时一次）。对会过期的自动封禁，Valkey 丢了
 * 可以接受；对永久名单（v10 `black_ip_list` 迁移而来、手动 `permanent`），Valkey 重启/清库后会静默失效，
 * 所以需要这条重建路径，并在迁移完成后手动跑一次。
 *
 * **取舍 6 落地的分工**：封禁的"活跃"状态存 Valkey（带 TTL，
 * `security:ip_block:<id>` + 索引集合 `security:ip_block:active_ids`），
 * `ip_block` 表是持久事件记录——两者是"热路径用 Valkey、审计用 DB"的
 * 分工，不是"Valkey 为主、DB 为备"的主备关系。
 *
 * **Valkey 故障时的选择：fail-open（放行），且不查库兜底**。
 * `isBlocked()` 在 Valkey 不可达时捕获异常、记一条 warning、返回"未
 * 封禁"，不阻塞请求。理由（详见交付报告）：
 * 1. 本类的调用方 `app\common\middleware\IpAccessGuard` 是全局中间件，
 *    覆盖 web/api/admin 全部请求——一旦 fail-closed（Valkey 不可达时
 *    拒绝或抛 500），会把"是否封禁未知"直接放大成"全站不可用"，这正是
 *    阶段 17 已经返工过三次的"依赖故障放大"陷阱在封禁场景下的翻版。
 * 2. **不做"退回查库判断"的折中方案**：那意味着覆盖全站的这条全局
 *    中间件，在 Valkey 故障期间要把每一个写入类请求都改成同步查一次
 *    DB——故障期间本来就紧张的数据库连接池会因此被这条新增的全局
 *    中间件进一步加压，而收益（防止短暂窗口内的滥用）并不确定。
 * 3. 攻击者要利用这个 fail-open 窗口需要先打挂 Valkey；而
 *    `AdminAuthService` 的登录/token 校验同样依赖 Valkey，Valkey 不可达
 *    时后台登录本身已经不可用（拿不到新 token，已有 token 校验也会因为
 *    读不到 `auth:admin:*` 而失败）——也就是说这个窗口并不会新打开一个
 *    "未授权者可以为所欲为"的通道，能利用它的前提（先让 Valkey 不可达）
 *    本身已经让站点大部分写入功能瘫痪，边际新增风险有限，而 fail-closed
 *    的确定性代价（全站 500）更大。
 * 4. `ip_block` 表仍然完整、可查询（验收标准 7），Valkey 恢复后封禁语义
 *    立即恢复；这只是放行判定的一个短暂降级窗口，不是数据丢失，也不是
 *    审计能力的降级——审计查询本来就不依赖 Valkey。
 */
final class IpBlockService
{
    private const ACTIVE_SET_KEY = 'security:ip_block:active_ids';
    private const ENTRY_PREFIX   = 'security:ip_block:';

    /**
     * 永久封禁在 `expires_at` 里的哨兵值：不改列的可空性，
     * `SecurityPruneService` 的 `expires_at < 现在` 与 `adminList()` 的 `expires_at > 现在` 对它天然成立。
     */
    public const PERMANENT_EXPIRES_AT = '9999-12-31 23:59:59';

    /** 旧版 Valkey 键没有 `source` 字段时按 `auto` 处理（只拦写请求，不会把旧自动封禁升级成整站封禁）。 */
    private const LEGACY_ENTRY_SOURCE = 'auto';

    public function __construct(
        private readonly Cache $cache,
        private readonly ConfigService $configService,
        private readonly Clock $clock,
        private readonly DnsResolverInterface $dnsResolver = new SystemDnsResolver(),
    ) {
    }

    /**
     * 白名单判断（取舍 5：「白名单内地址永不被自动封禁」）——本仓库把这条
     * 同时用来约束**手动**封禁（见 `create()`），理由见该方法文档
     * 「取舍 5 的更强解读」一节。
     *
     * 除了直接匹配（`$ipOrCidr` 本身落在某条白名单网段内），还反向检查
     * 白名单每一项的网络地址（单地址项即其本身）是否落在 `$ipOrCidr` 这个
     * 待封禁网段内——防止用一个覆盖面很宽的网段（如误填 `0.0.0.0/0`）把
     * 白名单地址一并封掉。两个 CIDR 有交集当且仅当一个包含另一个，即较大者
     * 包含较小者的网络地址，所以正反两向合起来覆盖全部重叠情形。
     * 起出厂白名单全是网段（`127.0.0.0/8` 等），反向检查必须覆盖网段项，
     * 否则 `0.0.0.0/0` 不再被拦。
     */
    /**
     * @param array<int, string>|null $whitelist 调用方已读到的 `security.anomaly_ip_whitelist`（：`IpAccessGuard` 每请求读一次
     *                                           `security` 配置并复用，不再在这里重复读）；`null` 时自己读
     */
    public function isWhitelisted(string $ipOrCidr, ?array $whitelist = null): bool
    {
        $address = self::representativeAddress($ipOrCidr);
        $whitelist ??= $this->whitelist();

        if (ClientIp::ipInList($address, $whitelist)) {
            return true;
        }

        foreach ($whitelist as $entry) {
            if (ClientIp::ipMatches(self::representativeAddress($entry), $ipOrCidr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 手动创建封禁（`POST /admin/ip-blocks`）与自动创建（`AnomalyDetector`）
     * 的共同入口。
     *
     * **取舍 5 的更强解读**：白名单同时挡住手动封禁，不仅挡自动封禁——
     * 计划原文「白名单内地址永不被自动封禁」字面只说了自动路径，但手动
     * 封禁自己当前所在的回环/内网地址（例如通过 SSH 隧道访问后台的
     * 管理员误封 `127.0.0.1`）造成的后果与自动封禁完全相同：由于封禁只
     * 作用于写入类端点（见 `app\common\middleware\IpAccessGuard`），
     * 管理员自己发起的 `DELETE /admin/ip-blocks/:id`（解封）本身也是一次
     * 写入类请求，会被同一条封禁挡住——形成自己把自己锁死、且无法通过
     * 本系统自愈的场景，与取舍 5 警惕的后果完全一致。放开手动通道等于
     * 留了一个绕过取舍 5 的后门，因此本类对两条路径用同一份白名单检查，
     * 详见交付报告「取舍 5 四条」一节的实测。
     *
     * `$permanent`：永久封禁，`expires_at` 取 {@see PERMANENT_EXPIRES_AT}、Valkey 键不设 TTL；
     * 与 `$durationSeconds` 互斥（同给抛 `validation_failed`）。
     *
     * @return array<string, mixed>
     *
     * **自身与站点保护**：手动封禁时，目标等于或包含
     * `$operatorIp`（控制器传入的当前请求客户端 IP，本类不读全局请求）→ `ip_block_self`；等于或包含
     * `site.url` 的 host 解析出的任一 IP → `ip_block_site`，解析为空不拦（同 v10 `@gethostbynamel` 失败放行）。
     * v10 只有手动封禁，自动封禁（`AnomalyDetector`）不做这两项检查。
     *
     * @throws ApiException validation_failed（格式非法/permanent 与 duration 同给）/ ip_whitelisted / ip_block_self / ip_block_site
     */
    public function create(string $ipOrCidr, string $reason, string $source, string $createdBy, ?int $durationSeconds = null, bool $permanent = false, ?string $operatorIp = null): array
    {
        if ($permanent && $durationSeconds !== null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!self::isValidIpOrCidr($ipOrCidr)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!in_array($source, ['auto', 'manual'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($this->isWhitelisted($ipOrCidr)) {
            throw new ApiException(ErrorCode::IpWhitelisted);
        }

        if ($source === 'manual') {
            if ($operatorIp !== null && $operatorIp !== '' && ClientIp::ipMatches($operatorIp, $ipOrCidr)) {
                throw new ApiException(ErrorCode::IpBlockSelf);
            }
            foreach ($this->siteIps() as $siteIp) {
                if (ClientIp::ipMatches($siteIp, $ipOrCidr)) {
                    throw new ApiException(ErrorCode::IpBlockSite);
                }
            }
        }

        $now = (int) $this->clock->now();

        // ：照 v10 `IpBanRepository::ban()`「已在名单视为成功」——同来源、同目标已有生效封禁时返回那一行，
        // 不插新行、不改到期时间。
        $existing = Db::name('ip_block')
            ->where('ip_or_cidr', $ipOrCidr)->where('source', $source)
            ->whereNull('revoked_at')->where('expires_at', '>', date('Y-m-d H:i:s', $now))
            ->order('id', 'desc')->value('id');
        if ($existing !== null) {
            return $this->find((int) $existing);
        }

        if ($permanent) {
            $duration = null;
            $expires  = self::PERMANENT_EXPIRES_AT;
        } else {
            $duration = $durationSeconds ?? (int) $this->configService->get('security')['anomaly_block_duration_seconds'];
            $expires  = date('Y-m-d H:i:s', $now + $duration);
        }

        $id = (int) Db::name('ip_block')->insertGetId([
            'ip_or_cidr' => $ipOrCidr,
            'reason'     => $reason,
            'source'     => $source,
            'created_by' => $createdBy,
            'expires_at' => $expires,
            'created_at' => date('Y-m-d H:i:s', $now),
        ]);

        $this->activateInValkey($id, $ipOrCidr, $reason, $source, $duration);

        return $this->find($id);
    }

    /**
     * 解封（软删除：`revoked_at`/`revoked_by`，不物理删除行——见迁移类
     * 文档「解封是软删除」一节）。同时从 Valkey 摘除，正常情况下立即
     * 生效（验收标准 6 第一条）。
     *
     * @throws ApiException not_found
     */
    public function revoke(int $id, string $revokedBy): void
    {
        $row = Db::name('ip_block')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        Db::name('ip_block')->where('id', $id)->update([
            'revoked_at' => date('Y-m-d H:i:s', (int) $this->clock->now()),
            'revoked_by' => $revokedBy,
        ]);

        try {
            $store = $this->store();
            RawRedis::run($store, static function (\Redis $redis) use ($store, $id): void {
                if ($redis->del($store->getCacheKey(self::entryKey($id))) === false) {
                    throw new RedisCommandException('删除封禁条目失败');
                }
                if ($redis->sRem($store->getCacheKey(self::ACTIVE_SET_KEY), (string) $id) === false) {
                    throw new RedisCommandException('摘除封禁索引失败');
                }
            });
        } catch (Throwable $e) {
            // 同类文档 fail-open 论证：Valkey 故障期间无法立即摘除，
            // 旧 key 会在原定 TTL 到期前继续按"已封禁"生效，是 fail-open
            // 设计在解封方向上的对称推论，不是本方法的 bug——只记日志，
            // 不影响本次解封请求本身返回成功（DB 记录已经是解封状态，
            // 这才是可查询的事实来源）。
            Log::warning('IpBlockService::revoke() Valkey 摘除失败（DB 已标记解封）：' . $e->getMessage());
        }
    }

    /**
     * 按目标解封（`POST /admin/ip-blocks/unban`，，照 v10 `IpBanRepository::unban()`）：
     * `ip_or_cidr` 字面相同、生效中的手动封禁逐条 {@see revoke()}；没有可解封的行返回 0，不报错（v10 幂等）。
     *
     * @throws ApiException validation_failed（格式非法）
     */
    public function revokeByTarget(string $ipOrCidr, string $revokedBy): int
    {
        if (!self::isValidIpOrCidr($ipOrCidr)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ids = Db::name('ip_block')
            ->where('ip_or_cidr', $ipOrCidr)->where('source', 'manual')
            ->whereNull('revoked_at')->where('expires_at', '>', date('Y-m-d H:i:s', (int) $this->clock->now()))
            ->column('id');
        foreach ($ids as $id) {
            $this->revoke((int) $id, $revokedBy);
        }

        return count($ids);
    }

    /**
     * 判断某个真实来源 IP 当前是否命中某条生效中的封禁。只读 Valkey，
     * 不可达时 fail-open 返回 `null`（见类文档）。
     *
     * `$sources`：只在这些来源的封禁里找命中。调用方（`IpAccessGuard`）按「本次请求适用哪类封禁」
     * 传入——手动封禁拦所有方法且不作用于 admin 应用，自动封禁只拦写请求——这样同一 IP 同时命中 manual 与 auto
     * 时，不会因为 manual 排在前面而把后面适用的 auto 漏掉。
     *
     * @param array<int, string> $sources
     *
     * @return array{id: int, reason: string, source: string}|null
     */
    public function isBlocked(string $ip, array $sources = ['manual', 'auto']): ?array
    {
        try {
            $store = $this->store();

            $ids = RawRedis::run($store, static function (\Redis $redis) use ($store): array {
                /** @var array<int, string>|false $result */
                $result = $redis->sMembers($store->getCacheKey(self::ACTIVE_SET_KEY));
                if ($result === false) {
                    throw new RedisCommandException('读取封禁索引失败');
                }

                return $result;
            });
        } catch (Throwable $e) {
            Log::warning('IpBlockService::isBlocked() 读取 Valkey 失败，本次判定放行：' . $e->getMessage());

            return null;
        }

        foreach ($ids as $idStr) {
            try {
                $raw = $this->store()->get(self::entryKey((int) $idStr));
            } catch (Throwable $e) {
                Log::warning('IpBlockService::isBlocked() 读取 Valkey 失败，本次判定放行：' . $e->getMessage());

                return null;
            }

            if ($raw === null) {
                // TTL 已到期被 Valkey 自动回收，索引集合里的 id 是陈旧
                // 引用：尽力清理，清理失败不影响本次判定结果。
                try {
                    RawRedis::run($store, static function (\Redis $redis) use ($store, $idStr): void {
                        if ($redis->sRem($store->getCacheKey(self::ACTIVE_SET_KEY), $idStr) === false) {
                            throw new RedisCommandException('清理失效封禁索引失败');
                        }
                    });
                } catch (Throwable) {
                    // 忽略：下次调用会再次尝试。
                }

                continue;
            }

            /** @var array{ip_or_cidr: string, reason: string, source?: string} $entry */
            $entry       = json_decode((string) $raw, true);
            $entrySource = $entry['source'] ?? self::LEGACY_ENTRY_SOURCE;

            if (in_array($entrySource, $sources, true) && ClientIp::ipMatches($ip, $entry['ip_or_cidr'])) {
                return ['id' => (int) $idStr, 'reason' => $entry['reason'], 'source' => $entrySource];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminList(array $filters, int $page, int $perPage): array
    {
        $builder = Db::name('ip_block');

        if (array_key_exists('source', $filters) && (string) $filters['source'] !== '') {
            $builder->where('source', (string) $filters['source']);
        }
        if (array_key_exists('active', $filters)) {
            if ((int) $filters['active'] === 1) {
                $builder->whereNull('revoked_at')->where('expires_at', '>', date('Y-m-d H:i:s', (int) $this->clock->now()));
            } else {
                $builder->where(function ($q) {
                    $q->whereNotNull('revoked_at')->whereOr('expires_at', '<=', date('Y-m-d H:i:s', (int) $this->clock->now()));
                });
            }
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::formatRow(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function find(int $id): array
    {
        $row = Db::name('ip_block')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return self::formatRow($row);
    }

    /**
     * **这层 try/catch 在阶段 18H 之前是真实回归的救命稻草，H3 交付后
     * 已经验证为不可达的防御性代码（保留，不删）**：最初 `ConfigService::get()`
     * 走 Valkey 缓存读取、自己完全没有异常保护，Valkey 不可达时会直接抛
     * 未捕获异常，而 `isWhitelisted()` 是 `IpAccessGuard::handle()` 对
     * **每一个请求**无条件调用的第一步——docker 层真实网络级验证实测过：
     * `docker compose stop valkey` 后，连基线上完全不依赖 Valkey 的
     * `GET /admin/auth/me` 未登录请求都从 401 退化成 500，覆盖到了全站
     * 每一条请求，是 「全局中间件把地雷从很少触发变成每个请求
     * 都触发」这条的真实命中。当时这层 catch 就是靠它把"抛异常"降级成
     * "当作空白名单"。
     *
     * **阶段 18H H3 交付后实测验证：这层 catch 已经变成不可达的防御性
     * 代码**（`app\common\service\ConfigService` 类文档「`get()` 的异常
     * 保护边界」一节）：`ConfigService::get()` 现在对任何已知 scope 承诺
     * "从不向上抛异常"——Valkey 失败降级查库，查库也失败（哪怕
     * Valkey 与 MySQL 同时不可达）返回 `defaultsFor()` 声明的默认值。
     * 真实故障注入验证过（`tests/Feature/Security/IpBlockServiceTest.php`
     * "Valkey 与 MySQL 都不可达"一条）：双挂时 `configService->get('security')`
     * **依然正常返回**（值是编译期声明的默认白名单，不是抛异常），本方法
     * 的 `try` 分支照常 `return`，`catch` 分支一次都不会被执行。
     *
     * 保留这层 catch 是有意为之的防御性编程，不是死代码没清理：
     * `configService` 是构造函数注入的依赖，`ConfigService::get()`"从不
     * 向上抛"是它当前版本的行为承诺，不是 PHP 类型系统能强制的契约——
     * 未来如果这个承诺被削弱（例如 `assertKnownScope()` 的判定逻辑变化、
     * 或者 `$configService` 被替换成别的实现），这层 catch 会立刻重新
     * 变得可达，继续兜底"读不到白名单"退化成"当作空白名单"、不是
     * "当作全部命中白名单"的语义（`isWhitelisted()` 返回 `false` 后请求
     * 会继续往下走到 `isThrottled()`/`isBlocked()`，这两者各自已经有
     * 独立的 fail-open，最终效果同样是放行）。
     *
     * @return array<int, string>
     */
    private function whitelist(): array
    {
        /** @var array<int, string> */
        return $this->securityConfig()['anomaly_ip_whitelist'] ?? [];
    }

    /**
     * `security` 配置。
     * 读失败按空数组处理（白名单为空、异常访问跟踪视为关闭），理由见 {@see whitelist()} 的文档。
     *
     * @return array<string, mixed>
     */
    public function securityConfig(): array
    {
        try {
            return $this->configService->get('security');
        } catch (Throwable $e) {
            Log::warning('IpBlockService::securityConfig() 读取配置失败（多半是 Valkey 不可达），本次判定按空白名单处理，交由下游 isThrottled()/isBlocked() 各自的 fail-open 收尾：' . $e->getMessage());

            return [];
        }
    }

    /**
     * `site.url` 的 host 解析出的 IP（v10 `gethostbynamel(parse_url(site_url, HOST))`）；host 本身是字面量 IP 时直接用。
     * 没配站点地址或解析失败返回空数组。
     *
     * @return list<string>
     */
    private function siteIps(): array
    {
        $siteUrl = trim((string) ($this->configService->get('site')['url'] ?? ''));
        if ($siteUrl === '') {
            return [];
        }
        $host = parse_url((str_contains($siteUrl, '://') ? '' : 'http://') . $siteUrl, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return [];
        }
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        return $this->dnsResolver->resolve($host);
    }

    /**
     * 一批 IP 各自命中的当前生效封禁 id（`revoked_at IS NULL AND expires_at > 现在`，manual 与 auto 皆算，CIDR 包含亦算）。
     * 供 `GET /admin/user-access-logs` 的 `is_banned`/`ip_block_id`，一次查库，不逐行查。
     *
     * @param array<int, string> $ips
     *
     * @return array<string, int> ip => 命中的封禁 id（取最新一条）；未命中的 ip 不出现
     */
    public function activeBlockIdsFor(array $ips): array
    {
        $ips = array_values(array_unique(array_filter($ips, static fn (string $ip): bool => $ip !== '')));
        if ($ips === []) {
            return [];
        }

        $rows = Db::name('ip_block')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', date('Y-m-d H:i:s', (int) $this->clock->now()))
            ->where(static function ($q) use ($ips): void {
                $q->whereIn('ip_or_cidr', $ips)->whereOr('ip_or_cidr', 'like', '%/%');
            })
            ->order('id', 'desc')
            ->field(['id', 'ip_or_cidr'])
            ->select()->toArray();

        $hits = [];
        foreach ($ips as $ip) {
            foreach ($rows as $row) {
                if (ClientIp::ipMatches($ip, (string) $row['ip_or_cidr'])) {
                    $hits[$ip] = (int) $row['id'];
                    break;
                }
            }
        }

        return $hits;
    }

    /**
     * @param int|null $durationSeconds `null` = 永久（Valkey 键不设 TTL）
     */
    private function activateInValkey(int $id, string $ipOrCidr, string $reason, string $source, ?int $durationSeconds): void
    {
        try {
            $this->writeEntry($id, $ipOrCidr, $reason, $source, $durationSeconds);
        } catch (Throwable $e) {
            // 尽力而为：DB 行已经落库（审计口径的事实来源），Valkey 写入
            // 失败只影响"马上生效"，站长可以重新触发一次封禁，不影响
            // 本次调用返回成功。
            Log::warning('IpBlockService::create() 写入 Valkey 失败（DB 记录已创建）：' . $e->getMessage());
        }
    }

    /**
     * 写一条活跃封禁进 Valkey（键 + 索引集合）。异常向上抛：`create()` 自己吞（尽力而为），
     * `syncActiveFromDb()` 不吞（命令要据此返回非 0）。
     *
     * @param int|null $durationSeconds `null` = 永久：`Driver::set($name, $value, 0)` 走无 TTL 的 `SET`
     */
    private function writeEntry(int $id, string $ipOrCidr, string $reason, string $source, ?int $durationSeconds): void
    {
        $store = $this->store();
        if ($store->set(
            self::entryKey($id),
            json_encode(['ip_or_cidr' => $ipOrCidr, 'reason' => $reason, 'source' => $source], JSON_UNESCAPED_UNICODE),
            $durationSeconds === null ? 0 : max(1, $durationSeconds),
        ) === false) {
            throw new RedisCommandException('保存封禁条目失败');
        }
        RawRedis::run($store, static function (\Redis $redis) use ($store, $id): void {
            if ($redis->sAdd($store->getCacheKey(self::ACTIVE_SET_KEY), (string) $id) === false) {
                throw new RedisCommandException('写入封禁索引失败');
            }
        });
    }

    /**
     * 以 `ip_block` 表为准重建 Valkey 里的活跃封禁：判定的唯一数据源是 Valkey，Valkey 重启/清库后
     * 永久名单会静默失效，所以需要一条从库里重建的路径。
     *
     * - `revoked_at IS NULL AND expires_at > 现在` 的行重写进 Valkey（TTL = 剩余秒数；永久行不设 TTL）；
     * - 索引集合里 DB 已不活跃（已解封/已过期/行已被清理）的 id：删键并从集合摘除。
     *
     * 幂等。与 `create()`/`revoke()` 的「尽力而为」不同，这里**不吞 Valkey 异常**——调用方（命令）据此返回非 0。
     *
     * @return array{activated: int, removed: int}
     *
     * @throws Throwable Valkey 不可达或写入失败
     */
    public function syncActiveFromDb(): array
    {
        $now  = (int) $this->clock->now();
        $rows = Db::name('ip_block')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', date('Y-m-d H:i:s', $now))
            ->select()
            ->toArray();

        $store  = $this->store();
        $setKey = $store->getCacheKey(self::ACTIVE_SET_KEY);

        return RawRedis::run($store, function (\Redis $handler) use ($store, $setKey, $rows, $now): array {
            // 索引键类型被污染（不是集合）：`sAdd()`/`sMembers()` 对它不抛、只返回 false，同步会"成功"却什么都没修复。
            // 先把类型不对的键删掉，下面的循环再按集合重建。
            /** @var int|false $indexType */
            $indexType = $handler->type($setKey);
            if ($indexType === false) {
                throw new RedisCommandException('读取封禁索引类型失败');
            }
            if ($indexType !== \Redis::REDIS_NOT_FOUND && $indexType !== \Redis::REDIS_SET) {
                if ($handler->del($setKey) === false) {
                    throw new RedisCommandException('重置封禁索引失败');
                }
            }

            $activeIds = [];
            foreach ($rows as $row) {
                $id          = (int) $row['id'];
                $activeIds[] = $id;
                $expiresAt   = (string) $row['expires_at'];
                $this->writeEntry(
                    $id,
                    (string) $row['ip_or_cidr'],
                    (string) $row['reason'],
                    (string) $row['source'],
                    $expiresAt === self::PERMANENT_EXPIRES_AT ? null : max(1, (int) strtotime($expiresAt) - $now),
                );
            }

            $removed = 0;
            /** @var array<int, string>|false $indexed */
            $indexed = $handler->sMembers($setKey);
            if ($indexed === false) {
                throw new RedisCommandException('读取封禁索引失败');
            }
            foreach ($indexed as $idStr) {
                if (in_array((int) $idStr, $activeIds, true)) {
                    continue;
                }
                if ($handler->del($store->getCacheKey(self::entryKey((int) $idStr))) === false) {
                    throw new RedisCommandException('删除失效封禁条目失败');
                }
                if ($handler->sRem($setKey, $idStr) === false) {
                    throw new RedisCommandException('摘除失效封禁索引失败');
                }
                ++$removed;
            }

            return ['activated' => count($activeIds), 'removed' => $removed];
        });
    }

    private static function entryKey(int $id): string
    {
        return self::ENTRY_PREFIX . $id;
    }

    private static function representativeAddress(string $ipOrCidr): string
    {
        return str_contains($ipOrCidr, '/') ? explode('/', $ipOrCidr, 2)[0] : $ipOrCidr;
    }

    /**
     * 格式校验，不做匹配（同 `ConfigService::isValidIpOrCidr()`，两处
     * 都只是"这是不是一个语法合法的 IP/CIDR"，不重复实现匹配算法）。
     */
    public static function isValidIpOrCidr(string $entry): bool
    {
        if (!str_contains($entry, '/')) {
            return @inet_pton($entry) !== false;
        }

        [$subnet, $maskBits] = explode('/', $entry, 2);
        $subnetBin           = @inet_pton($subnet);

        if ($subnetBin === false || !preg_match('/^\d+$/', $maskBits)) {
            return false;
        }

        return (int) $maskBits <= strlen($subnetBin) * 8;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatRow(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'ip_or_cidr' => (string) $row['ip_or_cidr'],
            'reason'     => (string) $row['reason'],
            'source'     => (string) $row['source'],
            'created_by' => (string) $row['created_by'],
            'expires_at' => (string) $row['expires_at'],
            'permanent'  => (string) $row['expires_at'] === self::PERMANENT_EXPIRES_AT,
            'revoked_at' => $row['revoked_at'],
            'revoked_by' => $row['revoked_by'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
