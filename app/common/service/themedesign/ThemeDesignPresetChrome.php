<?php

declare(strict_types=1);

namespace app\common\service\themedesign;

use app\common\service\pagebuilder\PageBuilderAuthModalConfig;

/**
 * 「以版式重置」时的站点资料保留层。
 *
 * 重置的语义是**换排版**：页面树（`pages`、`homepage.page`）按新版式种子重建、包内 kit 与壳 CSS 换成最新版本。
 * 但站点资料是站长手工填的，和版式无关，重建会把 Logo、页脚版权、默认头像、配色、字体字号、导航分类、
 * 页脚链接、登录弹窗文案一起抹掉——这些不属于「版式」，重置时原样带过来，由前端 `keep_chrome=false` 显式放弃。
 *
 * 刻意不保留的键：`attributes.preset_id` / `attributes.pb_shell`（由所选版式决定）、`pages` / `homepage.page`
 * （要拿新排版）、`homepage.sections`（首页区块开关属于页面结构）。`meta`（另存为新主题时写的名称/简介）与版式无关，保留。
 */
final class ThemeDesignPresetChrome
{
    /** 重置时原样带过来的 `attributes` 键；`preset_id`/`pb_shell` 由版式决定，不在此列。 */
    public const KEPT_ATTRIBUTE_KEYS = [
        'color_scheme',
        'colors',
        'font_family',
        'font_size',
        'logo',
        'footer_copyright',
        'default_avatar',
    ];

    /**
     * 把 `$previous` 草稿里的站点资料叠到 `$fresh`（本次按版式重建出来的草稿）上，返回新草稿。
     *
     * 只在旧值确实存在时才覆盖，所以「重建后新增的默认键」（例如新版式带来的默认配色）不会被凭空抹掉。
     * `auth_modal` 走 {@see PageBuilderAuthModalConfig::merge()}：旧文案覆盖 kit 默认，旧草稿缺的键由 kit 默认补齐
     * （新版式可能新增文案键）。
     *
     * @param array<string, mixed> $fresh    本次重建的草稿
     * @param array<string, mixed> $previous 重置前的草稿
     *
     * @return array<string, mixed>
     */
    public static function carryOver(array $fresh, array $previous): array
    {
        $prevAttributes = isset($previous['attributes']) && is_array($previous['attributes']) ? $previous['attributes'] : [];
        $attributes     = isset($fresh['attributes'])    && is_array($fresh['attributes']) ? $fresh['attributes'] : [];

        foreach (self::KEPT_ATTRIBUTE_KEYS as $key) {
            if (array_key_exists($key, $prevAttributes)) {
                $attributes[$key] = $prevAttributes[$key];
            }
        }
        if ($attributes !== []) {
            $fresh['attributes'] = $attributes;
        }

        foreach (['navbar', 'footer', 'meta'] as $key) {
            if (isset($previous[$key]) && is_array($previous[$key]) && $previous[$key] !== []) {
                $fresh[$key] = $previous[$key];
            }
        }

        $storedAuthModal     = isset($previous['auth_modal']) && is_array($previous['auth_modal']) ? $previous['auth_modal'] : null;
        $fresh['auth_modal'] = PageBuilderAuthModalConfig::merge($storedAuthModal);

        return $fresh;
    }
}
