<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\Convert;

/**
 * `mac_push_subscription` → `push_subscription`。保留 `subscription_id`；端点与两把客户端密钥原样（两边都是 base64url）。
 *
 * 订阅绑定在 v10 的 VAPID 公钥上（`common/util/PushDispatcher.php:15-20`）。同一对密钥由 `integration_config` 步骤
 * 迁成 v11 存法；本步骤只迁订阅。两步都迁过之后，v11 用同一对密钥签名，老订阅继续收推送。
 */
final class PushSubscriptionStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'push_subscription';
    }

    protected function sourceTable(): string
    {
        return 'push_subscription';
    }

    protected function sourceIdColumn(): string
    {
        return 'subscription_id';
    }

    protected function targetTable(): string
    {
        return 'push_subscription';
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'id'         => (int) $row['subscription_id'],
            'user_id'    => (int) $row['user_id'],
            'endpoint'   => (string) $row['endpoint'],
            'p256dh'     => (string) $row['p256dh'],
            'auth'       => (string) $row['auth'],
            'user_agent' => (string) $row['user_agent'],
            'created_at' => Convert::unixToDatetime((int) $row['create_time']),
            'updated_at' => Convert::unixToDatetime((int) $row['update_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'endpoint'   => (string) $row['endpoint'],
            'p256dh'     => (string) $row['p256dh'],
            'auth'       => (string) $row['auth'],
            'user_agent' => (string) $row['user_agent'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
            'updated_at' => $row['updated_at'] === null ? null : (string) $row['updated_at'],
        ];
    }
}
