<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 演员顶踩计数刷写（阶段 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」）。
 * SQL 构造已抽到通用基类 `ContentDiggFlusher`（`vod`/`art`/`manga`/
 * `comment`/`role`/`topic`/`website` 复用同一份 SQL 文本），本类只声明
 * 缓冲 name 与表名。
 */
final class ActorDiggFlusher extends ContentDiggFlusher
{
    public function __construct()
    {
        parent::__construct('actor_digg', 'actor');
    }
}
