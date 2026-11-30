<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_search_query_log` → `search_query_log`。保留 `log_id`；前台热门搜索词与会员搜索历史都由本表聚合。
 *
 * `keyword` 解转义：v10 写入前 `mac_filter_xss()`（`common/util/SearchService.php:25`，普通文本即 `htmlspecialchars(..., ENT_QUOTES)`），
 * v11 存原文（`SearchService::logFromParam()`）；不解码的话同一个词在热词聚合里会和迁移后新写入的分成两条（同 `DanmakuStep` 口径）。
 * `lang` 写列默认 `''`：v10 不分语言，`hotWords()` 也不按 lang 过滤。
 */
final class SearchQueryLogStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'search_query_log';
    }

    protected function sourceTable(): string
    {
        return 'search_query_log';
    }

    protected function sourceIdColumn(): string
    {
        return 'log_id';
    }

    protected function targetTable(): string
    {
        return 'search_query_log';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'         => (int) $row['log_id'],
            'user_id'    => (int) $row['user_id'],
            'mid'        => (int) $row['mid'],
            'keyword'    => mb_substr(htmlspecialchars_decode((string) $row['keyword'], ENT_QUOTES), 0, 128),
            'lang'       => '',
            'created_at' => Convert::unixToDatetime((int) $row['log_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'mid'        => (int) $row['mid'],
            'keyword'    => (string) $row['keyword'],
            'lang'       => (string) $row['lang'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
