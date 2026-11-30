<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use think\facade\Db;

/**
 * Page Builder 可编辑页面注册表（twigspike / pb-sandbox）。
 * 路由键格式：module/action，如 vod/type、index/index。
 *
 * @phpstan-type RouteMeta array{route: string, page_type: string, group: string, preview: array<string, mixed>, module: string, action: string}
 */
final class PageRegistry
{
    public const REGION_NAMES = ['site_header', 'hero', 'channel', 'content', 'sidebar', 'footer'];

    /** Page Builder 虚拟路由：全站登录弹窗配置（非前台 URL） */
    public const AUTH_MODAL_VIRTUAL_ROUTE = '__auth_modal__';

    /**
     * 允许在 Page Builder 中编辑的会员/认证路由（固定结构 + trait 编辑）。
     *
     * @var string[]
     */
    public const MEMBER_DESIGNABLE_ROUTES = [
        'user/index',
        'user/notify',
        'user/upgrade',
        'user/buy',
        'user/orders',
        'user/cards',
        'user/benefits',
        'user/favs',
        'user/plays',
        'user/info',
        'user/dynamics',
        'user/checkin',
        'user/invite',
        'user/plog',
        'user/mall',
        'user/mall_orders',
        'user/bind',
        'user/unbind',
        'user/cash',
        'user/login',
        'user/findpass',
    ];

    /** 认证整页路由（layout=auth，无顶栏页脚） */
    public const AUTH_PAGE_ROUTES = [
        'user/login',
        'user/findpass',
        'user/findpass_msg',
    ];

    /**
     * 与另一认证路由共用 PB 配置（仅编译产物路由不同，panel 由路由决定）。
     * @var array<string,string>
     */
    public const AUTH_PAGE_CONFIG_ALIASES = [
        'user/findpass_msg' => 'user/findpass',
    ];

    /** PB 页面选择器中文 label（route => label） */
    public const PICKER_ROUTE_LABELS = [
        'user/index'                   => '个人中心',
        'user/notify'                  => '消息中心',
        'user/upgrade'                 => '充值中心',
        'user/buy'                     => '积分充值',
        'user/orders'                  => '充值记录',
        'user/cards'                   => '卡密充值',
        'user/benefits'                => '会员权益',
        'user/favs'                    => '我的收藏',
        'user/plays'                   => '播放记录',
        'user/info'                    => '资料修改',
        'user/dynamics'                => '我的圈子',
        'user/checkin'                 => '每日签到',
        'user/invite'                  => '邀请好友',
        'user/plog'                    => '积分记录',
        'user/mall'                    => '金币商城',
        'user/mall_orders'             => '商城订单',
        'user/bind'                    => '账号绑定',
        'user/unbind'                  => '账号解绑',
        'user/cash'                    => '积分提现',
        'user/popedom'                 => '会员权限',
        'user/login'                   => '登录注册页',
        'user/findpass'                => '找回密码',
        'user/findpass_msg'            => '找回密码结果',
        'art/detail'                   => '文章详情',
        'art/read'                     => '文章阅读',
        'manga/detail'                 => '漫画详情',
        'manga/play'                   => '漫画阅读',
        'vod/detail'                   => '视频详情',
        'vod/play'                     => '视频播放',
        self::AUTH_MODAL_VIRTUAL_ROUTE => '全站 · 登录弹窗',
    ];

    /** 已注册但无需 Page Builder 编排的 page_type */
    public const NON_DESIGNABLE_PAGE_TYPES = [
        'gate',   // 版权提示、密码门、确认页
        'map',    // 网站地图（Wave D 未落地）
    ];

    /**
     * 已注册但无需 Page Builder 编排的个别路由。
     * 薄功能页、无 kit 组件支撑的播放页、低频子模块等。
     */
    public const NON_DESIGNABLE_ROUTES = [
        'vod/search_hub',  // 移动端搜索落地（仅表单跳转）
        'art/search',      // 无独立前台页：301→/search?module=art，模板为 vod/search
        'user/popedom',      // 有前台页但无 kit panel（权限矩阵仍走 classic twig），搭建预览空壳
        'vod/down',          // 下载地址页（固定选集逻辑）
        'comment/index',     // 评论列表（Wave D 未落地）
        'live/index',        // 直播分类筛选（T0 固定页）
        'live/play',         // 直播播放（live_player 未进 kit）
        'plot/index',
        'plot/detail',
        'special/index',
        'special/detail',
        'role/show',
        'role/index',
        'role/detail',
    ];

    /** @var array<string, RouteMeta>|null */
    private static $routes = null;

