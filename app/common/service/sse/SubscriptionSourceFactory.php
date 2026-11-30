<?php

declare(strict_types=1);

namespace app\common\service\sse;

/**
 * 按一次连接订阅的频道集合开一个 `SubscriptionSource`（阶段 9 任务包 9A）。
 * 生产绑定 `ValkeySubscriptionSourceFactory`（见 `app\AppService::register()`），
 * 测试绑定注入固定脚本的假工厂。
 */
interface SubscriptionSourceFactory
{
    /**
     * @param array<int, string> $channels
     */
    public function open(array $channels): SubscriptionSource;
}
