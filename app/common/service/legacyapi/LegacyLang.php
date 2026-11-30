<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\service\ConfigService;

/**
 * v10 `lang($key)` 的旧入口版：按站点默认语言 `lang.default` 取 {@see LegacyLangPack} 的文案。
 *
 * v10 的 `app.lang` 固定为后台设置的默认语言（`Init.php:118-119`），旧接口不随请求切换语言，这里同样只读默认语言。
 * 每次调用现读配置、不做静态缓存（后台改默认语言后立即生效，也不把状态留在进程里）。
 */
final class LegacyLang
{
    private function __construct()
    {
    }

    public static function t(string $key, string|int|float ...$args): string
    {
        $text = LegacyLangPack::get($key, self::lang());

        return $args === [] ? $text : sprintf($text, ...$args);
    }

    /**
     * 配置读不到（Valkey/MySQL 故障）时退回中文，不让一条报错文案把本来能应答的请求变成 500。
     */
    public static function lang(): string
    {
        try {
            $default = app(ConfigService::class)->get('lang')['default'] ?? '';
        } catch (\Throwable) {
            return 'zh-Hans';
        }

        return is_string($default) && $default !== '' ? $default : 'zh-Hans';
    }
}
