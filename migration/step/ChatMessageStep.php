<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_chatroom` → `chat_message`。保留 `chat_id`；状态与举报数原样。
 *
 * 正文解转义：v10 入库前过 `mac_filter_xss()`（`common/model/Chatroom.php:141`，普通文本是 `htmlspecialchars(strip_tags(x), ENT_QUOTES)`），
 * v11 存原文、输出时转义（`ChatroomService.php:177`），理由同 {@see DanmakuStep}。
 *
 * 超过 v11 保留期（`chatroom` 配置，默认 30 天）的消息照样迁入，由 v11 的 `ChatroomClean` 按配置清理，与站长在 v11 上运行一致。
 */
final class ChatMessageStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'chat_message';
    }

    protected function sourceTable(): string
    {
        return 'chatroom';
    }

    protected function sourceIdColumn(): string
    {
        return 'chat_id';
    }

    protected function targetTable(): string
    {
        return 'chat_message';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'         => (int) $row['chat_id'],
            'vod_id'     => (int) $row['vod_id'],
            'user_id'    => (int) $row['user_id'],
            'user_name'  => (string) $row['user_name'],
            'content'    => mb_substr(htmlspecialchars_decode((string) $row['chat_content'], ENT_QUOTES), 0, 500),
            'ip'         => Convert::ipToString((int) $row['chat_ip']),
            'status'     => (int) $row['chat_status'],
            'report'     => (int) $row['chat_report'],
            'created_at' => Convert::unixToDatetime((int) $row['chat_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'vod_id'     => (int) $row['vod_id'],
            'user_id'    => (int) $row['user_id'],
            'user_name'  => (string) $row['user_name'],
            'content'    => (string) $row['content'],
            'ip'         => (string) $row['ip'],
            'status'     => (int) $row['status'],
            'report'     => (int) $row['report'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
