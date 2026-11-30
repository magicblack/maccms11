<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 直播频道点击计数刷写（阶段 4D「前台与计数」计划）。**日/周/月计数照 v10 不归零**
 * （任务包 PS D28，作者 2026-09-30 裁定：v10 `api\Live::hit`（:145-149）对
 * `live_hits`/`live_hits_day`/`live_hits_week`/`live_hits_month` 无条件 `setInc`，
 * 从不滚动；此前 v11 与 `art`/`manga`/`vod` 一样按日/周/月归零）。本类只声明缓冲 name、
 * 表名与「不滚动」，SQL 在通用基类 `ContentHitsFlusher`。
 */
final class LiveHitsFlusher extends ContentHitsFlusher
{
    public function __construct()
    {
        parent::__construct('live_hits', 'live', false);
    }
}
