<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 专题顶踩计数刷写（阶段 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」）。
 * SQL 构造已抽到通用基类 `ContentDiggFlusher`，本类只声明缓冲 name 与
 * 表名。
 */
final class TopicDiggFlusher extends ContentDiggFlusher
{
    public function __construct()
    {
        parent::__construct('topic_digg', 'topic');
    }
}
