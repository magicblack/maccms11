<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 影片顶踩计数刷写（阶段 6C「顶踩与评分」计划）。SQL 构造已抽到通用基类
 * `ContentDiggFlusher`（`art`/`manga` 复用同一份 SQL 文本），本类只声明
 * 缓冲 name 与表名。
 */
final class VodDiggFlusher extends ContentDiggFlusher
{
    public function __construct()
    {
        parent::__construct('vod_digg', 'vod');
    }
}
