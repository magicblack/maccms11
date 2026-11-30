<?php

declare(strict_types=1);

namespace app\common\service\sse;

/**
 * `SubscriptionSourceFactory` 的生产实现，连接参数与 `config/cache.php`
 * 的 `redis` store 一致（同一个 Valkey 实例，Pub/Sub 只是另一种用法，见
 * `ValkeySubscriptionSource` 类文档「必须是独立连接」）。
 */
final class ValkeySubscriptionSourceFactory implements SubscriptionSourceFactory
{
    public function open(array $channels): SubscriptionSource
    {
        return new ValkeySubscriptionSource(
            $channels,
            (string) env('cache.host', '127.0.0.1'),
            (int) env('cache.port', '6379'),
            (string) env('cache.password', ''),
        );
    }
}
