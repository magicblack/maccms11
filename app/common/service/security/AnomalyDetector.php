<?php

declare(strict_types=1);

namespace app\common\service\security;

use app\common\service\AdminAuthService;
use app\common\service\ConfigService;
use app\common\service\metric\MetricsService;
use app\common\service\metric\MetricsUnavailableException;
use app\common\service\monitor\AbnormalAccessBucket;
use app\common\service\monitor\AbnormalAccessDetector;
use app\common\util\ClientIp;
use app\common\util\Clock;
use app\common\util\DeviceCategoryClassifier;
use app\common\util\IpTruncator;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 异常访问检测（阶段 17「监控与安全」计划任务包 17D）：`php think
 * anomaly:detect` 周期性调用 `run()`。
 *
 * **不引入独立的计数链路**——四种类型的数据源全部是已经存在的计数/日志：
 *
 * | 类型 | 数据源 | 是否带 IP 维度 |
 * |---|---|---|
 * | `high_frequency` | `access_log`（阶段 17E，按 `ip` 分组） | 是（截断后） |
 * | `sensitive_path` | `access_log`（按 `path` 匹配模式，按 `ip` 分组） | 是（截断后） |
 * | `login_bruteforce` | `AdminAuthService` 既有登录限流器的 Valkey 计数器 | 是（限流桶） |
 * | `ua_anomaly` | `admin_audit`（阶段 17A，按 `ip_truncated`+`ua_category` 分组） | 是（截断后） |
 * | `err4` | `access_log`（`status_code` 400..499，最近 1 分钟，按 `ip` 分组；） | 是（截断后） |
 *
 * **（照 v10 `AbnormalAccessDetector`/`MonitorCron.php:77`）**：`security.anomaly_track_enabled` 关闭（出厂）时
 * `run()` 直接返回全 0，不读数据、不写 `access_anomaly`、不封禁、不降速；既有封禁的执行（`IpAccessGuard`）不受影响。
 * `err4` 照 v10「单 IP 单分钟 4xx 次数 >= 阈值」；每类每轮按命中次数从高到低最多处理 `anomaly_track_max_ip` 个 IP
 * （v10 `MonitorBucket.php:429-435` 单分片最多跟踪这么多 IP）。开关开启时 `AccessLogSampler` 对 4xx 全量记录，
 * 否则默认 10% 抽样下 4xx 次数只剩约十分之一（v10 按抽样倍率放大回全量）。
 *
 * **17B `MetricsService` 的 `http_request`/`http_rate_limited` 指标为什么
 * 不能直接拿来做 IP 级判定**（先读 `docs/contracts/admin-metrics.md`
 * 「给 17C/17D 的读取契约」一节的人会问的问题）：这两个指标的 `tag` 是
 * 按路由归一化的字符串（如 `POST /admin/auth/login`），`sumRecentMinutes()`
 * 只精确匹配单个 `tag`、不提供"忽略标签汇总全部标签"的入口（见该方法
 * 文档），天然不带 IP 维度、也没有办法在不逐一枚举 IP 的前提下从这个
 * 指标反推出"是哪个 IP"。这正是本包必须解决的缺口，见交付报告「按 IP
 * 判定的数据来源方案」一节。
 *
 * 本类对 17B 指标的实际使用：`detectLoginBruteforce()` 额外读取
 * `sumRecentMinutes(METRIC_HTTP_RATE_LIMITED, 'POST /admin/auth/login',
 * $window)` 作为**佐证信息**（写进 `matched_rule` 供人工复核时判断"是
 * 单一 IP 在打，还是全站普遍在被扫"），不作为判定的必要条件、也不用它
 * 决定要不要扫描——用它做前置门槛在阈值边界处会与
 * `AdminAuthService` 内建限流器（超过阈值即拒绝）的拒绝时点产生一格
 * 之差的错位（本类阈值 5 等于内建限流器的拒绝阈值时，本类在第 5 次
 * 命中就应该记录，而内建限流器要到第 6 次才会产生一次 429、`
 * http_rate_limited` 才会 +1），用它做门槛会在这一格里漏检，因此只
 * 用作信息补充，不用作门槛（正确性优先于"省一次 SCAN"这点性能）。
 *
 * **`MetricsUnavailableException` 处理**：只有 `detectLoginBruteforce()`
 * 里读取 17B 指标这一小段会抛，`run()` 对它单独 catch、跳过"佐证信息"
 * 这一部分、继续完成本类型基于 Valkey 计数器的判定本身（佐证信息缺失
 * 不代表判定不能做——两者是不同的 Valkey 读取路径，`sumRecentMinutes()`
 * 失败不代表 `AdminAuthService` 的计数器也读不到，但如果连计数器本身
 * 都读不到，`detectLoginBruteforce()` 会在其 SCAN 循环里单独 catch 并
 * 跳过整个类型，两处互不影响，见各自方法文档）。
 */
