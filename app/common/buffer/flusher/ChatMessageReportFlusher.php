<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 聊天室消息举报计数刷写（阶段 9 任务包 9D「弹幕 + 聊天室」计划，同
 * `CommentReportFlusher` 口径：举报只累加计数，走异步缓冲，不进入人工
 * 审核队列）。
 */
final class ChatMessageReportFlusher extends AdditiveCounterFlusher
{
    public function __construct()
    {
        parent::__construct('chat_message_report', 'chat_message', 'report');
    }
}
