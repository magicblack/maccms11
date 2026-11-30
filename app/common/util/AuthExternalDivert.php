<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\ConfigService;
use think\Response;

/**
 * 外站登录/注册/会员导流：`config.user.auth_external_url` 非空时入口跳外站。
 */
final class AuthExternalDivert
{
    public static function url(ConfigService $configService): string
    {
        $raw = $configService->get('user')['auth_external_url'] ?? '';
        $url = trim(is_scalar($raw) ? (string) $raw : '');
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return '';
        }

        return $url;
    }

    public static function redirectOrNull(ConfigService $configService): ?Response
    {
        $url = self::url($configService);
        if ($url === '') {
            return null;
        }

        return redirect($url);
    }
}
