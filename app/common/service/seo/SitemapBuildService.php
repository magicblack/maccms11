<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\service\ConfigService;
use app\common\service\DomainResolver;
use app\common\service\TypeVisibilityService;
use app\common\service\UrlRuleService;
use app\common\util\InstallDir;
use RuntimeException;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

/**
 * sitemap 分片生成（阶段 14「SEO、静态化、多域名」计划任务包 14C，v11
 * 取舍 4：「sitemap 分片 + 索引，单文件不超过 5 万条 URL／50MB，生成走
 * 队列与定时命令，产物落对象存储，绝不在请求内遍历全表」）。
 *
 * **调用方式**：`php think sitemap:build`（{@see \app\common\command\
 * SitemapBuild}）与 `POST /admin/sitemaps/build`（经
 * `ScheduleService::trigger('sitemap_build', ...)` 入队，同一个命令类，
 * 见 `app\common\service\schedule\ScheduleRegistry` 的 `sitemap_build`
 * 项）都走本类的 `build()`，本类自身不关心自己是被 scheduler 定时触发
 * 还是被后台手动触发。
 *
 * **内存策略**：全部内容查询走"按主键游标分批"（`walkTable()`，写法照抄
 * `MeiliReindexService::reindexTable()` 的既定范式：`WHERE id > $lastId
 * ORDER BY id LIMIT $batchSize` 循环，不是 `OFFSET` 翻页，避免深分页
 * 退化），单批固定大小，绝不会把内容表整表 `select()` 进内存；当前分片
 * 缓冲区（`SitemapShardBuffer`）在达到 `sitemap_chunk_url_limit`/
 * `sitemap_chunk_byte_limit` 任一上限前会持续增长，但两个上限的默认值
 * （5 万条/50MB）与硬上限相同，缓冲区峰值不超过 50MB，属于可接受的常驻
 * 内存量，不需要 `--group=slow`。
 *
 * **产物落点**：`Filesystem::disk()`（默认盘 `s3`），一律不写本地文件——
 * 全程没有 `file_put_contents()`/`fopen()`/临时文件，分片 XML 在内存里
 * 拼好字符串后直接 `Filesystem::disk('s3')->write()`（见
 * `SitemapShardBuffer`）。
 *
 * **按域独立 + 14A 审核遗留第 1 条**：`bind_type=type/topic` 的域名在
 * 生成前会先查一次绑定目标是否还存在（`type`/`topic` 表），不存在
 * （悬挂 `bind_id`）时跳过该域名本次生成、记一条 warning 日志，不抛
 * 异常——同 `SeoMetaService`/`RobotsService` 的降级口径。`bind_type=
 * mobile` 的域名不参与 sitemap 生成（取舍 7：与主域共用内容，单独收录
 * 会造成重复内容；`RobotsService` 对应地让 mobile 域名的 `robots.txt`
 * 不附带独立 `Sitemap:` 行，但**不再**整体 `Disallow: /`——独立审核
 * 第一轮 P1 返工已改正，见该类文档）。
 *
 * **协议不可信时整域跳过（独立审核第二轮 P1 返工）**：`bind_type=site`
 * 的域名协议来自 `site.url`，与 `DomainResolver::canonicalDomain()`
 * （`domain` 表登记值）矛盾时视为不可信，`build()` 直接跳过这个域名本次
 * 生成、保留上一次的 manifest 不动，不用协议猜错的 URL 覆盖它（详见
 * `DomainResolver::canonicalScheme()` 类文档）。
 *
 * **幂等性**：同一个域名重复执行会用相同的确定性顺序（按主键升序）产出
 * 内容一致的分片，`buildForTarget()` 结尾会对比"这次实际写了几个分片"
 * 与"对象存储里上一次 manifest 记录的分片数"，多出来的旧分片文件会被
 * 物理删除，不会长期滞留野文件。
 *
 * **清单是否落库**：本包选择**不落库**，`GET /admin/sitemaps`
 * （{@see adminList()}）直接读对象存储上的 `manifest.json`。理由：
 * sitemap 分片文件本身已经落在对象存储，manifest 只是"这些文件长什么样"
 * 的元数据，与分片文件同一次 `build()` 调用内一起写，天然保持同步；
 * 如果额外建一张 DB 表记录同样的信息，分片写入成功但 DB 写入失败（或
 * 反过来）会产生"DB 说有 3 个分片，对象存储只有 2 个"这类双写不一致，
 * 需要额外的对账逻辑，而 manifest 本身已经是"对象存储上实际内容"的
 * 唯一可信来源，不需要第二份。代价：`GET /admin/sitemaps` 每次请求要
 * 对每个域名各发一次对象存储读取（域名数量是运营量级，几条到几十条，
 * 可接受）；manifest 对象一旦损坏或被手工删除，展示会退化为"未生成"
 * 而不是报错（`readManifest()` 捕获异常返回 `null`），需要靠下一次
 * `sitemap:build` 自然修复，没有单独的"重建 manifest"入口。
 */
