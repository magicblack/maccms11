<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\service\ConfigService;
use app\common\service\DomainResolver;
use app\common\service\TypeVisibilityService;
use app\common\service\UrlRuleService;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

/**
 * `static:build` 的业务逻辑（阶段 14「SEO、静态化、多域名」计划任务包
 * 14D「可选静态产物」）。
 *
 * ## 产物是什么：SEO 数据快照，不是 HTML（关键设计问题的结论）
 *
 * v11 是前后端分离架构，后端没有任何模板引擎/渲染链路（`theme/` 属于
 * 前端，本包不碰，见任务描述）。因此"静态化"在这里**不可能**是
 * "把页面渲染成 HTML 落盘"——那既超出本包范围（要引入一套渲染引擎），
 * 也直接违反取舍 1（无状态铁律）。本包交付的产物是**数据快照 JSON**：
 * 每个产物是 `GET /api/seo/meta`（{@see SeoMetaService::meta()}）针对
 * 某个具体页面路径会返回的同一份 title/description/keywords/canonical/
 * alternate/og 数据，加上少量定位信息（`path`/主键），预先算好后写入
 * 对象存储，格式与 14C 已交付、已测试的 SEO 数据管线完全一致，不重新
 * 发明一套内容格式。
 *
 * **为什么不是"直接把内容 API（如 `/api/vod/{id}`）响应缓存下来"**：
 * 那是一个更大的动作——完整内容负载（简介、演员、剧集列表……）比
 * SEO 元数据大得多，也属于内容域自己的响应契约，本包无意重新定义或
 * 复制它；`static:build` 的价值主张specifically 是"把 SEO `<head>` 数据
 * 从一堆零散的 `GET /api/seo/meta?path=...` 请求，变成运营方主动、
 * 批量、可控地预生成好的对象存储文件"。
 *
 * **为什么不是"直接让 CDN 缓存 `GET /api/seo/meta` 的响应"**：
 * 1. HTTP 边缘缓存要求先有一次真实请求"预热"该 URL，缓存过期/被清空后
 *    的第一个访客仍然会打到源站，`static:build` 是运营方主动批量灌好
 *    一批"已知良好"的产物，不依赖用户流量触发。
 * 2. HTTP 缓存的失效依赖 CDN 侧的 TTL/清除 API，属于 `../deploy/` 之外
 *    的配置，本仓库管不到；对象存储产物的刷新完全由本仓库的一条命令
 *    决定，运营方能确切知道"现在服务的是哪一次生成的结果"。
 * 3. 对象存储上的产物在源站不可用时依然可由 CDN 直接回源到对象存储
 *    继续提供服务（源站与"静态数据"的可用性彼此解耦），纯 HTTP 缓存
 *    做不到这一点——源站彻底下线时，未命中缓存的路径没有任何数据可读。
 *
 * ## 路径形状：改走 `UrlRuleService::build()`（阶段 19「伪静态路由引擎」
 * 设计批次四验收返工，2026-09-25，取代下面这段已过期的原始设计记录）
 *
 * **原始设计记录（14D 交付时，已不再适用，保留存档）**：14D 交付时
 * `url_rule` 本身尚未接入任何路由/渲染链路，且 `SeoMetaService::
 * parseRoute()` 只按 `preg_match('/^\d+$/', ...)` 识别详情页分段，
 * 传一个 `.html` 后缀的路径进去会被误判成 `other`（退化为 home 桶模板）
 * ——因此当时选择照抄 `SitemapBuildService::collectUrls()` 的写法，直接
 * 用 `'/vod/' . $id`/`'/type/' . $row['en']` 这类当前真实生效的原始路由
 * 形状，不接入尚未生效、且与 `parseRoute()` 不兼容的 `url_rule` 模板。
 *
 * **两个前提阶段 19 都已经解决**：批次三接入 `UrlRuleDispatch` 兜底路由，
 * `url_rule` 模板生成的地址真正可达；批次四把 `SeoMetaService::
 * parseRoute()` 升级为"原生形状识别失败后再用 `UrlRuleService::
 * parseAny()` 兜底反解"，`.html` 等自定义形状不再退化成首页桶。当时选择
 * 照抄原生形状写法的两条理由都已不成立，继续保留会产生一个新的、比原来
 * 更隐蔽的问题：本类 `writeArtifact()` 把 `$path`（原生形状）同时用作
 * 顶层 `path` 字段与 `SeoMetaService::meta($path)` 的入参——`meta()`
 * 内部识别内容仍然正确（`parseRoute()` 两段判断都认得原生形状），但其
 * 返回的 `canonical` 字段（验收返工后）已经改由 `UrlRuleService::build()`
 * 按**当前**规则重新生成，不再回显调用方传入的 `$path`——如果本类的
 * `path` 字段继续用原生形状硬编码，会在同一个 JSON 产物内部制造出
 * `path` 与 `meta.canonical` 两个不同地址，这正是本次验收返工要消灭的
 * 那类"同一内容两个地址"问题的一个新变种。因此本类的路径构造改为与
 * `SitemapBuildService::buildContentPath()` 同一写法，`path` 字段与
 * `meta.canonical` 由此天然一致（都读同一份 `url_rule` 配置）。
 *
 * 默认配置下不是逐字节一致（`url_rule` 出厂模板带 `.html` 后缀），与
 * `SitemapBuildService`/`SeoPushService` 同一份"接入即改变默认输出形状"
 * 的刻意行为变化，详见设计文档"实现记录（RW-3：批次四）"一节。
 *
 * ## 域名范围：只生成 `canonicalDomain()`，不做 sitemap 式的多域名扇出
 *
 * 计划原文只要求"按范围（home/type/vod）、带上限、可中断"，未提及多域名
 * 扇出；`type`/`topic` 绑定域名各自只服务一个子集内容，`static:build`
 * 的 `--scope=type/vod` 已经是"这一类内容的一部分"（受 `--limit`
 * 限定），与"某个绑定域名对应的那个子集"是两个不同维度的裁剪，同时做
 * 容易和 sitemap 的域名语义混淆。本包只服务站点主域
 * （`DomainResolver::canonicalDomain()`），移动端域名与站点主域共享
 * 同一份数据（取舍 7），本身也不需要单独生成。
 *
 * ## 协议：委托给 `SeoMetaService`，不在本类重复判断
 *
 * `meta` 字段里的 `canonical`/`alternate` 两个绝对 URL 完全由
 * `SeoMetaService::meta()` 产出，该方法内部已经实现了 14C 独立审核
 * 两轮才定型的协议判断（canonical 用 `DomainResolver::canonicalScheme()`
 * 的"矛盾则不猜"、alternate 用 `bestEffortScheme()` 的"尽力而为"）。
 * 本类自身除了选择要生成哪个域名（`canonicalDomain()`）之外，不再直接
 * 调用这两个协议方法——避免在第二个地方重新实现同一个已经过两轮审核
 * 才定型的信任判断，产生两处实现随时间漂移的风险。
 *
 * ## 内存策略
 *
 * 照抄 `SitemapBuildService::walkTable()` 的按主键游标分批（`WHERE id >
 * $lastId ORDER BY id LIMIT $batchSize`），单批固定 {@see DB_BATCH_SIZE}
 * 行，且每批大小额外裁剪到"不超过剩余还需要生成的产物数"，不会因为
 * `--limit` 很小而仍然整批扫 1000 行。
 *
 * ## 可中断语义
 *
 * `$shouldStop` 由调用方（`\app\common\command\StaticBuild`）在真实运行
 * 时接一个 `pcntl` 信号标志：收到 `SIGINT`/`SIGTERM` 后置位，本类在
 * **每写完一个产物之后**检查一次，检测到即停止本次遍历，不再继续查询
 * 下一批。测试环境无需真实发信号，直接注入一个"调用 N 次后返回 true"
 * 的闭包即可确定性地模拟"在第 N 个产物之后被中断"，这与真实信号处理的
 * 触发点完全一致（同一个检查点，只是标志的来源不同）。
 *
 * **中断后的一致性**：
 * - 已经写完的每个产物本身都是独立、自完备的 JSON（一次
 *   `Filesystem::write()` 完整写入一个 key），不存在"半成品"文件。
 * - **manifest 与旧产物清理只在一次遍历自然结束（跑到 `--limit` 或表尾）
 *   后才发生**（{@see writeManifest()} 的 `$complete` 参数），中断时
 *   直接跳过，保留上一次成功完整运行留下的 manifest 原样不动——照抄
 *   `SitemapBuildService::buildForTarget()` 的既定设计（manifest 只在
 *   整个 `build()` 调用走到最后才落盘，中途异常/中断不会碰它）。这样
 *   "当前已发布的产物集合"（manifest 描述的那个集合）永远只由"上一次
 *   完整跑完的运行"决定，不会因为一次中断而变得残缺或指向不存在的文件；
 *   代价是被中断的这次运行里已经写入的对象存储更新（对已存在的 id 是
 *   刷新，是正确的新内容）暂时不会体现在 manifest 里，要等下一次完整
 *   运行才被承认——这是可接受的最终一致性窗口，不是数据错误。
 * - 下一次运行**不是断点续传**，而是一次全新的、按主键升序的确定性
 *   遍历（同 sitemap:build），因此重复执行不会遗漏也不会重复：只要
 *   数据库当前状态不变，多次完整运行的结果完全一致。
 */
