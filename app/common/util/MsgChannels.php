<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\ConfigService;

/**
 * 邮箱 / 短信验证码通道是否已配置。绑定、找回密码入口据此显隐。
 * 邮件出厂 driver 是 smtp，只看 driver 会把没填主机的站点当成已开通。
 */
final class MsgChannels
{
    /**
     * @param array<string, mixed> $mail
     * @param array<string, mixed> $sms
     *
     * @return array{email: bool, phone: bool}
     */
    public static function from(array $mail, array $sms): array
    {
        $user = strtolower(trim((string) ($mail['username'] ?? '')));

        return [
            'email' => trim((string) ($mail['driver'] ?? '')) !== ''
                && trim((string) ($mail['host'] ?? ''))       !== ''
                && $user                                      !== ''
                && $user                                      !== 'test@qq.com'
                && trim((string) ($mail['password'] ?? ''))   !== '',
            'phone' => trim((string) ($sms['driver'] ?? ''))  !== '',
        ];
    }

    /**
     * @return array{email: bool, phone: bool}
     */
    public static function current(): array
    {
        $config = app(ConfigService::class);

        return self::from($config->get('mail'), $config->get('sms'));
    }
}
