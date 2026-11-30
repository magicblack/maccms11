<?php

declare(strict_types=1);

namespace plugin\kanjutheme;

use app\common\plugin\PluginInterface;
use app\common\plugin\PluginRoutesInterface;
use app\common\plugin\PluginThemeBinding;
use app\common\service\plugin\kanjutheme\KanjuThemeText;

/**
 * `kanjutheme`（kanju 主题配套路由）插件。
 *
 * 为什么需要这个插件：kanju 复刻主题里有一批页面在 v11 **没有对应路由**
 * （短剧 feed、片单 4 页、追剧日历、午夜剧场）。主题只能提供模板，注册不了路由 ——
 * 没有路由就永远访问不到。v11 的唯一扩展点是「已启用插件声明前台路由」
 * ，所以这些路由放在这里声明。
 *
 * 设计口径：
 * - **路由 + 主题配套配置**。追剧日历等查库数据由 Service 承载，规则/钉日/排除走本插件 configFields（主配套 tab 内 fieldset「追剧日历」，无独立顶栏页签）。
 * - handler 直接复用 `ThemeRenderer::render()` 渲染主题模板，不复制任何渲染逻辑。
 * - 不实现 `domain()`（返回 null）→ 注册为全局路由。
 */
final class KanjuThemePlugin implements PluginInterface, PluginRoutesInterface, PluginThemeBinding
{
    public function slug(): string
    {
        return 'kanjutheme';
    }

