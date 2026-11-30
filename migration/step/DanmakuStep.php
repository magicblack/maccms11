<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_danmaku` → `danmaku`。保留 `danmaku_id`；`vod_sid`/`vod_nid` 两边都从 1 起（`20260911000002`），
 * `type`、`color`、`status`、`report` 照搬。
 *
 * 正文解转义：v10 存 `mac_filter_xss()` 的结果（普通文本是 `htmlspecialchars(strip_tags(x), ENT_QUOTES)`，`common/model/Danmaku.php:128`），
 * v11 存过滤后的原文（`DanmakuService.php:209`）、播放器接口原样输出，不解码会让用户看到 `&amp;` 字面量。标签在 v10 入库时已被
 * `strip_tags()` 剥掉，解码不会产生标签；形如 URL 的弹幕 v10 只剥标签不转义，其中用户本来就输入的实体字面量会被多解一次（已知副作用）。
 */
final class DanmakuStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'danmaku';
    }

    protected function sourceTable(): string
    {
        return 'danmaku';
    }

    protected function sourceIdColumn(): string
    {
        return 'danmaku_id';
    }

    protected function targetTable(): string
    {
        return 'danmaku';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'         => (int) $row['danmaku_id'],
            'vod_id'     => (int) $row['vod_id'],
            'sid'        => (int) $row['vod_sid'],
            'nid'        => (int) $row['vod_nid'],
            'user_id'    => (int) $row['user_id'],
            'user_name'  => mb_substr((string) $row['user_name'], 0, 30),
            'play_time'  => (string) round((float) $row['danmaku_time'], 3),
            'type'       => (int) $row['danmaku_type'],
            'color'      => mb_substr((string) $row['danmaku_color'], 0, 10),
            'text'       => mb_substr(htmlspecialchars_decode((string) $row['danmaku_text'], ENT_QUOTES), 0, 200),
            'ip'         => Convert::ipToString((int) $row['danmaku_ip']),
            'status'     => (int) $row['danmaku_status'],
            'report'     => (int) $row['danmaku_report'],
            'created_at' => Convert::unixToDatetime((int) $row['danmaku_send_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'        => (int) $row['id'],
            'vod_id'    => (int) $row['vod_id'],
            'sid'       => (int) $row['sid'],
            'nid'       => (int) $row['nid'],
            'user_id'   => (int) $row['user_id'],
            'user_name' => (string) $row['user_name'],
            // FLOAT 列读回有单精度误差，按 3 位小数归一
            'play_time'  => (string) round((float) $row['play_time'], 3),
            'type'       => (int) $row['type'],
            'color'      => (string) $row['color'],
            'text'       => (string) $row['text'],
            'ip'         => (string) $row['ip'],
            'status'     => (int) $row['status'],
            'report'     => (int) $row['report'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
