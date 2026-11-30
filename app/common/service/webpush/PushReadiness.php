<?php

declare(strict_types=1);

namespace app\common\service\webpush;

/**
 * 推送是否就绪，照 v10 `PushDispatcher::isReady()`：总开关 `webpush.enabled` 打开且公钥非空。
 * 订阅入口、`push:dispatch-due`、后台广播「同时推送」、`push_vapid` 的 `enabled` 共用这一处判断。
 */
final class PushReadiness
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $webpush `ConfigService::get('webpush')`
     */
    public static function isReady(array $webpush): bool
    {
        return (bool) ($webpush['enabled'] ?? false) && trim((string) ($webpush['vapid_public_key'] ?? '')) !== '';
    }
}
