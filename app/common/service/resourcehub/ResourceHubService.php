<?php

declare(strict_types=1);

namespace app\common\service\resourcehub;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\CollectService;
use think\facade\Db;

/**
 * 资源站中心编排层（阶段 18N-A「资源站中心对齐 v10」计划）：把云端目录
 * （`ResourceHubCatalogService`）、自定义站点（`ext_provider`）、健康检测
 * 结果（`ResourceSiteCheckService`/`collect`）拼成后台资源站中心需要的
 * 视图，并提供「已知 URL」判定——`POST /admin/resource-center/check` 的
 * 硬约束（计划 §2.2）：只接受出现在 云端目录 ∪ `ext_provider` ∪
 * `collect` 三者之一的 URL，不能变成任意地址探测器。
 */
final class ResourceHubService
{
    public function __construct(
        private readonly ResourceHubCatalogService $catalogService,
        private readonly CollectService $collectService,
    ) {
    }

    /**
     * @return array{categories: array<string, array<int, array<string, mixed>>>, cloud_unavailable: bool}
     */
    public function catalog(): array
    {
        $result  = $this->catalogService->fetchSites();
        $grouped = ResourceHubCatalogService::group($result['sites']);
        $custom  = $this->customSites();

        $allUrls = array_column($custom, 'url');
        foreach ($grouped as $sites) {
            foreach ($sites as $site) {
                $allUrls[] = (string) ($site['url'] ?? '');
            }
        }
        $allUrls = array_values(array_unique(array_filter($allUrls, static fn (string $u): bool => $u !== '')));

        $collectIds  = $this->collectIdsByUrl($allUrls);
        $healthByUrl = $this->healthByUrl($allUrls);

        $categories = [];
        foreach ($grouped as $category => $sites) {
            $categories[$category] = array_map(fn (array $site): array => $this->enrich($site, $collectIds, $healthByUrl), $sites);
        }
        $categories['custom'] = array_map(fn (array $site): array => $this->enrich($site, $collectIds, $healthByUrl), $custom);

        return ['categories' => $categories, 'cloud_unavailable' => $result['cloud_unavailable']];
    }

