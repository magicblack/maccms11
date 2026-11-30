<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 漫画点击计数刷写（阶段 3C「文章漫画前台」计划 0 节「计数 flusher 抽取」，
 * 与 `art`/`vod` 一致：日/周/月归零口径、「已删除内容遗留计数丢弃」均由
 * 通用基类 `ContentHitsFlusher` 提供，本类只声明缓冲 name 与表名。
 */
final class MangaHitsFlusher extends ContentHitsFlusher
{
    public function __construct()
    {
        parent::__construct('manga_hits', 'manga');
    }
}
