<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 评论回复计数刷写（阶段 9 任务包 9B「评论」计划）：`pid>0` 且状态为 1 的
 * 评论提交（或待审评论被审核通过）时，父评论 `reply_count` 的累加走本缓冲，
 * 不在请求内直接 `UPDATE`（v10 事实第 3 条 + v11 取舍第 2 条）。
 */
final class CommentReplyCountFlusher extends AdditiveCounterFlusher
{
    public function __construct()
    {
        parent::__construct('comment_reply_count', 'comment', 'reply_count');
    }
}
