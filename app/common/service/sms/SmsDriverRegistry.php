<?php

declare(strict_types=1);

namespace app\common\service\sms;

/**
 * 短信发送驱动显式注册表（阶段 10「通知体系」计划任务包 10C「短信通道」，
 * 照抄 `app\common\service\mail\MailDriverRegistry` 的同一思路，v11 取舍 1：
 * 「驱动定位不用动态类名……用显式注册表，未注册的 code 返回 422」）。
 *
 * `config.sms.driver` 只能是本表登记过的代码，`ConfigService::update()`
 * 保存前校验（`assertSmsDriverRegistered()`），未登记一律
 * `sms_driver_invalid`，不写库、不会拼出 `'app\\common\\service\\sms\\' .
 * ucfirst($driver)` 这类由配置值决定的类名（v10 `mac_send_sms()` 的旧
 * 做法，配置库被写坏就等于任意类实例化）。
 *
 * 首批两个驱动（对齐 v10 `Aliyun.php`/`Qcloud.php` 两个驱动、v11 取舍 7
 * 「短信首批只做阿里云与腾讯云」）；未来新增驱动只需要在这张表里加一行，
 * 不改调用方。 补腾讯云旧版接口 `tencent_v5`（v10 `Qcloud.php` 实际用的协议）。
 */
final class SmsDriverRegistry
{
    public const DRIVER_ALIYUN  = 'aliyun';
    public const DRIVER_TENCENT = 'tencent';
    /** 腾讯云旧版接口（v10 `Qcloud.php`，appid+appkey），。 */
    public const DRIVER_TENCENT_V5 = 'tencent_v5';

    /** @var array<int, string> */
    public const DRIVERS = [
        self::DRIVER_ALIYUN,
        self::DRIVER_TENCENT,
        self::DRIVER_TENCENT_V5,
    ];

    private function __construct()
    {
    }

    public static function isRegistered(string $driver): bool
    {
        return in_array($driver, self::DRIVERS, true);
    }
}