final class AnomalyDetector
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly IpBlockService $ipBlockService,
        private readonly ThrottleService $throttleService,
        private readonly AdminAuthService $adminAuthService,
        private readonly MetricsService $metricsService,
        private readonly Clock $clock,
        private readonly AbnormalAccessBucket $abnormalAccessBucket,
    ) {
    }

    /**
     * 本轮分钟桶里各 IP 的单分钟最大计数；`null` 表示本轮还没读过。
     *
     * @var array<string, array{h: int, e4: int}>|null
     */
    private ?array $recentPerIp = null;

    /**
     * 检测实际使用的阈值。
     * 与各 `detect*()` 用同一组取值函数。
     *
     * @return array{err4: int, high_frequency: int, high_frequency_window_minutes: int}
     */
    public function thresholds(): array
    {
        /** @var array<string, mixed> $security */
        $security = $this->configService->get('security');

        return [
            'err4'                          => self::err4Threshold($security),
            'high_frequency'                => (int) $security['anomaly_high_freq_threshold_count'],
            'high_frequency_window_minutes' => (int) $security['anomaly_high_freq_window_minutes'],
        ];
    }

    /**
     * @param array<string, mixed> $security
     */
    private static function err4Threshold(array $security): int
    {
        return (int) ($security['anomaly_err4_threshold_count'] ?? 20);
    }

    /**
     * @return array{high_frequency: int, sensitive_path: int, login_bruteforce: int, ua_anomaly: int, err4: int}
     */
    public function run(): array
    {
        /** @var array<string, mixed> $security */
        $security          = $this->configService->get('security');
        $this->recentPerIp = null;

        if (($security['anomaly_track_enabled'] ?? false) !== true) {
            return ['high_frequency' => 0, 'sensitive_path' => 0, 'login_bruteforce' => 0, 'ua_anomaly' => 0, 'err4' => 0];
        }

        return [
            'high_frequency'   => $this->detectHighFrequency($security),
            'sensitive_path'   => $this->detectSensitivePath($security),
            'login_bruteforce' => $this->detectLoginBruteforce($security),
            'ua_anomaly'       => $this->detectUaAnomaly($security),
            'err4'             => $this->detectErr4($security),
        ];
    }

    /**
     * ：照 v10 `AbnormalAccessDetector.php:126-129`，单 IP 1 分钟内 4xx 次数 >= 阈值即命中；处置同高频访问。
     *
     * @param array<string, mixed> $security
     */
    private function detectErr4(array $security): int
    {
        $threshold = self::err4Threshold($security);

        $since = $this->accessLogWindowStart(1);
        if ($since === null) {
            return 0;
        }

        /** @var \think\db\Query $query */
        $query = Db::name('access_log');

        /** @var array<int, array{ip: string, total: int|string, write_count: int|string}> $rows */
        $rows = $query
            ->where('created_at', '>=', $since)
            ->where('admin_authenticated', 0)
            ->whereBetween('status_code', [400, 499])
            ->fieldRaw("ip, COUNT(*) AS total, SUM(CASE WHEN method IN ('POST','PUT','PATCH','DELETE') THEN 1 ELSE 0 END) AS write_count")
            ->group('ip')
            ->having('total >= ' . $threshold)
            ->orderRaw('total DESC')
            ->limit(self::maxIp($security))
            ->select()
            ->toArray();

        $count = 0;
        foreach ($rows as $row) {
            $ip = IpTruncator::truncateToCidr((string) $row['ip']);
            if ($ip === '') {
                continue;
            }

            $total       = (int) $row['total'];
            $writeCount  = (int) $row['write_count'];
            $disposition = $writeCount > 0 ? 'block' : 'throttle';
            $matchedRule = sprintf('4xx 过多：最近 1 分钟内该 IP 段的 4xx 响应 %d 次（阈值 %d，其中写入类 %d 次）', $total, $threshold, $writeCount);

            $this->disposeAnomaly('err4', $ip, $matchedRule, $total, $disposition, $security, ['e4', $threshold]);
            ++$count;
        }

        return $count;
    }

    /**
     * 每类每轮最多处理的 IP 数。
     *
     * @param array<string, mixed> $security
     */
    private static function maxIp(array $security): int
    {
        return min(2000, max(50, (int) ($security['anomaly_track_max_ip'] ?? 300)));
    }

    /**
     * @param array<string, mixed> $security
     */
    private function detectHighFrequency(array $security): int
    {
        $windowMinutes = (int) $security['anomaly_high_freq_window_minutes'];
        $threshold     = (int) $security['anomaly_high_freq_threshold_count'];
        $since         = $this->accessLogWindowStart($windowMinutes);
        if ($since === null) {
            return 0;
        }

        /** @var \think\db\Query $query */
        $query = Db::name('access_log');

        /** @var array<int, array{ip: string, total: int|string, write_count: int|string}> $rows */
        $rows = $query
            ->where('created_at', '>=', $since)
            ->where('admin_authenticated', 0)
            ->fieldRaw("ip, COUNT(*) AS total, SUM(CASE WHEN method IN ('POST','PUT','PATCH','DELETE') THEN 1 ELSE 0 END) AS write_count")
            ->group('ip')
            ->having('total >= ' . $threshold)
            ->orderRaw('total DESC')
            ->limit(self::maxIp($security))
            ->select()
            ->toArray();

        $count = 0;
        foreach ($rows as $row) {
            // `access_log.ip` 已经是 `IpTruncator::truncate()` 截断后的
            // 裸地址（阶段 17E 既定口径），这里再补上正确的 CIDR 后缀
            // （/24 或 /48）才能落进 `ip_block.ip_or_cidr` 后被
            // `ClientIp::ipMatches()` 当成网段而不是精确字符串匹配，
            // 见 `IpTruncator::truncateToCidr()` 类文档。
            $ip = IpTruncator::truncateToCidr((string) $row['ip']);
            if ($ip === '') {
                continue;
            }

            $total       = (int) $row['total'];
            $writeCount  = (int) $row['write_count'];
            $disposition = $writeCount > 0 ? 'block' : 'throttle';
            $matchedRule = sprintf('高频访问：最近 %d 分钟内来自该 IP 段的请求 %d 次（阈值 %d，其中写入类 %d 次）', $windowMinutes, $total, $threshold, $writeCount);

            $this->disposeAnomaly('high_frequency', $ip, $matchedRule, $total, $disposition, $security, ['h', AbnormalAccessDetector::ccThreshold($security)]);
            ++$count;
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $security
     */
    private function detectSensitivePath(array $security): int
    {
        $windowMinutes = (int) $security['anomaly_sensitive_path_window_minutes'];
        $threshold     = (int) $security['anomaly_sensitive_path_threshold_count'];

        /** @var array<int, string> $patterns */
        $patterns = $security['anomaly_sensitive_path_patterns'];
        $since    = $patterns === [] ? null : $this->accessLogWindowStart($windowMinutes);
        if ($since === null) {
            return 0;
        }

        /** @var \think\db\Query $query */
        $query = Db::name('access_log');
        $query->where('created_at', '>=', $since);
        $query->where('admin_authenticated', 0);
        $query->where(function ($q) use ($patterns): void {
            // think-orm 没有 `whereOrLike()` 方法——`BaseQuery::__call()`
            // 会把它误判成 `whereOr('like', 'path', $like)`（"whereor"
            // 前缀匹配裁掉 "Like" 转 snake_case 当成字段名），实际把
            // `path` 当成了操作符，抛 `where express error:PATH`。正确
            // 写法是同一个 `whereLike()`，用第三个 `$logic` 参数传 'OR'
            // （闭包内条件互相独立，第一条的 logic 同样传 'OR' 不影响
            // 结果——闭包外层已经是 AND 拼接，闭包内只有这一组 OR）。
            foreach ($patterns as $pattern) {
                $like = '%' . self::escapeLike($pattern) . '%';
                $q->whereLike('path', $like, 'OR');
            }
        });

        /** @var array<int, array{ip: string, total: int|string, write_count: int|string}> $rows */
        $rows = $query
            ->fieldRaw("ip, COUNT(*) AS total, SUM(CASE WHEN method IN ('POST','PUT','PATCH','DELETE') THEN 1 ELSE 0 END) AS write_count")
            ->group('ip')
            ->having('total >= ' . $threshold)
            ->orderRaw('total DESC')
            ->limit(self::maxIp($security))
            ->select()
            ->toArray();

        $count = 0;
        foreach ($rows as $row) {
            $ip = IpTruncator::truncateToCidr((string) $row['ip']);
            if ($ip === '') {
                continue;
            }

            $total       = (int) $row['total'];
            $writeCount  = (int) $row['write_count'];
            $disposition = $writeCount > 0 ? 'block' : 'throttle';
            $matchedRule = sprintf('敏感路径探测：最近 %d 分钟内命中敏感路径特征串 %d 次（阈值 %d）', $windowMinutes, $total, $threshold);

            $this->disposeAnomaly('sensitive_path', $ip, $matchedRule, $total, $disposition, $security);
            ++$count;
        }

        return $count;
    }

    /**
     * 数据源：`AdminAuthService` 既有登录限流器按 IP 维度的 Valkey 计数器
     * （key `ratelimit:admin_login:ip:<bucket>`），只读（`SCAN` + `GET`），
     * 不新增计数。登录请求恒为 `POST`，天然属于写入类端点，命中即按
     * `block` 处置（是否真的封禁仍然要经过白名单/自动封禁总开关，见
     * `disposeAnomaly()`）。
     *
     * @param array<string, mixed> $security
     */
    private function detectLoginBruteforce(array $security): int
    {
        $threshold = (int) $security['anomaly_login_bruteforce_threshold_count'];

        $globalRejectCount = null;
        try {
            $globalRejectCount = $this->metricsService->sumRecentMinutes(
                MetricsService::METRIC_HTTP_RATE_LIMITED,
                'POST /admin/auth/login',
                5,
            )['count'];
        } catch (MetricsUnavailableException $e) {
            Log::warning('AnomalyDetector::detectLoginBruteforce() 读取 17B 指标失败，仅跳过佐证信息，继续基于限流计数器判定：' . $e->getMessage());
        }

        $buckets = [];
        try {
            foreach ($this->adminAuthService->scanLoginIpBuckets() as $bucket => $attemptCount) {
                if ($attemptCount >= $threshold) {
                    $buckets[$bucket] = $attemptCount;
                }
            }
        } catch (Throwable $e) {
            Log::warning('AnomalyDetector::detectLoginBruteforce() 读取登录限流计数器失败，本轮跳过该类型判定：' . $e->getMessage());

            return 0;
        }
        arsort($buckets);
        $buckets = array_slice($buckets, 0, self::maxIp($security), true);

        $count = 0;
        foreach ($buckets as $bucket => $attemptCount) {
            $ip = ClientIp::bucketToCidr($bucket);

            $matchedRule = $globalRejectCount === null
                ? sprintf('登录爆破：该 IP 当前登录限流窗口内计数 %d（阈值 %d）', $attemptCount, $threshold)
                : sprintf('登录爆破：该 IP 当前登录限流窗口内计数 %d（阈值 %d），全站最近 5 分钟该路由限流拒绝共 %d 次', $attemptCount, $threshold, $globalRejectCount);

            $this->disposeAnomaly('login_bruteforce', $ip, $matchedRule, $attemptCount, 'block', $security);
            ++$count;
        }

        return $count;
    }

    /**
     * 数据源：`admin_audit`（阶段 17A）——只覆盖后台写入类请求，天然与
     * "自动封禁只作用于写入类端点"是同一人群，命中即按 `block` 处置。
     *
     * @param array<string, mixed> $security
     */
    private function detectUaAnomaly(array $security): int
    {
        $windowMinutes = (int) $security['anomaly_ua_window_minutes'];
        $threshold     = (int) $security['anomaly_ua_threshold_count'];
        $since         = $this->sinceTimestamp($windowMinutes);

        /** @var \think\db\Query $query */
        $query = Db::name('admin_audit');

        /** @var array<int, array{ip_truncated: string, total: int|string}> $rows */
        $rows = $query
            ->where('created_at', '>=', $since)
            ->whereIn('ua_category', [DeviceCategoryClassifier::BOT, DeviceCategoryClassifier::UNKNOWN])
            ->fieldRaw('ip_truncated, COUNT(*) AS total')
            ->group('ip_truncated')
            ->having('total >= ' . $threshold)
            ->orderRaw('total DESC')
            ->limit(self::maxIp($security))
            ->select()
            ->toArray();

        $count = 0;
        foreach ($rows as $row) {
            $ip = IpTruncator::truncateToCidr((string) $row['ip_truncated']);
            if ($ip === '') {
                continue;
            }

            $total       = (int) $row['total'];
            $matchedRule = sprintf('UA 异常：最近 %d 分钟内该 IP 的后台写入类请求中出现 bot/unknown UA 类别 %d 次（阈值 %d）', $windowMinutes, $total, $threshold);

            $this->disposeAnomaly('ua_anomaly', $ip, $matchedRule, $total, 'block', $security);
            ++$count;
        }

        return $count;
    }

    /**
     * 统一处置：白名单优先于一切（含自动封禁总开关），命中白名单一律
     * `ignore` 且留痕原因；未命中白名单时 `block` 走自动封禁总开关，
     * `throttle` 走降速标记。无论最终处置是什么，`access_anomaly` 都会
     * upsert 一行（取舍 5「无原因则无法申诉与复核」——即使不处置也要
     * 留痕，见迁移类文档「disposition」一节）。
     *
     * @param array<string, mixed> $security
     */
    /**
     * @param array<string, mixed>         $security
     * @param array{0: 'h'|'e4', 1: int}|null $perIp 降速落到单 IP 时看分钟桶的哪个计数、单分钟阈值；`null` 时按段降速
     */
    private function disposeAnomaly(string $type, string $ip, string $matchedRule, int $hitCount, string $proposedDisposition, array $security, ?array $perIp = null): void
    {
        $disposition = $proposedDisposition;
        $reason      = '';

        if ($this->ipBlockService->isWhitelisted($ip)) {
            $disposition = 'ignore';
            $reason      = '来源 IP 在白名单内，自动检测不做任何限制（取舍 5：白名单内地址永不被自动封禁）';
        } elseif ($proposedDisposition === 'block') {
            if (!(bool) $security['anomaly_auto_block_enabled']) {
                $disposition = 'ignore';
                $reason      = '自动封禁总开关（config.security.anomaly_auto_block_enabled）已关闭，仅记录不处置';
            } else {
                $reason = '自动检测命中：' . $matchedRule;
                $this->ipBlockService->create($ip, $reason, 'auto', 'system', (int) $security['anomaly_block_duration_seconds']);
            }
        } else {
            $seconds = (int) $security['anomaly_throttle_duration_seconds'];
            $targets = $perIp === null ? [] : $this->throttleTargets($ip, $perIp[0], $perIp[1]);
            if ($targets === []) {
                $this->throttleService->mark($ip, $seconds);
                $scope = $perIp === null ? '整段降速' : sprintf('段内没有单个 IP 单分钟达到 %d 次，整段降速', $perIp[1]);
            } else {
                foreach ($targets as $target) {
                    $this->throttleService->mark($target, $seconds);
                }
                // 不写具体 IP：access_anomaly 与 access_log 同一隐私口径，只记段。
                $scope = sprintf('只降速段内单分钟达到 %d 次的 %d 个访客', $perIp[1], count($targets));
            }
            $reason = '自动检测命中（读取类端点，取舍 5 只降速不封；' . $scope . '）：' . $matchedRule;
        }

        $this->recordAnomaly($type, $ip, $matchedRule, $hitCount, $disposition, $reason);
    }

    /**
     * ：段级命中后，降速只落到段内单分钟计数达到阈值的访客（v10「单 IP 1 分钟」口径），不连带同段的其他访客。
     * 单 IP 计数来自 {@see AbnormalAccessBucket}（精确 IP × 分钟，只在 Valkey、不落库）；读不到或没人达标返回空数组，调用方回退按段降速。
     * 返回的是 {@see ThrottleService::ipKey()}（IPv4 地址、IPv6 /64），去重。
     *
     * @param 'h'|'e4' $field
     *
     * @return list<string>
     */
    private function throttleTargets(string $segment, string $field, int $perMinuteThreshold): array
    {
        if ($this->recentPerIp === null) {
            try {
                $this->recentPerIp = $this->abnormalAccessBucket->peekRecentMax((int) $this->clock->now());
            } catch (Throwable $e) {
                Log::warning('AnomalyDetector 读取异常访问分钟桶失败，本轮降速按段：' . $e->getMessage());
                $this->recentPerIp = [];
            }
        }

        $targets = [];
        foreach ($this->recentPerIp as $ip => $counts) {
            if ($counts[$field] >= $perMinuteThreshold && IpTruncator::truncateToCidr((string) $ip) === $segment) {
                $key = ThrottleService::ipKey((string) $ip);
                if ($key !== '') {
                    $targets[$key] = true;
                }
            }
        }

        return array_keys($targets);
    }

    private function recordAnomaly(string $type, string $ip, string $matchedRule, int $hitCount, string $disposition, string $reason): void
    {
        $now = date('Y-m-d H:i:s', (int) $this->clock->now());

        // `duplicate()` 只在 `think\db\Query` 上声明（PHPStan 看不到
        // `Db::name()` 声明返回类型 `think\db\BaseQuery` 上的这个方法），
        // 同 `SearchService::hotKeywords()` 既有写法显式标注实际运行时
        // 类型。
        /** @var \think\db\Query $query */
        $query = Db::name('access_anomaly');

        // 不手写 `ON DUPLICATE KEY UPDATE` 里引用新插入值的那个 MySQL
        // 函数调用——`BufferCounterTest` 的 D1-7 用例判定它是弃用写法
        // （全仓 `app/common/buffer`+`app/common/service` 禁止出现该函数名
        // 紧跟左括号的字面量）。同 `UserRecordService::record()` 既有写法：
        // 纯列名交给 `duplicate()` 自动生成等价的「取新插入值」更新表达式，
        // 需要基于旧值计算的列改用关联数组 `col => Db::raw('col + <本次
        // 待插入的字面量>')`——待插入值已经在下面 `insert()` 的
        // `hit_count` 里，直接把它拼进表达式即可，语义等价。
        $query
            ->duplicate([
                'matched_rule', 'disposition', 'reason', 'last_seen_at', 'updated_at',
                'hit_count' => Db::raw('hit_count + ' . $hitCount),
            ])
            ->insert([
                'type'          => $type,
                'ip_or_segment' => $ip,
                'matched_rule'  => $matchedRule,
                'hit_count'     => $hitCount,
                'disposition'   => $disposition,
                'reason'        => $reason,
                'first_seen_at' => $now,
                'last_seen_at'  => $now,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
    }

    /**
     * ：`access_log` 上「最近 N 分钟」的统计起点（`created_at >=`）；窗口里没有任何行时返回 null。
     *
     * valkey 缓冲时 `created_at` 是刷写时刻（见 `AccessLogFlusher`），一批代表约 `buffer.interval` 秒的流量。按 `now - N 分钟`
     * 截取时，窗口里落进 N 批还是 N+1 批取决于刷写时刻的秒级抖动（官网 1 分钟窗口算进了两批：63 + 58 = 121 > 120）。这里以窗口内
     * 最新一批的刷写时刻为锚，只取刷写时刻不早于「最新一批 - (N×60 - ⌈interval/2⌉) 秒」的批次：间隔约 interval 的批次恰好取 N 批，
     * 抖动小于 interval/2 时不会多算。`buffer.driver=sync` 时 `created_at` 就是请求时刻，照旧按 `now - N 分钟`。
     *
     * 已认证后台请求的排除（`admin_authenticated = 0`）由各检测自己加，见 `AccessLogSampler`。
     */
    private function accessLogWindowStart(int $windowMinutes): ?string
    {
        $since  = $this->sinceTimestamp($windowMinutes);
        $buffer = $this->configService->get('buffer');
        if (($buffer['driver'] ?? 'valkey') === 'sync') {
            return $since;
        }

        $latest = Db::name('access_log')->where('created_at', '>=', $since)->max('created_at', false);
        if (!is_string($latest) || $latest === '' || ($latestTs = strtotime($latest)) === false) {
            return null;
        }
        $span = max(0, $windowMinutes * 60 - intdiv(max(1, (int) ($buffer['interval'] ?? 60)) + 1, 2));

        return date('Y-m-d H:i:s', $latestTs - $span);
    }

    private function sinceTimestamp(int $windowMinutes): string
    {
        return date('Y-m-d H:i:s', (int) $this->clock->now() - $windowMinutes * 60);
    }

    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }
}