final class StaticBuildService
{
    /** @var array<int, string> */
    public const VALID_SCOPES = ['home', 'type', 'vod'];

    private const DB_BATCH_SIZE = 1000;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly DomainResolver $domainResolver,
        private readonly SeoMetaService $seoMetaService,
        private readonly UrlRuleService $urlRuleService,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
    }

    public static function isValidScope(string $scope): bool
    {
        return in_array($scope, self::VALID_SCOPES, true);
    }

    /**
     * @return array{scope: string, domain: ?string, generated: int, limit: int, interrupted: bool, skipped_reason: ?string}
     */
    public function build(string $scope, int $limit, ?callable $shouldStop = null): array
    {
        if (!self::isValidScope($scope)) {
            throw new InvalidArgumentException('unsupported scope: ' . $scope . '（合法值：' . implode('/', self::VALID_SCOPES) . '）');
        }

        if ($limit < 1) {
            throw new InvalidArgumentException('limit 必须是正整数');
        }

        $static = $this->configService->get('static');
        if ($static['enabled'] !== true) {
            throw new RuntimeException('静态产物功能当前处于关闭状态（config.static.enabled=false）');
        }

        $domain = $this->domainResolver->canonicalDomain();
        if ($domain === null) {
            Log::record('static:build 跳过：未配置站点主域（site.url 为空或无法解析出合法 host），无法确定产物归属的域名', 'warning');

            return ['scope' => $scope, 'domain' => null, 'generated' => 0, 'limit' => $limit, 'interrupted' => false, 'skipped_reason' => 'no_domain'];
        }

        $prefix = StaticObjectKeys::normalizePrefix((string) $static['object_prefix']);
        $shouldStop ??= static fn (): bool => false;

        if ($scope === 'home') {
            $result = $this->buildHome($domain, $prefix);
        } else {
            // isValidScope() 已确认 $scope 只可能是 home/type/vod 之一，
            // 走到这里必是 type 或 vod，两者共用 buildList()。
            $result = $this->buildList($domain, $prefix, $scope, $limit, $shouldStop);
        }

        return array_merge($result, ['scope' => $scope, 'domain' => $domain, 'limit' => $limit, 'skipped_reason' => null]);
    }

    /**
     * @return array{generated: int, interrupted: bool}
     */
    private function buildHome(string $domain, string $prefix): array
    {
        $payload = [
            'domain'       => $domain,
            'scope'        => 'home',
            'path'         => '/',
            'meta'         => $this->seoMetaService->meta('/'),
            'generated_at' => date('Y-m-d H:i:s'),
        ];

        $key = StaticObjectKeys::artifactKey($prefix, $domain, 'home', 'index');
        Filesystem::disk('s3')->write($key, self::encode($payload, $key));

        $this->writeManifest($prefix, $domain, 'home', [$key], complete: true);

        return ['generated' => 1, 'interrupted' => false];
    }

    /**
     * `type`/`vod` 共用的分批生成逻辑，唯一差异是取数表与路径拼法，抽成
     * `$scope` 参数分支而不是复制两份循环骨架。
     *
     * @return array{generated: int, interrupted: bool}
     */
    private function buildList(string $domain, string $prefix, string $scope, int $limit, callable $shouldStop): array
    {
        $keys        = [];
        $interrupted = false;
        $lastId      = 0;

        while (count($keys) < $limit) {
            $remaining = $limit - count($keys);
            $rows      = $this->fetchBatch($scope, $lastId, min(self::DB_BATCH_SIZE, $remaining));

            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                if ($shouldStop()) {
                    $interrupted = true;
                    break 2;
                }

                $keys[] = $this->writeArtifact($domain, $prefix, $scope, $row);

                if (count($keys) >= $limit) {
                    break 2;
                }
            }

            $lastId = (int) end($rows)['id'];
        }

        $this->writeManifest($prefix, $domain, $scope, $keys, complete: !$interrupted);

        return ['generated' => count($keys), 'interrupted' => $interrupted];
    }

    /**
     * 按主键游标分批取数（写法照抄 `SitemapBuildService::walkTable()`），
     * 绝不整表 `select()` 进内存。
     *
     * **`status`/`recycled_at` 过滤是内容可见性红线，不是性能优化**
     * （独立审核 P1 返工）：产物一旦写入对象存储就交给 CDN 直接分发，不再
     * 经过任何应用层可见性判断——这三处 `where` 任一被误删，待审/已下架/
     * 已回收内容的 SEO 元数据（标题、简介等）都会被预生成进公开可读的
     * 对象存储，是内容可见性泄露而不是单纯的测试覆盖缺口。测试矩阵里
     * 专门插入了不可见的 `type`/`vod` 行断言其不出现在产物或 manifest
     * 里（`tests/Feature/Seo/StaticBuildTest.php`），并对这三处各自单独
     * 做过删行敏感性验证（6/6 全红，见交付报告）。
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchBatch(string $scope, int $lastId, int $batchSize): array
    {
        if ($scope === 'type') {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = Db::name('type')
                ->where('status', 1)
                ->where('id', '>', $lastId)
                ->order('id', 'asc')
                ->limit($batchSize)
                ->select()
                ->toArray();

            return $rows;
        }

        // ：禁用分类（含父分类禁用的子分类）下的视频详情页不生成（同 #1700，详情已 404）。
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->typeVisibility->excludeDisabled(Db::name('vod')
            ->where('status', 1)
            ->whereNull('recycled_at'))
            ->where('id', '>', $lastId)
            ->order('id', 'asc')
            ->limit($batchSize)
            ->select()
            ->toArray();

        return $rows;
    }

    /**
     * `$path` 的生成方式与 `SitemapBuildService::buildContentPath()` 完全
     * 一致（同一个 `UrlRuleService::build()`/`resolveAlias()` 调用组合），
     * 保证本类顶层 `path` 字段与它同一次调用产出的 `meta.canonical` 不会
     * 打架（见类文档「路径形状」一节的验收返工说明）。
     *
     * @param array<string, mixed> $row
     */
    private function writeArtifact(string $domain, string $prefix, string $scope, array $row): string
    {
        $id = (int) $row['id'];

        if ($scope === 'type') {
            $path = $this->urlRuleService->build('type', [
                'id' => $id,
                'en' => $this->urlRuleService->resolveAlias('type', $id, isset($row['en']) && is_string($row['en']) ? $row['en'] : null),
            ]);
            $payload = [
                'domain'       => $domain,
                'scope'        => 'type',
                'type_id'      => $id,
                'en'           => (string) $row['en'],
                'path'         => $path,
                'meta'         => $this->seoMetaService->meta($path),
                'generated_at' => date('Y-m-d H:i:s'),
            ];
        } else {
            $path = $this->urlRuleService->build('vod', [
                'id' => $id,
                'en' => $this->urlRuleService->resolveAlias('vod', $id, isset($row['en']) && is_string($row['en']) ? $row['en'] : null),
            ]);
            $payload = [
                'domain'       => $domain,
                'scope'        => 'vod',
                'id'           => $id,
                'path'         => $path,
                'meta'         => $this->seoMetaService->meta($path),
                'generated_at' => date('Y-m-d H:i:s'),
            ];
        }

        $key = StaticObjectKeys::artifactKey($prefix, $domain, $scope, (string) $id);
        Filesystem::disk('s3')->write($key, self::encode($payload, $key));

        return $key;
    }

    /**
     * manifest 只在 `$complete` 为 `true`（本次遍历自然结束，没有被
     * `$shouldStop` 打断）时落盘并清理旧产物，见类文档「可中断语义」。
     *
     * @param array<int, string> $keys
     */
    private function writeManifest(string $prefix, string $domain, string $scope, array $keys, bool $complete): void
    {
        if (!$complete) {
            return;
        }

        $manifestKey = StaticObjectKeys::manifestKey($prefix, $domain, $scope);
        $previous    = $this->readManifest($manifestKey);
        /** @var array<int, string> $previousKeys */
        $previousKeys = is_array($previous['keys'] ?? null) ? $previous['keys'] : [];

        $manifest = [
            'domain'       => $domain,
            'scope'        => $scope,
            'generated_at' => date('Y-m-d H:i:s'),
            'count'        => count($keys),
            'keys'         => $keys,
        ];

        Filesystem::disk('s3')->write($manifestKey, self::encode($manifest, $manifestKey));

        foreach (array_diff($previousKeys, $keys) as $staleKey) {
            try {
                Filesystem::disk('s3')->delete($staleKey);
            } catch (Throwable $e) {
                Log::record("static:build 清理旧产物失败 domain={$domain} scope={$scope} key={$staleKey}：" . $e->getMessage(), 'warning');
            }
        }
    }

    /**
     * @return array{domain?: string, scope?: string, generated_at?: string, count?: int, keys?: array<int, string>}|null
     */
    private function readManifest(string $manifestKey): ?array
    {
        try {
            $raw = Filesystem::disk('s3')->read($manifestKey);
        } catch (Throwable) {
            return null;
        }

        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function encode(array $payload, string $key): string
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new RuntimeException("static:build 产物序列化失败 key={$key}");
        }

        return $encoded;
    }
}
