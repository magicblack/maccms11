<?php

declare(strict_types=1);

namespace plugin\lulutheme;

use app\common\plugin\PluginInterface;
use app\common\plugin\PluginRoutesInterface;
use app\common\plugin\PluginThemeBinding;
use app\common\service\plugin\lulutheme\LuluThemeText;

/**
 * Lulu / 噜噜视频 复刻主题配套插件（配置、扩展路由）。
 * 专页路由按需追加；UI 以 k5u-mirror 为准。
 * 首页分区 type_id / 标题走 configFields（sec_* → 后台「首页分区」fieldset，同 kanju）。
 */
final class LuluThemePlugin implements PluginInterface, PluginRoutesInterface, PluginThemeBinding
{
    public function slug(): string
    {
        return 'lulutheme';
    }

    public function name(): string
    {
        return 'Lulu 主题配套';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function author(): string
    {
        return 'maccmsAI';
    }

    public function themeDir(): string
    {
        return 'lulu';
    }

    public function hooks(): array
    {
        return [];
    }

    public function configFields(): array
    {
        $t = static fn (string $k): array => [
            'label' => LuluThemeText::all($k),
            'help'  => LuluThemeText::all($k . '_tip'),
        ];

        return [
            // /series 专页过滤（other fieldset）；与首页剧集分区可分开
            'series_type_id' => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1] + $t('cfg_series_type_id'),
            // 短剧 fieldset（companionTabs：short_drama_type_id → shortDrama）；首页短视频精选同源
            'short_drama_type_id' => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1] + $t('cfg_short_drama_type_id'),
            // 首页分区（sec_* → home fieldset）
            'sec_series_type_id'  => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1] + $t('cfg_sec_series_type_id'),
            'sec_series_title'    => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 40]            + $t('cfg_sec_series_title'),
            'sec_playing_type_id' => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1] + $t('cfg_sec_playing_type_id'),
            'sec_playing_title'   => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 40]            + $t('cfg_sec_playing_title'),
            'sec_today_type_id'   => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1] + $t('cfg_sec_today_type_id'),
            'sec_today_title'     => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 40]            + $t('cfg_sec_today_title'),
            'sec_movie_type_id'   => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1] + $t('cfg_sec_movie_type_id'),
            'sec_movie_title'     => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 40]            + $t('cfg_sec_movie_title'),
            'sec_short_title'     => ['type' => 'string', 'default' => '', 'public' => true, 'max' => 40]            + $t('cfg_sec_short_title'),
            // 首页下方分类轨（feed_type_ids → home fieldset）；多选 type_id，默认为空串，留空整块不渲染
            'feed_type_ids' => ['type' => 'type_id', 'default' => '', 'public' => true, 'min' => 0, 'mid' => 1, 'multiple' => true, 'max_items' => 30] + $t('cfg_feed_type_ids'),
            // 首页轮播下 catalog 三行（catalog_* → home fieldset）；多选 type_id，默认空，留空该行不显示
            'catalog_type_ids'          => ['type' => 'type_id', 'default' => '', 'public' => true, 'min' => 0, 'mid' => 1, 'multiple' => true, 'max_items' => 20] + $t('cfg_catalog_type_ids'),
            'catalog_hot_type_ids'      => ['type' => 'type_id', 'default' => '', 'public' => true, 'min' => 0, 'mid' => 1, 'multiple' => true, 'max_items' => 20] + $t('cfg_catalog_hot_type_ids'),
            'catalog_featured_type_ids' => ['type' => 'type_id', 'default' => '', 'public' => true, 'min' => 0, 'mid' => 1, 'multiple' => true, 'max_items' => 20] + $t('cfg_catalog_featured_type_ids'),
            // 首页广告槽（ad_* → ads fieldset，与「首页分区」同属配套配置页）
            'ad_home_grid_h'     => ['type' => 'media_rows', 'default' => [], 'public' => true, 'max_items' => 18] + $t('cfg_ad_home_grid_h'),
            'ad_home_carousel'   => ['type' => 'media_rows', 'default' => [], 'public' => true, 'max_items' => 12] + $t('cfg_ad_home_carousel'),
            'ad_home_vip_grid'   => ['type' => 'media_rows', 'default' => [], 'public' => true, 'max_items' => 18] + $t('cfg_ad_home_vip_grid'),
            'ad_home_cat_banner' => ['type' => 'media_rows', 'default' => [], 'public' => true, 'max_items' => 31] + $t('cfg_ad_home_cat_banner'),
            'ad_home_floating'   => ['type' => 'media_rows', 'default' => [], 'public' => true, 'max_items' => 2]  + $t('cfg_ad_home_floating'),
            // 分类页广告槽（ad_type_* → ads fieldset）；默认空，留空不显示、不回落全站广告位、不演示
            'ad_type_carousel' => ['type' => 'media_rows', 'default' => [], 'public' => true, 'max_items' => 12] + $t('cfg_ad_type_carousel'),
            'ad_type_insert'   => ['type' => 'media_rows', 'default' => [], 'public' => true, 'max_items' => 18] + $t('cfg_ad_type_insert'),
            // 剧集专页广告槽（ad_series_* → ads fieldset）；默认空，留空不显示、不回落全站广告位、不演示
            'ad_series_icons' => ['type' => 'media_rows', 'default' => [], 'public' => true, 'max_items' => 30] + $t('cfg_ad_series_icons'),
            'ad_series_list'  => ['type' => 'media_rows', 'default' => [], 'public' => true, 'max_items' => 12] + $t('cfg_ad_series_list'),
            // AI 案例（ai_cases → ai fieldset）；image=图、text=标题、note=提示词；默认空不演示
            'ai_cases' => ['type' => 'media_rows', 'default' => [], 'public' => true, 'max_items' => 24, 'item_max_len' => 2000] + $t('cfg_ai_cases'),
        ];
    }

    public function migrationsPath(): string
    {
        return __DIR__ . '/migrations';
    }

    public function handle(string $hookPoint, array $payload): array|false|null
    {
        return null;
    }

    /**
     * @return list<array{method: string, path: string, handler: array{0: class-string, 1: string}}>
     */
    public function routes(): array
    {
        return [
            // AI 专页（对照 09-ai；字面量子路径在前）
            ['method' => 'GET', 'path' => '/ai/create/:id', 'handler' => [controller\Ai::class, 'create']],
            ['method' => 'GET', 'path' => '/ai/cases/:id', 'handler' => [controller\Ai::class, 'cases']],
            ['method' => 'GET', 'path' => '/ai', 'handler' => [controller\Ai::class, 'index']],

            // 高分推荐（对照 05-recommended，源站 /recommended）
            ['method' => 'GET', 'path' => '/recommended', 'handler' => [controller\Recommended::class, 'index']],

            // 剧集列表 + 详情（对照 06 / 30）
            ['method' => 'GET', 'path' => '/series', 'handler' => [controller\Series::class, 'index']],
            ['method' => 'GET', 'path' => '/series/:id', 'handler' => [controller\Series::class, 'show']],
        ];
    }

    public function domain(): ?string
    {
        return null;
    }
}