    /**
     * @return array<string, RouteMeta>
     */
    public static function routes()
    {
        if (self::$routes !== null) {
            return self::$routes;
        }
        $list = [
            ['index/index', 'home', '首页', []],
            ['vod/type', 'list', '视频', ['id' => 1]],
            ['vod/show', 'list', '视频', ['id' => 1]],
            ['vod/search', 'list', '视频', ['wd' => 'test']],
            ['vod/search_hub', 'list', '视频', []],
            ['vod/index', 'list', '视频', []],
            ['vod/detail', 'detail', '视频', ['id' => 1]],
            ['vod/down', 'detail', '视频', ['id' => 1]],
            ['vod/copyright', 'gate', '视频', ['id' => 1]],
            ['vod/play', 'play', '视频', ['id' => 1, 'sid' => 1, 'nid' => 1]],
            ['vod/confirm', 'gate', '视频', ['id' => 1]],
            ['vod/detail_pwd', 'gate', '视频', ['id' => 1]],
            ['vod/player_pwd', 'gate', '视频', ['id' => 1]],
            ['art/type', 'list', '文章', ['id' => 1]],
            ['art/show', 'list', '文章', ['id' => 1]],
            ['art/index', 'list', '文章', []],
            ['art/search', 'list', '文章', ['wd' => 'test']],
            ['art/detail', 'detail', '文章', ['id' => 1]],
            ['art/detail_pwd', 'gate', '文章', ['id' => 1]],
            ['art/read', 'read', '文章', ['id' => 1, 'page' => 1]],
            ['art/confirm', 'gate', '文章', ['id' => 1]],
            ['manga/type', 'list', '漫画', ['id' => 1]],
            ['manga/show', 'list', '漫画', ['id' => 1]],
            ['manga/index', 'list', '漫画', []],
            ['manga/detail', 'detail', '漫画', ['id' => 1]],
            ['manga/play', 'play', '漫画', ['id' => 1, 'sid' => 1, 'nid' => 1]],
            ['manga/detail_pwd', 'gate', '漫画', ['id' => 1]],
            ['manga/confirm', 'gate', '漫画', ['id' => 1]],
            ['actor/type', 'list', '演员', ['id' => 1]],
            ['actor/show', 'list', '演员', ['id' => 1]],
            ['actor/index', 'list', '演员', []],
            ['actor/detail', 'detail', '演员', ['id' => 1]],
            ['role/show', 'list', '角色', []],
            ['role/index', 'list', '角色', []],
            ['role/detail', 'detail', '角色', ['id' => 1]],
            ['website/type', 'list', '网址', ['id' => 1]],
            ['website/show', 'list', '网址', ['id' => 1]],
            ['website/index', 'list', '网址', []],
            ['website/detail', 'detail', '网址', ['id' => 1]],
            ['topic/index', 'list', '专题', []],
            ['topic/detail', 'detail', '专题', ['id' => 1]],
            ['plot/index', 'list', '剧情', []],
            ['plot/detail', 'detail', '剧情', ['id' => 1]],
            ['live/show', 'list', '直播', []],
            ['live/index', 'list', '直播', []],
            ['live/play', 'play', '直播', ['id' => 1]],
            ['special/index', 'list', '专题页', []],
            ['special/detail', 'detail', '专题页', ['id' => 1]],
            ['map/index', 'map', '地图', []],
            ['comment/index', 'list', '评论', []],
            ['label/rank', 'rank', '排行', []],
            ['gbook/index', 'gbook', '留言', []],
            ['user/index', 'member', '会员', []],
            ['user/info', 'member', '会员', []],
            ['user/login', 'member', '会员', []],
            ['user/reg', 'member', '会员', []],
            ['user/findpass', 'member', '会员', []],
            ['user/findpass_msg', 'member', '会员', ['ac' => 'email']],
            ['user/favs', 'member', '会员', []],
            ['user/plays', 'member', '会员', []],
            ['user/plog', 'member', '会员', []],
            ['user/downs', 'member', '会员', []],
            ['user/upgrade', 'member', '会员', []],
            ['user/buy', 'member', '会员', []],
            ['user/pay', 'member', '会员', []],
            ['user/payment_weixin', 'member', '会员', []],
            ['user/orders', 'member', '会员', []],
            ['user/benefits', 'member', '会员', []],
            ['user/popedom', 'member', '会员', []],
            ['user/checkin', 'member', '会员', []],
            ['user/invite', 'member', '会员', []],
            ['user/cards', 'member', '会员', []],
            ['user/cash', 'member', '会员', []],
            ['user/reward', 'member', '会员', []],
            ['user/bind', 'member', '会员', []],
            ['user/unbind', 'member', '会员', []],
            ['user/mall', 'member', '会员', []],
            ['user/mall_orders', 'member', '会员', []],
            ['user/notify', 'member', '会员', []],
            ['user/dynamics', 'member', '会员', []],
        ];

        self::$routes = [];
        foreach ($list as $row) {
            $route                = $row[0];
            $parts                = explode('/', $route, 2);
            self::$routes[$route] = [
                'route'     => $route,
                'page_type' => $row[1],
                'group'     => $row[2],
                'preview'   => ['params' => $row[3]],
                'module'    => $parts[0],
                'action'    => isset($parts[1]) ? $parts[1] : '',
            ];
        }
        return self::$routes;
    }

