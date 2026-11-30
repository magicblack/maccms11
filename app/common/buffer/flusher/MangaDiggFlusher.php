<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 漫画顶踩计数刷写（阶段 6C「顶踩与评分」计划），同 `VodDiggFlusher`。
 */
final class MangaDiggFlusher extends ContentDiggFlusher
{
    public function __construct()
    {
        parent::__construct('manga_digg', 'manga');
    }
}
