<?php

declare(strict_types=1);

namespace app\common\service\seo;

/**
 * 模块首页的 SEO 文案：把 `seo` scope 的 `<模块>_name/_key/_des` 还原成 v10 `$maccms.seo` 的形状
 * （`application/common/controller/All.php:193`：`['vod' => ['name' => …, 'key' => …, 'des' => …], …]`），
 * 供主题全局变量 `maccms.seo`（`ThemeExtension::getGlobals()`）与 v10 兼容模板共用同一份换算。
 */
final class SeoModuleIndex
{
    public const MODULES = ['vod', 'art', 'actor', 'role', 'plot', 'website'];

    private const FIELDS = ['name', 'key', 'des'];

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $seoConfig `ConfigService::get('seo')`
     *
     * @return array<string, array{name: string, key: string, des: string}>
     */
    public static function v10Group(array $seoConfig): array
    {
        $out = [];
        foreach (self::MODULES as $module) {
            $row = [];
            foreach (self::FIELDS as $field) {
                $value       = $seoConfig[$module . '_' . $field] ?? '';
                $row[$field] = is_scalar($value) ? (string) $value : '';
            }
            /** @var array{name: string, key: string, des: string} $row */
            $out[$module] = $row;
        }

        return $out;
    }
}
