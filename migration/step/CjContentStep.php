<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;

/**
 * `mac_cj_content` → `cj_content`。保留 `id`；`nodeid` → `node_id`；status 1=待抓内容 2=待入库 3=已入库，v10 与 v11
 * （`CjContentService::STATUS_*`）同值。
 *
 * `data`：v10 是 `Collection::get_content()` 结果的平铺 JSON `{title, type, content, <自定义 en_name>...}`（`admin/controller/Cj.php:249`），
 * v11 是 `{title, type, content, custom: {...}}`（`ContentJob`，`CjPublishMapper::flattenSources()` 从 `custom` 取自定义字段），自定义键归入 `custom`。
 * 空串（只抓了网址、还没抓内容）→ NULL。
 */
final class CjContentStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'cj_content';
    }

    protected function sourceTable(): string
    {
        return 'cj_content';
    }

    protected function sourceIdColumn(): string
    {
        return 'id';
    }

    protected function targetTable(): string
    {
        return 'cj_content';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'      => (int) $row['id'],
            'node_id' => (int) $row['nodeid'],
            'status'  => (int) $row['status'],
            'url'     => (string) $row['url'],
            'title'   => (string) $row['title'],
            'data'    => self::data((string) $row['data']),
        ];
    }

    private static function data(string $raw): ?string
    {
        if (trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $data = ['title' => (string) ($decoded['title'] ?? ''), 'type' => (string) ($decoded['type'] ?? ''), 'content' => (string) ($decoded['content'] ?? ''), 'custom' => []];
        foreach ($decoded as $key => $value) {
            if (!in_array($key, ['title', 'type', 'content'], true)) {
                $data['custom'][(string) $key] = is_scalar($value) ? (string) $value : '';
            }
        }
        $data['custom'] = (object) $data['custom'];

        return (string) json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    protected function normalize(array $row): array
    {
        return [
            'id'      => (int) $row['id'],
            'node_id' => (int) $row['node_id'],
            'status'  => (int) $row['status'],
            'url'     => (string) $row['url'],
            'title'   => (string) $row['title'],
            'data'    => self::normalizeJson($row['data']),
        ];
    }
}
