<?php

declare(strict_types=1);

namespace app\common\service\aichat\external;

use app\common\service\ConfigService;
use think\facade\Lang;
use think\facade\Log;
use Throwable;

/**
 * 站外目录联合检索（，v10 `ExternalFederationService::searchAndStore()`，`common/util/ExternalFederationService.php:15-70`）。
 *
 * 流程：`ext_enabled` 关闭或关键词为空 -> 空；缓存键 `sha1('ext|' . mid . '|' . 小写关键词)`；`ext_use_cache` 开且缓存命中（未过期）直接返回前 `limit` 条；
 * `ext_use_live` 关 -> 空；否则逐个已启用数据源搜索，每个都把数据源快照与条目写库，结果映射成公开形状并按 URL（小写）去重，非空则写缓存（TTL `max(60, ext_cache_ttl)`），
 * 返回前 `limit` 条（`limit` 缺省 `ext_merge_limit`，夹到 1..12）。条目：`{title, url, snippet, img, source:'external', provider, source_type:'database', resource_links}`；
 * 摘要优先数据源摘要（去标签、≤360 字），否则「副标题 · 日期 · ★评分」，再没有则用链接主机名。
 *
 * **与 v10 的差异**：(类别 1) 模块名 `manga` 对应 mid 12（v10 的 12 是 `plot`）；(类别 3) 任何数据源/库异常只记日志、返回已得结果（v10 库异常会冒泡成对话失败）；
 * (类别 1) 资源链接标题只分中文/其它两种，随界面语言（v10 随 `app.lang`）；(类别 2) 远端响应里的条目链接、封面、资源链接必须是 http/https，否则丢弃该项/该链接（v10 原样透传，`javascript:` 会进前端链接）。
 */
final class ExternalFederationService
{
    private const MIDS = ['vod' => 1, 'art' => 2, 'topic' => 3, 'actor' => 8, 'role' => 9, 'website' => 11, 'manga' => 12];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly ExternalSourceRegistry $registry,
        private readonly ExternalSourceRepository $repo,
    ) {
    }

    /**
     * @param array{limit?: int} $options
     *
     * @return list<array<string, mixed>>
     */
    public function searchAndStore(string $keyword, string $module, array $options = []): array
    {
        $cfg = $this->configService->get('ai_search');
        if (!(bool) $cfg['ext_enabled']) {
            return [];
        }
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }

        $mid      = self::MIDS[$module] ?? 0;
        $cacheTtl = max(60, (int) $cfg['ext_cache_ttl']);
        $limit    = max(1, min(12, (int) ($options['limit'] ?? $cfg['ext_merge_limit'])));
        $cacheKey = sha1('ext|' . $mid . '|' . mb_strtolower($keyword, 'UTF-8'));

        try {
            if ((bool) $cfg['ext_use_cache']) {
                $cached = $this->repo->getSearchCache($cacheKey);
                if ($cached !== []) {
                    return array_slice($cached, 0, $limit);
                }
            }
            if (!(bool) $cfg['ext_use_live']) {
                return [];
            }

            $out = [];
            foreach ($this->registry->enabled() as $code => $provider) {
                $owned = $this->repo->saveProviderSnapshot($code, $provider->label(), true, $this->registry->snapshotConf($code));
                $rows  = $provider->search($keyword, ['limit' => $limit]);
                if ($rows === []) {
                    continue;
                }
                if ($owned) {
                    // code 被 8E 资源站占用时不落库（条目会混进它名下），结果照常返回给对话
                    $this->repo->saveItems($code, $rows);
                }
                foreach ($rows as $row) {
                    $title = trim((string) ($row['item_title'] ?? ''));
                    $url   = trim((string) ($row['item_url'] ?? ''));
                    if ($title === '' || $url === '' || !ExternalSourceHttp::isHttpUrl($url)) {
                        continue;
                    }
                    $cover = trim((string) ($row['item_cover'] ?? ''));
                    $out[] = [
                        'title'  => $title, 'url' => $url, 'snippet' => $this->snippet($row), 'img' => ExternalSourceHttp::isHttpUrl($cover) ? $cover : '',
                        'source' => 'external', 'provider' => $code, 'source_type' => 'database', 'resource_links' => $this->resourceLinks($row),
                    ];
                }
            }
            $out = $this->dedupeByUrl($out);
            if ($out !== []) {
                $this->repo->saveSearchCache($cacheKey, $keyword, $mid, 'mixed', $out, $cacheTtl);
            }

            return array_slice($out, 0, $limit);
        } catch (Throwable $e) {
            Log::warning('ai_search.external_federation_failed ' . $e::class);

            return [];
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function snippet(array $row): string
    {
        $s = trim(strip_tags((string) ($row['item_snippet'] ?? '')));
        if ($s !== '') {
            return $this->truncate($s, 360);
        }
        $parts = [];
        foreach (['item_subtitle', 'item_release_date'] as $key) {
            $v = trim((string) ($row[$key] ?? ''));
            if ($v !== '') {
                $parts[] = $v;
            }
        }
        $score = (float) ($row['item_score'] ?? 0);
        if ($score > 0) {
            $parts[] = '★ ' . round($score, 1);
        }
        $url = trim((string) ($row['item_url'] ?? ''));
        if ($parts === [] && $url !== '') {
            $host = parse_url($url, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $parts[] = $host;
            }
        }

        return $this->truncate(implode(' · ', $parts), 360);
    }

    private function truncate(string $text, int $max): string
    {
        return $text === '' || mb_strlen($text) <= $max ? $text : mb_substr($text, 0, max(1, $max - 1)) . '…';
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function dedupeByUrl(array $items): array
    {
        $seen = [];
        $out  = [];
        foreach ($items as $item) {
            $url = strtolower(trim((string) $item['url']));
            if ($url === '' || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = 1;
            $out[]      = $item;
        }

        return $out;
    }

    /**
     * 主链接 + payload 里的 `share_url`/`alt`/`mobile_url`/`url`（与主链接相同或空的跳过），最多 4 个。
     *
     * @param array<string, mixed> $row
     *
     * @return list<array{title: string, url: string}>
     */
    private function resourceLinks(array $row): array
    {
        $links   = [];
        $mainUrl = trim((string) ($row['item_url'] ?? ''));
        if ($mainUrl !== '') {
            $links[] = ['title' => $this->linkTitle('detail'), 'url' => $mainUrl];
        }
        $payload = !empty($row['item_payload']) ? json_decode((string) $row['item_payload'], true) : [];
        $payload = is_array($payload) ? $payload : [];
        foreach (['share_url', 'alt', 'mobile_url', 'url'] as $key) {
            if (empty($payload[$key])) {
                continue;
            }
            $u = trim((string) $payload[$key]);
            if ($u === '' || $u === $mainUrl || !ExternalSourceHttp::isHttpUrl($u)) {
                continue;
            }
            $links[] = ['title' => $this->linkTitle($key), 'url' => $u];
        }

        return array_slice($links, 0, 4);
    }

    private function linkTitle(string $key): string
    {
        if (str_starts_with(strtolower(Lang::getLangSet()), 'zh')) {
            return ['detail' => '详情', 'share_url' => '分享页', 'alt' => '备用页', 'mobile_url' => '移动端', 'url' => '链接'][$key] ?? '链接';
        }

        return ['detail' => 'Detail', 'share_url' => 'Share', 'alt' => 'Alt', 'mobile_url' => 'Mobile', 'url' => 'Link'][$key] ?? 'Link';
    }
}
