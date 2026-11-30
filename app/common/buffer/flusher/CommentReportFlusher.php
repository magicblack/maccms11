<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 评论举报计数刷写（阶段 9 任务包 9B「评论」计划，v11 取舍第 9 条：举报
 * 只累加计数，走异步缓冲，不进入人工审核队列）。
 */
final class CommentReportFlusher extends AdditiveCounterFlusher
{
    public function __construct()
    {
        parent::__construct('comment_report', 'comment', 'report');
    }
}
