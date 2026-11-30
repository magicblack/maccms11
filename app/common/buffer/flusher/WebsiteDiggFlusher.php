<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 网址导航顶踩计数刷写（阶段 19 任务包 P1-12「跨模块搜索与顶踩评分
 * 扩展」）。SQL 构造已抽到通用基类 `ContentDiggFlusher`，本类只声明缓冲
 * name 与表名。
 */
final class WebsiteDiggFlusher extends ContentDiggFlusher
{
    public function __construct()
    {
        parent::__construct('website_digg', 'website');
    }
}
