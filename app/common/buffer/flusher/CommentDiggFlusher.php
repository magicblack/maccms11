<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 评论顶踩计数刷写（阶段 9 任务包 9B「评论」计划）。SQL 构造复用通用基类
 * `ContentDiggFlusher`（与 `vod`/`art`/`manga` 三张表逐字相同的归档 SQL），
 * 本类只声明缓冲 name 与表名。
 */
final class CommentDiggFlusher extends ContentDiggFlusher
{
    public function __construct()
    {
        parent::__construct('comment_digg', 'comment');
    }
}
