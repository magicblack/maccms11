<?php

declare(strict_types=1);

namespace app\common\util;

use app\Request;

/**
 * 分类内容列表默认 `per_page`：按 PC / H5 网格列数取整，避免末行留空位。
 *
 * 主题 `type-show.css` 列数事实：
 * - &lt;480px：竖图 3 列 / 横图 2 列
 * - 480–820px：4 列
 * - ≥821px：5 列
 *
 * 因此 H5 默认 24（2/3/4 的公倍数，贴近原默认 20），PC 默认 20（5 列整除）。
 * 仅在查询串未显式传 `per_page` 时生效；显式传入仍走原有 1–100 校验。
 *
 * 须在 `PageCacheGate` 建 key **之前**写入 `Request::get()`，否则 PC/H5
 * 会互相命中对方缓存（白名单含 `per_page`，见 `Type::CONTENT_LIST_QUERY_KEYS`）。
 */
final class CatalogListPerPage
{
    public const MOBILE = 24;

    public const PC = 20;

    public static function defaultForRequest(Request $request): int
    {
        $domainMobile = is_array($request->domainContext)
            && !empty($request->domainContext['is_mobile']);
        $ua = $request->header('User-Agent');
        $ua = is_string($ua) ? $ua : '';

        if ($domainMobile || MobileUserAgentDetector::isMobile($ua)) {
            return self::MOBILE;
        }

        return self::PC;
    }

    /**
     * 未传 `per_page` 时写入设备默认值，并回写到 Request，供缓存 key 与列表查询共用。
     *
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    public static function ensureInQuery(Request $request, array $query): array
    {
        if (array_key_exists('per_page', $query) && $query['per_page'] !== '' && $query['per_page'] !== null) {
            return $query;
        }

        $query['per_page'] = self::defaultForRequest($request);
        $request->withGet($query);

        return $query;
    }
}
