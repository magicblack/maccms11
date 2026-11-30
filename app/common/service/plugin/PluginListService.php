<?php

declare(strict_types=1);

namespace app\common\service\plugin;

use app\common\plugin\PluginManager;
use app\common\service\ConfigService;

/**
 * 后台本地插件列表：
 * 先按关键词过滤（`slug`/`name`/`intro` 任一不区分大小写包含；v10 是 `name`/`intro`/`title`，v11 的 `name` 即 v10 的 `title`，
 * `slug` 即 v10 的 `name`），`total` 取过滤后条数，再按 `offset`/`limit` 截取（`limit` 为 0 不截取）。
 *
 * 旧目录只在 `$withLegacyMeta` 且 `plugin_market.legacy_catalog` 打开时合并，只补本地为空的 `intro`/`author`/`image`
 * （v10 还补 `title`；v11 的 `name` 必填，不会为空）。价格 v11 本地没有，只取旧目录，没有为 `0.00`（同 v10 缺省）。
 * 照 v10 先过滤、后补元数据，所以关键词只匹配本地字段。
 */
final class PluginListService
{
    private const LEGACY_FIELDS = ['intro', 'author', 'image'];

    public function __construct(
        private readonly PluginManager $pluginManager,
        private readonly LegacyAddonCatalogService $legacyCatalog,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int, legacy_catalog: bool}
     */
    public function list(string $search, int $offset, int $limit, bool $withLegacyMeta): array
    {
        $keyword = mb_strtolower(trim($search));
        $rows    = [];
        foreach ($this->pluginManager->list() as $row) {
            if ($keyword !== '' && !self::matches($row, $keyword)) {
                continue;
            }
            $rows[] = $row;
        }

        $catalog = $withLegacyMeta && ($this->configService->get('plugin_market')['legacy_catalog'] ?? true) === true ? $this->legacyCatalog->catalog() : [];
        foreach ($rows as $index => $row) {
            $meta = $catalog[strtolower(str_replace('-', '_', (string) $row['slug']))] ?? null;
            if ($meta !== null) {
                foreach (self::LEGACY_FIELDS as $field) {
                    if ((string) ($row[$field] ?? '') === '' && $meta[$field] !== '') {
                        $row[$field] = $meta[$field];
                    }
                }
                $row['price']       = $meta['price'] !== '' ? $meta['price'] : '0.00';
                $row['legacy_meta'] = true;
            }
            $row['image'] = LegacyAddonCatalogService::image($row['image'] ?? '');
            $rows[$index] = $row;
        }

        $total = count($rows);
        if ($limit > 0) {
            $rows = array_slice($rows, $offset, $limit);
        }

        return ['items' => $rows, 'total' => $total, 'legacy_catalog' => $catalog !== []];
    }

    /** @param array<string, mixed> $row */
    private static function matches(array $row, string $keyword): bool
    {
        foreach (['slug', 'name', 'intro'] as $field) {
            if (str_contains(mb_strtolower((string) ($row[$field] ?? '')), $keyword)) {
                return true;
            }
        }

        return false;
    }
}
