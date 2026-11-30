<?php

declare(strict_types=1);

namespace app\common\service;

/**
 * 原生内容列表端点的防采集钳制：`content_list.api_page_guard` 开启后，`GET /api/{vods,arts,mangas,actors,roles,
 * topics,websites}` 的页码与每页条数按 v10 `index.php/ajax/data`（`Ajax.php:36-42`，v10 唯一对主题开放的通用 JSON 列表）钳制——
 * 页码超出 1..20 回 1、每页不是 10/20/30 回 10。出厂关闭：v10 没有原生列表端点，这是 v11 额外的收紧。
 * 在入参校验之后、Service 之前套用，所以越界值照样先过校验（不 422）。
 */
final class ContentListApiGuard
{
    public const MAX_PAGE = 20;

    /** @var array<int, int> */
    public const PER_PAGE_VALUES = [10, 20, 30];

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    public function apply(array $query): array
    {
        if (($this->configService->get('content_list')['api_page_guard'] ?? false) !== true) {
            return $query;
        }
        $page = is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1;
        if ($page < 1 || $page > self::MAX_PAGE) {
            $query['page'] = '1';
        }
        $perPage = is_numeric($query['per_page'] ?? null) ? (int) $query['per_page'] : 0;
        if (!in_array($perPage, self::PER_PAGE_VALUES, true)) {
            $query['per_page'] = '10';
        }

        return $query;
    }
}