    /**
     * @param string $route
     * @return array<string, mixed>|null
     */
    public static function get($route)
    {
        $route = self::normalizeRoute($route);
        $all   = self::routes();
        return isset($all[$route]) ? $all[$route] : null;
    }

    /**
     * 路由是否在注册表中（含 gate 等系统页，供预览参数等元数据使用）
     *
     * @param string $route
     *
     * @return bool
     */
    public static function isRegistered($route)
    {
        return self::get($route) !== null;
    }

    /**
     * 是否需要在 Page Builder 中可视化编排。
     * gate（版权提示、密码门、确认页等）走固定模板，不提供设计入口。
     *
     * @param string $route
     *
     * @return bool
     */
    public static function isDesignableRoute($route)
    {
        $route = self::normalizeRoute($route);
        if ($route === self::AUTH_MODAL_VIRTUAL_ROUTE) {
            return true;
        }
        $meta = self::get($route);
        if ($meta === null) {
            return false;
        }
        if ($meta['page_type'] === 'member') {
            // 认证整页可编；别名路由（如 findpass_msg→findpass）共用草稿，不进搭建下拉
            if (self::isAuthPageRoute($route)) {
                return !isset(self::AUTH_PAGE_CONFIG_ALIASES[$route]);
            }
            return in_array($route, self::MEMBER_DESIGNABLE_ROUTES, true);
        }
        if (in_array($meta['page_type'], self::NON_DESIGNABLE_PAGE_TYPES, true)) {
            return false;
        }
        if (in_array($meta['route'], self::NON_DESIGNABLE_ROUTES, true)) {
            return false;
        }
        return true;
    }

    /**
     * 是否为 PB 会员壳路由（非认证整页）
     *
     * @param string $route
     *
     * @return bool
     */
    public static function isMemberShellRoute($route)
    {
        $route = self::normalizeRoute($route);
        return in_array($route, self::MEMBER_DESIGNABLE_ROUTES, true)
            && !in_array($route, self::AUTH_PAGE_ROUTES, true);
    }

    /**
     * 是否为认证整页路由
     *
     * @param string $route
     *
     * @return bool
     */
    public static function isAuthPageRoute($route)
    {
        $route = self::normalizeRoute($route);
        return in_array($route, self::AUTH_PAGE_ROUTES, true);
    }

    /**
     * PB 草稿中存储配置的路由（找回密码结果页与找回密码共用）
     *
     * @param string $route
     *
     * @return string
     */
    public static function authPageConfigRoute($route)
    {
        $route = self::normalizeRoute($route);
        if (isset(self::AUTH_PAGE_CONFIG_ALIASES[$route])) {
            return self::AUTH_PAGE_CONFIG_ALIASES[$route];
        }
        return $route;
    }

    /**
     * 编译前台模板时 auth_page.panel 由路由决定，不读草稿 panel
     *
     * @param string $route
     *
     * @return string
     */
    public static function authPagePanelForRoute($route)
    {
        $route = self::normalizeRoute($route);
        if ($route === 'user/login') {
            return 'login';
        }
        if ($route === 'user/findpass') {
            return 'findpass';
        }
        if ($route === 'user/findpass_msg') {
            return 'findpass_msg';
        }
        return '';
    }

    /**
     * @param string $route
     *
     * @return bool
     */
    public static function isAuthModalVirtualRoute($route)
    {
        return self::normalizeRoute($route) === self::AUTH_MODAL_VIRTUAL_ROUTE;
    }

    /**
     * Page Builder 编辑模式：build | member | auth | auth_modal
     *
     * @param string $route
     * @return string
     */
    public static function pageBuilderMode($route)
    {
        $route = self::normalizeRoute($route);
        if ($route === self::AUTH_MODAL_VIRTUAL_ROUTE) {
            return 'auth_modal';
        }
        if (self::isAuthPageRoute($route)) {
            return 'auth';
        }
        if (self::isMemberShellRoute($route)) {
            return 'member';
        }
        return 'build';
    }

    /**
     * 选择器显示 label
     *
     * @param string $route
     *
     * @return string
     */
    public static function pickerLabel($route)
    {
        $route = self::normalizeRoute($route);
        if (isset(self::PICKER_ROUTE_LABELS[$route])) {
            return self::PICKER_ROUTE_LABELS[$route];
        }
        return $route;
    }

    /**
     * 是否允许在 Page Builder 中编辑（同 isDesignableRoute）
     *
     * @param string $route
     *
     * @return bool
     */
    public static function isEditableRoute($route)
    {
        return self::isDesignableRoute($route);
    }

