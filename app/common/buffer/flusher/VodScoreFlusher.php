<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 影片评分聚合刷写（阶段 6C「顶踩与评分」计划）。SQL 构造已抽到通用基类
 * `ContentScoreFlusher`（`art`/`manga` 复用同一份 SQL 文本），本类只声明
 * 缓冲 name 与表名。
 */
final class VodScoreFlusher extends ContentScoreFlusher
{
    public function __construct()
    {
        parent::__construct('vod_score', 'vod');
    }
}
