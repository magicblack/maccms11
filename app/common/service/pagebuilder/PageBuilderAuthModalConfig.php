<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\util\GbookText;

/**
 * v10 `PageBuilderKit::defaultAuthModalConfig` / `mergeAuthModalConfig` 子集。
 */
final class PageBuilderAuthModalConfig
{
    /**
     * @return array<string, array<string, string>>
     */
    public static function defaults(): array
    {
        return [
            'login' => [
                'welcome'           => '欢迎回来',
                'hint'              => '登录即可收藏、评论与同步观看记录',
                'title_text'        => '登录 / 注册',
                'subtitle'          => '新用户将自动创建账号',
                'hero_image'        => '',
                'hero_image_mobile' => '',
            ],
            'findpass' => [
                'welcome'           => '找回密码',
                'hint'              => '选择方式验证身份后重置',
                'title_text'        => '找回密码',
                'subtitle'          => '',
                'hero_image'        => '',
                'hero_image_mobile' => '',
            ],
        ];
    }

    /**
     * @param array<string, mixed>|null $stored
     *
     * @return array<string, array<string, string>>
     */
    public static function merge(?array $stored): array
    {
        $defaults = self::defaults();
        if ($stored === null || $stored === []) {
            return $defaults;
        }

        $out = $defaults;
        foreach (['login', 'findpass'] as $key) {
            if (!isset($stored[$key]) || !is_array($stored[$key])) {
                continue;
            }
            foreach ($stored[$key] as $fk => $fv) {
                if (!is_string($fk)) {
                    continue;
                }
                if (in_array($fk, ['welcome', 'hint', 'title_text', 'subtitle'], true)) {
                    // v10 `mergeAuthModalConfig:1088` 用 `mac_filter_xss`（先 strip_tags 再转义），v11 同一实现是 GbookText::filterXss()。
                    $out[$key][$fk] = mb_substr(GbookText::filterXss(is_scalar($fv) ? (string) $fv : ''), 0, 200, 'UTF-8');
                } elseif (in_array($fk, ['hero_image', 'hero_image_mobile'], true)) {
                    $out[$key][$fk] = preg_replace('/[^a-zA-Z0-9_\\/.\\-~%]/', '', (string) $fv) ?? '';
                }
            }
        }

        return $out;
    }
}