    /**
     * 主题发布时是否须编译 `html/<route>.twig`。
     * 除 PB 可编辑路由外，已注册的会员壳页（如 `user/dynamics`）也须产出 Twig，
     * 否则 `ThemeRenderer` 在动态包缺文件时会 JSON 回退。
     *
     * @param string $route
     */
    public static function shouldPublishCompileRoute($route): bool
    {
        $route = self::normalizeRoute($route);
        if ($route === '' || self::isAuthModalVirtualRoute($route)) {
            return false;
        }
        if (self::isEditableRoute($route)) {
            return true;
        }
        $meta = self::get($route);
        if ($meta === null || ($meta['page_type'] ?? '') !== 'member') {
            return false;
        }

        /** @var string[] */
        static $skip = [
            'user/reg',
            'user/downs',
            'user/payment_weixin',
            'user/reward',
            'user/order_info',
            'user/ulog',
            'user/comment',
            'user/gbook',
            'user/pay',
            'user/ajax_login',
            'user/findpass_msg',
        ];

        return !in_array($route, $skip, true);
    }

    /**
     * @return list<string>
     */
    public static function regionNames()
    {
        return self::REGION_NAMES;
    }

    /**
     * 按分组列出路由（供后台页面选择器）。
     * @return array<string,array<int,array{route:string,label:string,page_type:string}>>
     */
    public static function groupedForPicker()
    {
        $groups = [];
        foreach (self::routes() as $meta) {
            if (!self::isDesignableRoute($meta['route'])) {
                continue;
            }
            $route = $meta['route'];
            if (self::isPickerHiddenTypeList($route)) {
                continue;
            }
            if (self::isAuthPageRoute($route)) {
                $g = '认证';
            } elseif ($meta['page_type'] === 'member') {
                $g = '会员';
            } else {
                $g = $meta['group'];
            }
            if (!isset($groups[$g])) {
                $groups[$g] = [];
            }
            $groups[$g][] = [
                'route'     => $route,
                'label'     => self::pickerLabel($route),
                'page_type' => $meta['page_type'],
            ];
        }
        // 登录弹窗在主题向导（wizard）编辑，搭建页下拉不展示空入口
        return $groups;
    }

    /**
     * 构建前台预览 URL 路径（不含 query）。
     * @param string $route
     * @return string
     */
    public static function previewPath($route)
    {
        if (function_exists('app')) {
            try {
                return app()->make(PageRegistryPreviewPathBuilder::class)->build((string) $route);
            } catch (\Throwable $e) {
                // CLI/单测无容器时走 legacy
            }
        }

        return self::previewPathLegacy($route);
    }

    /**
     * @param string $route
     * @return string
     */
    private static function previewPathLegacy($route)
    {
        $route = self::normalizeRoute($route);
        if ($route === self::AUTH_MODAL_VIRTUAL_ROUTE) {
            return '/';
        }
        $meta = self::get($route);
        if ($meta === null) {
            return '/';
        }
        if ($route === 'index/index') {
            return '/';
        }
        $params = isset($meta['preview']['params']) ? $meta['preview']['params'] : [];
        $params = self::resolvePreviewParamsId($meta, $params);
        if (preg_match('#^(vod|art|actor|website|manga)/show$#', $route) === 1 && isset($params['id'])) {
            $id = (int) $params['id'];
            if ($id > 0) {
                return '/type/' . rawurlencode((string) $id) . '.html';
            }
        }

        $path = 'index.php/' . $meta['module'] . '/' . $meta['action'];
        foreach ($params as $key => $val) {
            if ($val === '' || $val === null) {
                continue;
            }
            $path .= '/' . rawurlencode((string) $key) . '/' . rawurlencode((string) $val);
        }

        return '/' . $path;
    }

    public static function resolvePreviewContentId(string $module, string $action, int $default): int
    {
        return self::resolvePreviewId($module, $action, $default);
    }

