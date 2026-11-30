<?php

declare(strict_types=1);

namespace app\common\service\mail;

/**
 * 邮件发送驱动显式注册表（阶段 10「通知体系」计划任务包 10B「邮件通道」，
 * v11 取舍 1：「驱动定位不用动态类名……用显式注册表，未注册的 code 返回
 * 422」，同 `app\common\service\notify\NotifyTypeRegistry` 的同一思路）。
 *
 * `config.mail.driver` 只能是本表登记过的代码，`ConfigService::update()`
 * 保存前校验（`assertMailDriverRegistered()`），未登记一律
 * `mail_driver_invalid`，不写库、不会拼出 `'app\\common\\service\\mail\\' .
 * ucfirst($driver)` 这类由配置值决定的类名（v10 `mac_send_mail()` 的旧
 * 做法，配置库被写坏就等于任意类实例化）。
 *
 * 首批只有 `smtp` 一个驱动（对齐 10-plan v11 取舍 6「邮件默认驱动
 * SMTP」）；未来新增驱动（如第三方 HTTP 邮件 API）只需要在这张表里加一行，
 * 不改调用方。
 */
final class MailDriverRegistry
{
    public const DRIVER_SMTP = 'smtp';

    /** @var array<int, string> */
    public const DRIVERS = [
        self::DRIVER_SMTP,
    ];

    private function __construct()
    {
    }

    public static function isRegistered(string $driver): bool
    {
        return in_array($driver, self::DRIVERS, true);
    }
}