    /**
     * @param array<int, string> $urls
     *
     * @return array<string, int>
     */
    private function collectIdsByUrl(array $urls): array
    {
        if ($urls === []) {
            return [];
        }

        $rows = Db::name('collect')->whereIn('url', $urls)->field(['id', 'url'])->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['url']] = (int) $row['id'];
        }

        return $result;
    }

    /**
     * @param array<int, string> $urls
     *
     * @return array<string, array{status: int, checked_at: string|null, latency_ms: int|null, error: string}>
     */
    private function healthByUrl(array $urls): array
    {
        if ($urls === []) {
            return [];
        }

        $hashToUrl = [];
        foreach ($urls as $url) {
            $hashToUrl[ResourceSiteUrlNormalizer::hash($url)] = $url;
        }

        $rows = Db::name('resource_site_check')->whereIn('url_hash', array_keys($hashToUrl))->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $url = $hashToUrl[(string) $row['url_hash']] ?? null;
            if ($url === null) {
                continue;
            }
            $result[$url] = [
                'status'     => (int) $row['check_status'],
                'checked_at' => $row['checked_at'],
                'latency_ms' => $row['check_latency_ms'] === null ? null : (int) $row['check_latency_ms'],
                'error'      => (string) $row['check_error'],
            ];
        }

        return $result;
    }

    /**
     * 按 URL 校验并解析出发起探测所需的上下文（`type`/`appid`/`appkey`/
     * `param`）。查找顺序：`collect`（已加入采集，用它自己的鉴权信息）→
     * `ext_provider`（自定义站点）→ 云端目录（公开地址，恒无鉴权信息，
     * `type` 取目录里登记的值，登记缺失时回退调用方传入的 `$requestedType`）。
     * 三者都没有命中即拒绝——计划 §2.2 硬约束、也是 §5.3 敏感性验证第 1
     * 条要守住的防线。
     *
     * @return array{type: int, appid: string, appkey: string, param: string}
     */
    public function resolveKnownUrl(string $url, int $requestedType): array
    {
        $collect = Db::name('collect')->where('url', $url)->find();
        if ($collect !== null) {
            return [
                'type'   => (int) $collect['type'],
                'appid'  => (string) $collect['appid'],
                'appkey' => (string) $collect['appkey'],
                'param'  => (string) $collect['param'],
            ];
        }

        foreach ($this->customSites() as $site) {
            if ($site['url'] === $url) {
                return [
                    'type'   => (int) $site['type'],
                    'appid'  => (string) $site['appid'],
                    'appkey' => (string) $site['appkey'],
                    'param'  => (string) $site['param'],
                ];
            }
        }

        $cloudSites = $this->catalogService->fetchSites()['sites'];
        foreach ($cloudSites as $site) {
            if (($site['url'] ?? null) === $url) {
                return ['type' => (int) ($site['type'] ?? $requestedType), 'appid' => '', 'appkey' => '', 'param' => ''];
            }
        }

        throw new ApiException(ErrorCode::ResourceHubUnknownUrl);
    }

    /**
     * @return array{collect: array<string, mixed>, created: bool}
     */
    public function addToCollect(string $url): array
    {
        $entry = $this->findCatalogEntry($url);
        if ($entry === null) {
            throw new ApiException(ErrorCode::ResourceHubUnknownUrl);
        }

        $existing = Db::name('collect')->where('url', $url)->find();
        if ($existing !== null) {
            return ['collect' => $this->collectService->detail((int) $existing['id']), 'created' => false];
        }

        $collect = $this->collectService->create([
            'name' => $entry['name'],
            'url'  => $url,
            'type' => (int) ($entry['type'] ?? 1),
            'mid'  => $this->resolveMid($entry),
        ]);

        // ：v10 迁移时把「加了自定义资源站但没加进采集站」的孤儿绑定暂存到
        // 该源上（`conf.pending_binding`），加入采集时带上；只保留目标分类存在且 mid
        // 一致的项，其余（分类已删/类型不符）丢弃，不阻断加入采集。
        $pending = $this->validPendingBindings($entry, (int) $collect['id']);
        if ($pending !== []) {
            $collect = $this->collectService->bindMany((int) $collect['id'], $pending);
        }

        return ['collect' => $collect, 'created' => true];
    }

    /**
     * 资源站中心按 URL 的一键操作要先有一条 `collect` 行：
     * 已有同 URL 的行直接复用（包括只存在于 `collect`、不在目录里的地址），否则走 {@see addToCollect()}
     * （URL 须在云端目录 ∪ 自定义站点内）。
     *
     * @return array{collect_id: int, collect_created: bool}
     */
    public function ensureCollect(string $url): array
    {
        $existing = Db::name('collect')->where('url', $url)->value('id');
        if ($existing !== null) {
            return ['collect_id' => (int) $existing, 'collect_created' => false];
        }

        $result = $this->addToCollect($url);

        return ['collect_id' => (int) $result['collect']['id'], 'collect_created' => $result['created']];
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, int>
     */
    private function validPendingBindings(array $entry, int $collectId): array
    {
        $pending = (array) ($entry['pending_binding'] ?? []);
        if ($pending === []) {
            return [];
        }

        $collect = Db::name('collect')->where('id', $collectId)->find();
        $mid     = $collect === null ? (int) ($entry['mid'] ?? 0) : (int) $collect['mid'];

        $valid = [];
        foreach ($pending as $remoteId => $typeId) {
            $type = Db::name('type')->where('id', (int) $typeId)->find();
            if ($type === null || (int) $type['mid'] !== $mid) {
                continue;
            }
            $valid[(string) $remoteId] = (int) $typeId;
        }

        return $valid;
    }

    /**
     * 一键加入采集的内容类型（18N-A 验收返工第 3 条，取代原先「固定按
     * vod 建行」的偏离）：自定义站点（`ext_provider`，见 `customSites()`）
     * 自带明确的 `mid`（来自站长在 `conf.mid` 里的配置），原样使用。
     * 云端目录条目不携带内容类型字段，按 v10 分类语义推断——`art`
     * （资讯）按 `mid=2`（文章）建行，其余分类（`main`/`vod`/`short`/
     * `anime`/`midnight`，以及任何未知分类）按 `mid=1`（vod）建行；站长
     * 加入后仍可在采集详情里手动改。
     *
     * @param array<string, mixed> $entry
     */
    private function resolveMid(array $entry): int
    {
        if (array_key_exists('mid', $entry)) {
            return (int) $entry['mid'];
        }

        return (string) ($entry['category'] ?? '') === 'art' ? 2 : 1;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findCatalogEntry(string $url): ?array
    {
        foreach ($this->customSites() as $site) {
            if ($site['url'] === $url) {
                return $site;
            }
        }

        foreach ($this->catalogService->fetchSites()['sites'] as $site) {
            if (($site['url'] ?? null) === $url) {
                return $site;
            }
        }

        return null;
    }

    /**
     * `custom` 分类：来自 `ext_provider`（计划 §2.1），字段形状与云端目录
     * 条目对齐，供 `enrich()`/`findCatalogEntry()`/`resolveKnownUrl()`
     * 统一处理。
     *
     * @return array<int, array<string, mixed>>
     */
    private function customSites(): array
    {
        $rows   = Db::name('ext_provider')->select()->toArray();
        $result = [];
        foreach ($rows as $row) {
            $conf = (array) json_decode((string) $row['conf'], true);
            $url  = (string) ($conf['url'] ?? '');
            if ($url === '') {
                continue;
            }
            $result[] = [
                'name'      => (string) $row['name'],
                'url'       => $url,
                'type'      => (int) ($conf['collect_type'] ?? 1),
                'mid'       => (int) ($conf['mid'] ?? 1),
                'category'  => 'custom',
                'recommend' => 0,
                'verified'  => 0,
                'remark'    => (string) ($conf['remark'] ?? ''),
                'appid'     => (string) ($conf['appid'] ?? ''),
                'appkey'    => (string) ($conf['appkey'] ?? ''),
                'param'     => (string) ($conf['param'] ?? ''),
                // ：迁移暂存的孤儿绑定（加入采集时带上），非 API 输出字段。
                'pending_binding' => (array) ($conf['pending_binding'] ?? []),
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed>          $site
     * @param array<string, int>            $collectIds
     * @param array<string, array{status: int, checked_at: string|null, latency_ms: int|null, error: string}> $healthByUrl
     *
     * @return array<string, mixed>
     */
    private function enrich(array $site, array $collectIds, array $healthByUrl): array
    {
        $url    = (string) ($site['url'] ?? '');
        $health = $healthByUrl[$url] ?? ['status' => 0, 'checked_at' => null, 'latency_ms' => null, 'error' => ''];

        return [
            'name'      => (string) ($site['name'] ?? ''),
            'url'       => $url,
            'type'      => (int) ($site['type'] ?? 1),
            'category'  => (string) ($site['category'] ?? ''),
            'recommend' => (int) ($site['recommend'] ?? 0),
            'verified'  => (int) ($site['verified'] ?? 0),
            'remark'    => (string) ($site['remark'] ?? ''),
            'health'    => [
                'check_status'     => $health['status'],
                'checked_at'       => $health['checked_at'],
                'check_latency_ms' => $health['latency_ms'],
                'check_error'      => $health['error'],
            ],
            'collect_id' => $collectIds[$url] ?? null,
        ];
    }
}