    /**
     * `vod/show`、`manga/show` 等分类列表预览：`preview.params.id` 是分类 type_id 种子，
     * 不得用 {@see resolvePreviewId()}（会误查内容表并把 manga_id 当成 type_id）。
     */
    public static function resolvePreviewTypeIdForList(string $module, int $default): int
    {
        $midByModule = [
            'vod'     => 1,
            'art'     => 2,
            'actor'   => 8,
            'website' => 11,
            'manga'   => 12,
        ];
        $mid = $midByModule[$module] ?? 0;
        if ($mid < 1) {
            return $default > 0 ? $default : 1;
        }
        try {
            // 前台分类页只认 status=1；种子 id=1 常为停用占位 → /type/1.html 404
            if ($default > 0) {
                $hit = Db::name('type')->where('id', $default)->where('mid', $mid)->where('status', 1)->value('id');
                if ($hit !== null && (int) $hit > 0) {
                    return (int) $hit;
                }
            }
            $id = (int) Db::name('type')->where('mid', $mid)->where('status', 1)->order('sort asc,id asc')->value('id');
        } catch (\Throwable $e) {
            // 无库或查询失败：勿回落停用种子，交预览层走模块首页/空态
            return 0;
        }

        // 该 mid 无可用分类时返回 0，禁止把停用/错 mid 的 default 再塞回去
        return $id > 0 ? $id : 0;
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public static function resolvePreviewParamsId(array $meta, array $params): array
    {
        if (!isset($params['id'])) {
            return $params;
        }
        $module = (string) ($meta['module'] ?? '');
        $action = (string) ($meta['action'] ?? '');
        if (preg_match('#^(vod|art|actor|website|manga)/(show|type)$#', $module . '/' . $action) === 1) {
            $params['id'] = self::resolvePreviewTypeIdForList($module, (int) $params['id']);
        } else {
            $params['id'] = self::resolvePreviewContentId($module, $action, (int) $params['id']);
        }

        return $params;
    }

    /**
     * 详情/播放类预览的内容 id：固定 id=1 在采集站上常常不存在（被删或采集 id 不从 1 开始）→ 前台 404。
     * id=1 仍是已审核、未进回收站的记录则沿用，否则取该模型最新一条可前台访问的记录；播放页还要求有播放/章节地址。
     *
     * @param string $module
     * @param string $action
     * @param int    $default
     * @return int
     */
    private static function resolvePreviewId($module, $action, $default)
    {
        // v11 主表统一：pk=`id`、`status`、回收站=`recycled_at`（NULL=在架）。
        // plot/detail 以视频 id 访问。
        $tables = [
            // table, requirePlaySource ('vod_play_url'|'chapter_from'|'')
            'vod'     => ['vod', 'vod_play_url'],
            'plot'    => ['vod', ''],
            'art'     => ['art', ''],
            'manga'   => ['manga', 'chapter_from'],
            'actor'   => ['actor', ''],
            'role'    => ['role', ''],
            'website' => ['website', ''],
            'topic'   => ['topic', ''],
        ];
        if (!isset($tables[$module])) {
            return $default;
        }
        list($table, $playSource) = $tables[$module];
        $build                    = static function () use ($table, $playSource, $action) {
            $query = Db::name($table)->where('status', 1)->whereNull('recycled_at');
            if ($playSource === 'chapter_from' && $action === 'play') {
                $query->where('chapter_from', '<>', '');
            }
            if ($playSource === 'vod_play_url' && $action === 'play') {
                $query->whereIn('id', static function ($q) {
                    $q->name('vod_play_url')->field('vod_id')->where('url', '<>', '');
                });
            }

            return $query;
        };
        try {
            if ($default > 0) {
                $hit = $build()->where('id', $default)->value('id');
                if ($hit !== null && (int) $hit > 0) {
                    return (int) $hit;
                }
            }
            $id = (int) $build()->order('id', 'desc')->value('id');
        } catch (\Throwable $e) {
            // 详情/播放预览：无库时仍返回种子 id，由 ThemeDesignPreviewStubs 渲染空态壳，避免路径塌成模块首页
            return $default > 0 ? $default : 1;
        }

        // 无在架内容时保留种子 id，配合前台 stub，勿返回 0 导致预览 URL 丢掉 id
        return $id > 0 ? $id : ($default > 0 ? $default : 1);
    }

    /**
     * homepage.page → pages['index/index']，并保留 homepage 只读兼容。
     * @param array<string, mixed> $cfg
     * @return array<string, mixed>
     */
    public static function migrateConfigPages(array $cfg)
    {
        if (!isset($cfg['pages']) || !is_array($cfg['pages'])) {
            $cfg['pages'] = [];
        }
        if (!isset($cfg['pages']['index/index']) && isset($cfg['homepage']['page']) && is_array($cfg['homepage']['page'])) {
            $cfg['pages']['index/index'] = $cfg['homepage']['page'];
        }
        foreach (self::AUTH_PAGE_CONFIG_ALIASES as $aliasRoute => $baseRoute) {
            if (!isset($cfg['pages'][$aliasRoute]) || !is_array($cfg['pages'][$aliasRoute])) {
                continue;
            }
            if (!isset($cfg['pages'][$baseRoute]) || !is_array($cfg['pages'][$baseRoute])) {
                $cfg['pages'][$baseRoute] = $cfg['pages'][$aliasRoute];
            }
            unset($cfg['pages'][$aliasRoute]);
        }
        if (isset($cfg['pages']['user/findpass']) && is_array($cfg['pages']['user/findpass'])) {
            $cfg['pages']['user/findpass'] = self::normalizeStoredAuthPagePanel(
                $cfg['pages']['user/findpass'],
                'findpass'
            );
        }
        return $cfg;
    }

    /**
     * 草稿中 auth_page.panel 固定为设计路由对应值（别名路由配置已合并到 base）。
     *
     * @param array<string, mixed> $page
     * @param string               $panel
     * @return array<string, mixed>
     */
    private static function normalizeStoredAuthPagePanel(array $page, $panel)
    {
        if (!isset($page['regions']['content']) || !is_array($page['regions']['content'])) {
            return $page;
        }
        foreach ($page['regions']['content'] as $idx => $block) {
            if (!is_array($block) || !isset($block['component']) || (string) $block['component'] !== 'auth_page') {
                continue;
            }
            if (!isset($block['props']) || !is_array($block['props'])) {
                $block['props'] = [];
            }
            $block['props']['panel']          = $panel;
            $page['regions']['content'][$idx] = $block;
        }
        if (isset($page['blocks']) && is_array($page['blocks'])) {
            $page['blocks'] = $page['regions']['content'];
        }
        return $page;
    }

    /**
     * @param mixed $route
     *
     * @return string
     */
    public static function normalizeRoute($route)
    {
        $route = str_replace('\\', '/', trim((string) $route, '/'));
        $route = (string) preg_replace('/\.twig$/', '', $route);
        $route = (string) preg_replace('/\.draft$/', '', $route);
        return $route;
    }

    /**
     * 路由 → 主题内 html 相对路径（不含后缀）。
     * @param string $route
     * @return string 如 vod/type
     */
    public static function themeTemplateRoute($route)
    {
        return self::normalizeRoute($route);
    }

    /**
     * 沉浸式阅读/播放页：无站点顶栏与页脚（小说阅读、漫画阅读）。
     * @param string $route
     * @return bool
     */
    public static function isImmersiveRoute($route)
    {
        $route = self::normalizeRoute($route);
        return in_array($route, ['art/read', 'manga/play'], true);
    }

    /**
     * 漫画/小说频道首页：不挂全站 channel_strip；漫画 banner1 在 hero 拼贴下；小说 banner1 在 genre tabs（nv-tabs-shell）上。
     */
    public static function isChannellessModuleHomeRoute(string $route): bool
    {
        $route = self::normalizeRoute($route);

        return in_array($route, ['art/index', 'manga/index'], true);
    }

    /**
     * Page Builder 左侧结构树可见区域（仅展示该页实际会编译/渲染的槽位）。
     * @param string $route
     * @return list<string>
     */
    public static function editorRegionNames($route)
    {
        $route = self::normalizeRoute($route);
        if ($route === self::AUTH_MODAL_VIRTUAL_ROUTE) {
            return [];
        }
        if (self::isAuthPageRoute($route)) {
            return ['content'];
        }
        if (self::isImmersiveRoute($route)) {
            return ['content'];
        }
        if ($route === 'manga/index') {
            return ['site_header', 'hero', 'content', 'sidebar', 'footer'];
        }
        if ($route === 'art/index') {
            return ['site_header', 'hero', 'content', 'sidebar', 'footer'];
        }
        return self::regionNames();
    }

    /**
     * 沉浸式阅读页：清空除主内容外的六槽，避免草稿残留顶栏/页脚块。
     * @param array<string, mixed> $regions
     * @return array<string, mixed>
     */
    public static function applyImmersivePageRegions(array $regions)
    {
        $content = isset($regions['content']) && is_array($regions['content']) ? $regions['content'] : [];
        $out     = [];
        foreach (self::regionNames() as $name) {
            $out[$name] = ($name === 'content') ? $content : [];
        }
        return $out;
    }

    /**
     * 编译 *.twig 时的 layout 区块开关与 chrome 自动回退策略（按 page_type）。
     * @param string $themeDir 主题根目录
     * @param string $route
     * @param array<string, mixed> $page 含 page_type
     * @param array<string, mixed> $extra 如 components_only
     * @return array<string, mixed>
     */
    public static function layoutOptsForCompile($themeDir, $route, array $page = [], array $extra = [])
    {
        $route    = self::normalizeRoute($route);
        $themeDir = rtrim((string) $themeDir, '/') . '/';

        $baseMap = [
            'site_header' => false,
            'channel'     => false,
            'hero'        => false,
            'footer'      => false,
        ];
        $base = $themeDir . 'html/layout/base.twig';
        if (is_file($base)) {
            $raw = @file_get_contents($base);
            if ($raw !== false && $raw !== '') {
                $baseMap['site_header'] = (strpos($raw, 'block site_header') !== false);
                $baseMap['channel']     = (strpos($raw, 'block channel') !== false);
                $baseMap['hero']        = (strpos($raw, 'block hero') !== false);
                $baseMap['footer']      = (strpos($raw, 'block footer') !== false);
            }
        }

        $pageType = isset($page['page_type']) ? strtolower((string) $page['page_type']) : '';
        if ($pageType === '' && $route === 'index/index') {
            $pageType = 'home';
        }
        if ($pageType === '') {
            $meta     = self::get($route);
            $pageType = ($meta && isset($meta['page_type'])) ? strtolower((string) $meta['page_type']) : 'list';
        }

        $opts = [
            'site_header'      => false,
            'hero'             => false,
            'channel'          => false,
            'footer'           => false,
            'chrome_fallbacks' => false,
        ];

        // 认证整页走 layout/auth，无顶栏页脚；勿按 member 注入 chrome
        if (self::isAuthPageRoute($route)) {
            return array_merge($opts, $extra);
        }

        switch ($pageType) {
            case 'home':
                $opts['site_header']      = $baseMap['site_header'];
                $opts['hero']             = $baseMap['hero'];
                $opts['channel']          = $baseMap['channel'];
                $opts['footer']           = $baseMap['footer'];
                $opts['chrome_fallbacks'] = true;
                break;
            case 'list':
                $opts['site_header'] = $baseMap['site_header'];
                $opts['channel']     = $baseMap['channel'];
                $opts['footer']      = $baseMap['footer'];
                if ($route === 'manga/index') {
                    $opts['hero']    = $baseMap['hero'];
                    $opts['channel'] = false;
                }
                if ($route === 'art/index') {
                    $opts['hero']    = $baseMap['hero'];
                    $opts['channel'] = false;
                }
                break;
            case 'detail':
            case 'play':
            case 'read':
            case 'member':
            case 'rank':
            case 'gbook':
            case 'map':
            case 'gate':
            case 'special':
                if (self::isImmersiveRoute($route)) {
                    $opts['site_header'] = false;
                    $opts['footer']      = false;
                } else {
                    $opts['site_header'] = $baseMap['site_header'];
                    $opts['footer']      = $baseMap['footer'];
                }
                if ($route === 'vod/detail' || $route === 'vod/play') {
                    $opts['channel'] = false;
                }
                break;
            default:
                $opts['site_header'] = $baseMap['site_header'];
                $opts['footer']      = $baseMap['footer'];
                break;
        }

        if (isset($page['layout_compile']) && is_array($page['layout_compile'])) {
            foreach ($page['layout_compile'] as $optKey => $optVal) {
                if (array_key_exists($optKey, $opts)) {
                    $opts[$optKey] = $optVal;
                }
            }
        }

        $channelRegion = $page['regions']['channel'] ?? null;
        if (!self::isChannellessModuleHomeRoute($route)
            && is_array($channelRegion)
            && $channelRegion !== []) {
            $opts['channel'] = true;
        }

        return array_merge($opts, $extra);
    }

    /** 分类列表页 PB 路由：前台 `Type::show` 固定渲染 `type/index`。 */
    private const TYPE_LIST_PB_ROUTES = [
        'vod/type',
        'vod/show',
        'art/type',
        'art/show',
        'manga/type',
        'manga/show',
        // 演员/网址分类同样走 `/type/<en>`（`TypeService::CONTENT_LIST_MIDS` 含 8、11），必须参与 type/index 合并
        'actor/type',
        'actor/show',
        'website/type',
        'website/show',
    ];

    /**
     * PB 路由 → 前台控制器实际 `ThemeRenderer::render()` 的 template 键。
     *
     * @param string $route
     *
     * @return list<string>
     */
    public static function runtimeTwigTemplatesForPbRoute($route)
    {
        $route = self::normalizeRoute($route);
        if (in_array($route, self::TYPE_LIST_PB_ROUTES, true)) {
            return ['type/index'];
        }

        return [$route];
    }

    public static function isTypeListPbRoute(string $route): bool
    {
        return in_array(self::normalizeRoute($route), self::TYPE_LIST_PB_ROUTES, true);
    }

    /**
     * 分类列表 PB 路由对应的 `type.mid`（与 TypeService 模块 mid 一致）。
     */
    public static function typeListMidForPbRoute(string $route): ?int
    {
        $route = self::normalizeRoute($route);
        if (!self::isTypeListPbRoute($route)) {
            return null;
        }
        $module = explode('/', $route, 2)[0];

        return match ($module) {
            'vod'     => 1,
            'art'     => 2,
            'manga'   => 12,
            'actor'   => 8,
            'website' => 11,
            default   => null,
        };
    }

    /** 发布时合并进 type/index.twig 的路由（仅 module/show，不含 module/type）。 */

    /**
     * 演员/网址分类列表：站点没有该 mid 的启用分类时，预览只能回落到 `/actor`、`/website` 索引页，
     * 下拉里列出来是空壳，故隐藏；仍可编辑、仍参与发布合并（有分类后自动出现在下拉）。
     */
    private static function isPickerHiddenTypeList(string $route): bool
    {
        if (preg_match('#^(actor|website)/(show|type)$#', $route) !== 1) {
            return false;
        }

        return self::resolvePreviewTypeIdForList(explode('/', $route, 2)[0], 0) === 0;
    }

    /**
     * 同一 mid 下优先 show、再 type（与发布合并口径一致：有 show 用 show）。
     *
     * @return list<string>
     */
    public static function typeListPbRoutesForMid(int $mid): array
    {
        $show = [];
        $type = [];
        foreach (self::TYPE_LIST_PB_ROUTES as $route) {
            if (self::typeListMidForPbRoute($route) !== $mid) {
                continue;
            }
            if (str_ends_with($route, '/show')) {
                $show[] = $route;
            } else {
                $type[] = $route;
            }
        }

        return array_merge($show, $type);
    }

    public static function isTypeListShowPbRoute(string $route): bool
    {
        $route = self::normalizeRoute($route);

        return self::isTypeListPbRoute($route) && str_ends_with($route, '/show');
    }

    /**
     * @param array<string, mixed> $pages 草稿 `pages`
     */
    /**
     * 控制器 `ThemeRenderer::render()` 用的运行时 Twig 路径与 PB 草稿 `pages` 键不一致时的别名。
     * 例：前台章节阅读渲染 `manga/chapter`，搭建器路由为 `manga/play`。
     *
     * @var array<string, string>
     */
    private const RUNTIME_TWIG_PB_ROUTE_ALIASES = [
        'manga/chapter' => 'manga/play',
    ];

    /**
     * 前台控制器 `ThemeRenderer::render()` 的 template 键 → 磁盘上依次尝试的 twig 路径（无扩展名）。
     *
     * @return list<string>
     */
    public static function runtimeTwigResolveCandidates(string $runtimeTemplate): array
    {
        $runtimeTemplate = str_replace('\\', '/', trim($runtimeTemplate));
        $candidates      = [$runtimeTemplate];
        if (isset(self::RUNTIME_TWIG_PB_ROUTE_ALIASES[$runtimeTemplate])) {
            $candidates[] = self::RUNTIME_TWIG_PB_ROUTE_ALIASES[$runtimeTemplate];
        }

        return array_values(array_unique($candidates));
    }

    /**
     * 主题设计预览：若草稿里编的是 PB 路由键，则改用对应已编译的 `.twig` 路径。
     *
     * @param array<string, mixed> $pages 草稿 `pages`
     */
    public static function previewRuntimeTwig(string $runtimeTemplate, array $pages): string
    {
        $runtimeTemplate = str_replace('\\', '/', trim($runtimeTemplate));
        $pbRoute         = self::pbRouteForRuntimeTwig($runtimeTemplate, $pages);
        if ($pbRoute === null) {
            return $runtimeTemplate;
        }

        // PB 路由键（如 `vod/show`）编译进前台 runtime 路径（如 `type/index`），解析模板须用后者。
        $twigPaths = self::runtimeTwigTemplatesForPbRoute($pbRoute);
        if ($twigPaths !== []) {
            if (in_array($runtimeTemplate, $twigPaths, true)) {
                return $runtimeTemplate;
            }

            return $twigPaths[0];
        }

        return $pbRoute;
    }

    /**
     * @param string               $template
     * @param array<string, mixed> $pages    草稿 `pages`
     *
     * @return string|null
     */
    public static function pbRouteForRuntimeTwig($template, array $pages = [], ?int $typeMid = null)
    {
        $template = str_replace('\\', '/', trim((string) $template));
        if (isset(self::RUNTIME_TWIG_PB_ROUTE_ALIASES[$template])) {
            $alias = self::RUNTIME_TWIG_PB_ROUTE_ALIASES[$template];
            if (isset($pages[$alias]) && is_array($pages[$alias])) {
                return $alias;
            }
        }
        if ($template === 'type/index') {
            // 按当前分类 mid 选 PB 路由，避免 art/type 预览误编译成 vod_list（原先 pages 里先撞到 vod/*）
            if ($typeMid !== null && $typeMid > 0) {
                $preferred = self::typeListPbRoutesForMid($typeMid);
                foreach ($preferred as $candidate) {
                    if (isset($pages[$candidate]) && is_array($pages[$candidate])) {
                        return $candidate;
                    }
                }
                if ($preferred !== []) {
                    return $preferred[0];
                }
            }
            foreach (self::TYPE_LIST_PB_ROUTES as $candidate) {
                if (isset($pages[$candidate]) && is_array($pages[$candidate])) {
                    return $candidate;
                }
            }

            return 'vod/show';
        }
        if (isset($pages[$template]) && is_array($pages[$template])) {
            return $template;
        }
        if (self::get($template) !== null) {
            return $template;
        }

        return null;
    }
}
