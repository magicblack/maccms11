<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 留言板举报计数刷写（阶段 19L 批次六「v10 旧入口兼容 G2 互动社交」新增，
 * 同 `CommentReportFlusher`/`DanmakuReportFlusher` 口径）。
 */
final class GbookReportFlusher extends AdditiveCounterFlusher
{
    public function __construct()
    {
        parent::__construct('gbook_report', 'gbook', 'report');
    }
}
