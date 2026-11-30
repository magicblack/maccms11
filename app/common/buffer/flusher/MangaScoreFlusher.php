<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 漫画评分聚合刷写（阶段 6C「顶踩与评分」计划），同 `VodScoreFlusher`。
 */
final class MangaScoreFlusher extends ContentScoreFlusher
{
    public function __construct()
    {
        parent::__construct('manga_score', 'manga');
    }
}
