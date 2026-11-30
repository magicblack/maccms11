<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 关注数刷写（阶段 9 任务包 9E「关注 + 私信 + 动态流」）：`FollowService`
 * 建立/解除关注时，本人 `user.follow_count` 的 +1/-1 走本缓冲，不在请求内
 * 直接 `UPDATE`（同 `CommentReplyCountFlusher` 口径）。
 */
final class UserFollowCountFlusher extends AdditiveCounterFlusher
{
    public function __construct()
    {
        parent::__construct('user_follow_count', 'user', 'follow_count');
    }
}
