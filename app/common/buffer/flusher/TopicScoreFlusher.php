<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 专题评分聚合刷写（阶段 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」）。
 * SQL 构造已抽到通用基类 `ContentScoreFlusher`，本类只声明缓冲 name 与
 * 表名。
 */
final class TopicScoreFlusher extends ContentScoreFlusher
{
    public function __construct()
    {
        parent::__construct('topic_score', 'topic');
    }
}
