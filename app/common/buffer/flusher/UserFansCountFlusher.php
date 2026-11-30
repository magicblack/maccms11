<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 粉丝数刷写（阶段 9 任务包 9E「关注 + 私信 + 动态流」）：`FollowService`
 * 建立/解除关注时，被关注方 `user.fans_count` 的 +1/-1 走本缓冲，不在请求内
 * 直接 `UPDATE`（同 `CommentReplyCountFlusher` 口径）。
 */
final class UserFansCountFlusher extends AdditiveCounterFlusher
{
    public function __construct()
    {
        parent::__construct('user_fans_count', 'user', 'fans_count');
    }
}