final class SitemapBuildService
{
    /** ：install_dir（拼对外绝对地址时加在路径前；读一次缓存）。 */
    private ?string $installDir = null;

    private const DB_BATCH_SIZE = 1000;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly DomainResolver $domainResolver,
        private readonly UrlRuleService $urlRuleService,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
    }

    /**
     * @return array<int, array{domain: string, bind_type: string, shard_count: int, url_count: int}>
     */
    public function build(): array
    {
        $seo       = $this->configService->get('seo');
        $urlLimit  = (int) $seo['sitemap_chunk_url_limit'];
        $byteLimit = (int) $seo['sitemap_chunk_byte_limit'];

        $summaries = [];
        foreach ($this->resolveTargets() as $target) {
            // 独立审核第二轮 P1 返工：`bind_type=site` 的域名协议只有
            // `site.url` 与 `canonicalDomain()` 一致时才可信（见
            // `DomainResolver::canonicalScheme()` 类文档），不可信时
            // 整个跳过这个域名本次生成，保留上一次成功生成的 manifest
            // 原样不动，不用一份协议猜错的 sitemap 覆盖它。`type`/
            // `topic` 域名没有第二个信息源可交叉核对，套用
            // `bestEffortScheme()` 的尽力而为默认值，同 `SeoMetaService`
            // 的 alternate 口径。
            $scheme = $target['bind_type'] === 'site'
                ? $this->domainResolver->canonicalScheme()
                : $this->domainResolver->bestEffortScheme();

            if ($scheme === null) {
                Log::record("sitemap:build 跳过 domain={$target['domain']}：site.url 未配置或与 domain 表登记的站点主域不一致，协议不可信，本次不生成/不覆盖该域名的 sitemap", 'warning');

                continue;
            }

            $summaries[] = $this->buildForTarget($target, $scheme, $urlLimit, $byteLimit);
        }

        return $summaries;
    }

    /**
     * `GET /admin/sitemaps`：按域名列出清单（从对象存储读 manifest，见
     * 类文档"清单是否落库"）。未生成过的域名 `generated=false`，不是错误。
     *
     * @return array<int, array<string, mixed>>
     */
    public function adminList(): array
    {
        $items = [];
        foreach ($this->resolveTargets() as $target) {
            $manifest = $this->readManifest($target['domain']);

            $items[] = [
                'domain'       => $target['domain'],
                'bind_type'    => $target['bind_type'],
                'generated'    => $manifest !== null,
                'generated_at' => $manifest !== null ? ($manifest['generated_at'] ?? null) : null,
                'url_count'    => $manifest !== null ? (int) ($manifest['url_count'] ?? 0) : 0,
                'shard_count'  => $manifest !== null ? (int) ($manifest['shard_count'] ?? 0) : 0,
                'shards'       => $manifest !== null ? ($manifest['shards'] ?? []) : [],
            ];
        }

        return $items;
    }

    /**
     * 参与本次生成的域名（跳过 mobile；`type`/`topic` 悬挂绑定降级跳过，
     * 见类文档）。没有任何 `bind_type=site` 的登记域名时，回落
     * `DomainResolver::canonicalDomain()` 作为唯一的站点级目标。
     *
     * @return array<int, array{domain: string, bind_type: string, bind_id: ?int}>
     */
    private function resolveTargets(): array
    {
        $targets = [];
        $hasSite = false;

        foreach ($this->domainResolver->allBoundDomains() as $domain => $row) {
            if ($row['bind_type'] === 'mobile') {
                continue;
            }

            if ($row['bind_type'] === 'type' && Db::name('type')->where('id', $row['bind_id'])->find() === null) {
                Log::record("sitemap:build 跳过 domain={$domain}：绑定的 type_id={$row['bind_id']} 不存在（悬挂绑定）", 'warning');

                continue;
            }

            if ($row['bind_type'] === 'topic' && Db::name('topic')->where('id', $row['bind_id'])->find() === null) {
                Log::record("sitemap:build 跳过 domain={$domain}：绑定的 topic_id={$row['bind_id']} 不存在（悬挂绑定）", 'warning');

                continue;
            }

            if ($row['bind_type'] === 'site') {
                $hasSite = true;
            }

            $targets[] = ['domain' => $domain, 'bind_type' => $row['bind_type'], 'bind_id' => $row['bind_id']];
        }

        if (!$hasSite) {
            $mainDomain = $this->domainResolver->canonicalDomain();
            if ($mainDomain !== null) {
                $targets[] = ['domain' => $mainDomain, 'bind_type' => 'site', 'bind_id' => null];
            }
        }

        return $targets;
    }

    /**
     * @param array{domain: string, bind_type: string, bind_id: ?int} $target
     *
     * @return array{domain: string, bind_type: string, shard_count: int, url_count: int}
     */
    private function buildForTarget(array $target, string $scheme, int $urlLimit, int $byteLimit): array
    {
        $domain             = $target['domain'];
        $previousManifest   = $this->readManifest($domain);
        $previousShardCount = $previousManifest !== null ? (int) ($previousManifest['shard_count'] ?? 0) : 0;

        $buffer = new SitemapShardBuffer($domain, $urlLimit, $byteLimit);

        $this->collectUrls($target, $scheme, $buffer);
        $buffer->flush();

        $shardKeys   = $buffer->shardKeys();
        $shardNumber = $buffer->shardNumber();
        $totalUrls   = $buffer->totalUrls();
        $generatedAt = date('Y-m-d H:i:s');

        $manifestJson = json_encode([
            'domain'       => $domain,
            'generated_at' => $generatedAt,
            'url_count'    => $totalUrls,
            'shard_count'  => $shardNumber,
            'shards'       => $shardKeys,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($manifestJson === false) {
            throw new RuntimeException("sitemap manifest 序列化失败 domain={$domain}");
        }

        Filesystem::disk('s3')->write(SitemapObjectKeys::manifestKey($domain), $manifestJson);
        Filesystem::disk('s3')->write(SitemapObjectKeys::indexKey($domain), $this->renderSitemapIndex($shardKeys, $generatedAt));

        for ($i = $shardNumber + 1; $i <= $previousShardCount; $i++) {
            try {
                Filesystem::disk('s3')->delete(SitemapObjectKeys::shardKey($domain, $i));
            } catch (Throwable $e) {
                Log::record("sitemap:build 清理旧分片失败 domain={$domain} shard={$i}：" . $e->getMessage(), 'warning');
            }
        }

        return ['domain' => $domain, 'bind_type' => $target['bind_type'], 'shard_count' => $shardNumber, 'url_count' => $totalUrls];
    }

    /**
     * @param array{domain: string, bind_type: string, bind_id: ?int} $target
     */
    private function collectUrls(array $target, string $scheme, SitemapShardBuffer $buffer): void
    {
        $domain = $target['domain'];

        if ($target['bind_type'] === 'site') {
            $buffer->append($this->pageUrl($scheme, $domain, '/'));

            $this->walkTable('type', ['status' => 1], function (array $row) use ($buffer, $scheme, $domain): void {
                $buffer->append($this->pageUrl($scheme, $domain, $this->buildContentPath('type', $row)));
            });

            $this->walkTable('vod', ['status' => 1], function (array $row) use ($buffer, $scheme, $domain): void {
                $buffer->append($this->pageUrl($scheme, $domain, $this->buildContentPath('vod', $row)));
            }, requireRecycledNull: true);

            return;
        }

        if ($target['bind_type'] === 'type') {
            /** @var array<string, mixed>|null $typeRow */
            $typeRow = Db::name('type')->where('id', $target['bind_id'])->find();
            if ($typeRow === null) {
                // 与 resolveTargets() 的存在性检查之间的极小竞态窗口（同一
                // 次 build() 执行期间 type 行被删除），降级为跳过这个域名
                // 剩余内容，不抛异常（14A 审核遗留第 1 条同一口径）。
                return;
            }

            $buffer->append($this->pageUrl($scheme, $domain, $this->buildContentPath('type', $typeRow)));

            $this->walkTable('vod', ['status' => 1, 'type_id' => (int) $target['bind_id']], function (array $row) use ($buffer, $scheme, $domain): void {
                $buffer->append($this->pageUrl($scheme, $domain, $this->buildContentPath('vod', $row)));
            }, requireRecycledNull: true);

            return;
        }

        if ($target['bind_type'] === 'topic') {
            /** @var array<string, mixed>|null $topicRow */
            $topicRow = Db::name('topic')->where('id', $target['bind_id'])->find();
            if ($topicRow === null) {
                // 与 resolveTargets() 的存在性检查之间的极小竞态窗口，同上
                // `type` 分支的处理口径——降级跳过，不抛异常。
                return;
            }

            $buffer->append($this->pageUrl($scheme, $domain, $this->buildContentPath('topic', $topicRow)));
        }
    }

    /**
     * 阶段 19「伪静态路由引擎」设计批次四（设计 §6）：sitemap 里每条内容
     * URL 统一改走 `UrlRuleService::build()`，不再自己拼 `'/vod/' . $id`
     * 这类字面路径——生成侧与反解侧（`UrlRuleDispatch`/`SeoMetaService::
     * parseRoute()`/`SeoMetaService::canonicalPath()`）、以及 301 跳转目标
     * （`UrlRuleService::buildFromResolved()`），读的是同一份 `url_rule`
     * 配置，对同一条内容给出同一个地址（回归见
     * `tests/Feature/Seo/UrlRuleAddressConsistencyHttpTest.php`）。
     *
     * **默认配置下不是逐字节一致，这是刻意的行为变化，不是回归**（本方法
     * 早期草稿的注释曾错误地写过"逐字节一致"，那份措辞与实际实现矛盾，
     * 已订正）：`url_rule` 的出厂默认模板本身带字面量 `.html` 后缀
     * （`ConfigService::SCOPES['url_rule']`），且 `type_id_mode` 默认为 0
     * （`{en}` 取数字主键而非真实 slug），一旦真正改走本方法就必然带上
     * 这个后缀/取值差异——这正是"接入 `UrlRuleService`"这件事本身要做的
     * 改动，不是可以规避的副作用。完整推理与验收记录见设计文档
     * "实现记录（RW-3：批次四）"一节；回归测试相应断言的是这个新形状
     * （`tests/Feature/Seo/SitemapUrlRuleHttpTest.php`），不是旧形状。
     *
     * `$row` 必须含 `id`（`type`/`topic`/`vod` 三类都有）；`en` 列在
     * `id_mode=1/2` 且模板用到 `{en}` 时才会被消费，其余情况原样忽略
     * （`UrlRuleTemplate::build()` 只按模板实际出现的占位符取值，见该类
     * 文档）。
     *
     * @param array<string, mixed> $row
     */
    private function buildContentPath(string $type, array $row): string
    {
        $id       = (int) $row['id'];
        $rawAlias = isset($row['en']) && is_string($row['en']) ? $row['en'] : null;

        return $this->urlRuleService->build($type, [
            'id' => $id,
            'en' => $this->urlRuleService->resolveAlias($type, $id, $rawAlias),
        ]);
    }

    /**
     * 按主键游标分批遍历表，绝不整表 `select()` 进内存（写法照抄
     * `MeiliReindexService::reindexTable()`）。
     *
     * @param array<string, int>                   $where
     * @param callable(array<string, mixed>): void  $onRow
     */
    private function walkTable(string $table, array $where, callable $onRow, bool $requireRecycledNull = false): void
    {
        $lastId = 0;

        while (true) {
            /** @var \think\db\Query $query */
            $query = Db::name($table);
            foreach ($where as $column => $value) {
                $query = $query->where($column, $value);
            }
            if ($requireRecycledNull) {
                $query = $query->whereNull('recycled_at');
            }
            // ：禁用分类（含父分类禁用的子分类）下的内容不进 sitemap（同 #1700）。
            $query = $this->typeVisibility->excludeDisabledFor($table, $query);

            /** @var array<int, array<string, mixed>> $rows */
            $rows = $query->where('id', '>', $lastId)->order('id', 'asc')->limit(self::DB_BATCH_SIZE)->select()->toArray();

            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                $onRow($row);
            }

            $lastId = (int) end($rows)['id'];
        }
    }

    /**
     * 独立审核第二轮 P1 返工：`$scheme` 由调用方（`build()`）针对整个
     * 域名只算一次并沿调用链传下来，不在遍历几万条 URL 的循环里对每条
     * URL 各调一次 `DomainResolver` 方法（后者每次都是一次 Valkey GET，
     * 见 `build()` 的注释）。
     */
    private function pageUrl(string $scheme, string $domain, string $path): string
    {
        return $scheme . '://' . $this->domainResolver->authorityFor($domain) . $this->withInstallDir($path);
    }

    /**
     * @param array<int, string> $shardKeys
     */
    private function renderSitemapIndex(array $shardKeys, string $generatedAt): string
    {
        $timestamp = strtotime($generatedAt);
        $lastmod   = date(DATE_ATOM, $timestamp !== false ? $timestamp : time());
        $base      = SitemapObjectKeys::publicBaseUrl() ?? '';

        $body = '';
        foreach ($shardKeys as $key) {
            $loc = $base . '/' . $key;
            $body .= '<sitemap><loc>' . htmlspecialchars($loc, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc><lastmod>' . $lastmod . '</lastmod></sitemap>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . $body . '</sitemapindex>';
    }

    /**
     * @return array{domain?: string, generated_at?: string, url_count?: int, shard_count?: int, shards?: array<int, string>}|null
     */
    private function readManifest(string $domain): ?array
    {
        try {
            $raw = Filesystem::disk('s3')->read(SitemapObjectKeys::manifestKey($domain));
        } catch (Throwable) {
            return null;
        }

        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    private function withInstallDir(string $path): string
    {
        return InstallDir::prefix($path, $this->installDir ??= InstallDir::current());
    }
}