    public function name(): string
    {
        return 'Kanju 主题配套路由';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function themeDir(): string
    {
        return 'kanju';
    }

    public function author(): string
    {
        return 'maccmsAI';
    }

    /** 不监听任何钩子点：本插件只做路由挂载。 */
    public function hooks(): array
    {
        return [];
    }

    public function configFields(): array
    {
        $t = static fn (string $k): array => [
            'label' => KanjuThemeText::all($k),
            'help'  => KanjuThemeText::all($k . '_tip'),
        ];

        return [
            // 应用下载链改走主题呈现 site_card / app_dl，不再在插件里重复一组 APK 字段
            'short_drama_type_id' => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1]                                        + $t('cfg_short_drama_type_id'),
            'midnight_type_id'    => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1, 'multiple' => true, 'max_items' => 50] + $t('cfg_midnight_type_id'),
            // 午夜剧场「伦理」tab：分类、封面适配可配；每页数量固定 24（可请求 ?per_page= 临时覆盖）
            'midnight_eth_type_ids' => [
                'type'     => 'type_id', 'default' => '', 'public' => true, 'min' => 0, 'mid' => 1,
                'multiple' => true, 'max_items' => 50,
            ] + $t('cfg_midnight_eth_type_ids'),
            'midnight_eth_cover' => [
                'type'          => 'enum',
                'default'       => 'auto',
                'public'        => true,
                'options'       => ['auto', 'poster', 'poster34', 'wide', 'full'],
                'option_labels' => [
                    'auto'     => ['zh-Hans' => '自动（横图完整显示，竖图填满）', 'en' => 'Auto (fit landscape, fill portrait)'],
                    'poster'   => ['zh-Hans' => '竖版 2:3 填满', 'en' => 'Portrait 2:3 fill'],
                    'poster34' => ['zh-Hans' => '竖版 3:4 填满', 'en' => 'Portrait 3:4 fill'],
                    'wide'     => ['zh-Hans' => '横版 16:9 填满', 'en' => 'Wide 16:9 fill'],
                    'full'     => ['zh-Hans' => '完整显示（不裁切）', 'en' => 'Show whole cover (no crop)'],
                ],
            ]                                                                                                          + $t('cfg_midnight_eth_cover'),
            'sec_movie_type_id'     => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1] + $t('cfg_sec_movie_type_id'),
            'sec_hot_movie_type_id' => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1] + $t('cfg_sec_hot_movie_type_id'),
            'sec_kr_type_id'        => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1] + $t('cfg_sec_kr_type_id'),
            'sec_us_type_id'        => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1] + $t('cfg_sec_us_type_id'),
            'sec_cn_type_id'        => ['type' => 'type_id', 'default' => 0, 'public' => true, 'min' => 0, 'mid' => 1] + $t('cfg_sec_cn_type_id'),
            // 首页 hero「推荐输入」：每项「显示文案」或「显示文案|搜索词」，点击走 /ai-chat 新建会话
            'hero_suggest_chips' => [
                'type'         => 'string_list',
                'default'      => ['AI漫剧'],
                'public'       => true,
                'max_items'    => 8,
                'item_max_len' => 40,
            ] + $t('cfg_hero_suggest_chips'),
            // 追剧日历：无 schema.group（不拆顶栏 tab）；前台 CompanionFields 用 fieldset「追剧日历」同页分区；materializeWeek 每次重建读这些键
            'cal_auto_enabled' => [
                'type' => 'bool', 'default' => true, 'public' => true,
            ] + $t('cfg_cal_auto_enabled'),
            // 多选 type_id 落盘为逗号串；空串=不限（与 ConfigService::isTypeIdList / midnight 一致）
            'cal_source_type_ids' => [
                'type'     => 'type_id', 'default' => '', 'public' => true, 'min' => 0, 'mid' => 1,
                'multiple' => true, 'max_items' => 50,
            ] + $t('cfg_cal_source_type_ids'),
            'cal_exclude_type_ids' => [
                'type'     => 'type_id', 'default' => '', 'public' => true, 'min' => 0, 'mid' => 1,
                'multiple' => true, 'max_items' => 50,
            ] + $t('cfg_cal_exclude_type_ids'),
            'cal_max_per_day' => [
                'type' => 'int', 'default' => 0, 'public' => true, 'min' => 0, 'max' => 500,
            ] + $t('cfg_cal_max_per_day'),
            'cal_pins' => [
                'type'      => 'string_list', 'default' => [], 'public' => true,
                'max_items' => 200, 'item_max_len' => 80,
            ] + $t('cfg_cal_pins'),
            'cal_exclude_vod_ids' => [
                'type'      => 'string_list', 'default' => [], 'public' => true,
                'max_items' => 200, 'item_max_len' => 20,
            ] + $t('cfg_cal_exclude_vod_ids'),
            'cal_channels' => [
                'type'         => 'string_list',
                'default'      => [],
                'public'       => true,
                'max_items'    => 4,
                'item_max_len' => 120,
            ] + $t('cfg_cal_channels'),
        ];
    }

    public function migrationsPath(): string
    {
        return __DIR__ . '/migrations';
    }

    /** 无钩子点 → 不会被调用；按契约返回 null。 */
    public function handle(string $hookPoint, array $payload): array|false|null
    {
        return null;
    }

    /**
     * 前台路由。
     * 注意顺序：字面量路径（`/playlists/explore` 等）必须排在变量段（`/playlists/:id`）之前，
     * 否则变量段会先吃掉请求。
     *
     * @return list<array{method: string, path: string, handler: array{0: class-string, 1: string}}>
     */
    public function routes(): array
    {
        return [
            // 短剧竖屏 feed
            ['method' => 'GET', 'path' => '/short-drama', 'handler' => [controller\ShortDrama::class, 'index']],
            ['method' => 'GET', 'path' => '/short-drama/:id', 'handler' => [controller\ShortDrama::class, 'show']],

            // 片单：字面量在前
            ['method' => 'GET', 'path' => '/playlists/explore', 'handler' => [controller\Playlist::class, 'explore']],
            ['method' => 'GET', 'path' => '/playlists/share-code', 'handler' => [controller\Playlist::class, 'shareCode']],
            ['method' => 'GET', 'path' => '/playlists', 'handler' => [controller\Playlist::class, 'mine']],
            ['method' => 'GET', 'path' => '/playlists/:id', 'handler' => [controller\Playlist::class, 'show']],

            // 追剧日历
            ['method' => 'GET', 'path' => '/updates', 'handler' => [controller\Calendar::class, 'index']],

            // 午夜剧场（immersive 壳）；catalog 字面量须在 :id 类路由之前
            ['method' => 'GET', 'path' => '/midnight-theater/catalog', 'handler' => [controller\Midnight::class, 'catalog']],
            ['method' => 'GET', 'path' => '/midnight-theater', 'handler' => [controller\Midnight::class, 'index']],

            // 应用下载页（任务 3.8，参照 /download；站长裁定：下载链接取系统参数）
            ['method' => 'GET', 'path' => '/download', 'handler' => [controller\Entry::class, 'download']],

            // /s 短剧分享码入口：参照实测无码时回落首页（任务 4.5d），不单独建页
            ['method' => 'GET', 'path' => '/s', 'handler' => [controller\Entry::class, 'home']],

            // 为你推荐（任务 4.6e：CollectionShell 第三 slug，与 trending 同版式、标题不同）
            ['method' => 'GET', 'path' => '/collections/today', 'handler' => [controller\AiSearch::class, 'today']],

            // 旧 /ai-search → 302 /ai-chat（智能搜统一走核心 /api/ai/responses SSE）。
            // /ai-chat/:id 由核心 AiChat::thread 承接：首段 ai-chat 已被核心占用，插件再声明会被整包拒绝。
            ['method' => 'GET', 'path' => '/ai-search', 'handler' => [controller\AiSearch::class, 'index']],
        ];
    }

    public function domain(): ?string
    {
        return null;
    }
}
