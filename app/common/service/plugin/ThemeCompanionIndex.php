<?php

declare(strict_types=1);

namespace app\common\service\plugin;

/**
 * 从已启用插件里选出服务于正在使用的主题的配套，不访问数据库。
 */
final class ThemeCompanionIndex
{
    /**
     * 全局默认模板、手机模板，以及启用中站点单独指定的模板。空的站点目录表示跟随全局，不单独计入。
     *
     * @param list<string> $siteTemplateDirs
     *
     * @return list<string>
     */
    public static function themesInUse(string $active, string $mobileActive, array $siteTemplateDirs): array
    {
        $themes = [];
        foreach ([$active !== '' ? $active : 'default', $mobileActive, ...$siteTemplateDirs] as $dir) {
            $dir = trim($dir);
            if ($dir === '' || isset($themes[$dir])) {
                continue;
            }
            $themes[$dir] = true;
        }

        return array_keys($themes);
    }

    /**
     * @param list<string> $themes
     * @param list<array{slug: string, name: string, theme: string, enabled: bool}> $plugins
     *
     * @return list<array{slug: string, name: string}>
     */
    public static function select(array $themes, array $plugins): array
    {
        $wanted = array_fill_keys($themes, true);
        $out    = [];
        foreach ($plugins as $plugin) {
            if ($plugin['enabled'] !== true || !isset($wanted[$plugin['theme']])) {
                continue;
            }
            $out[] = ['slug' => $plugin['slug'], 'name' => $plugin['name']];
        }

        return $out;
    }
}
