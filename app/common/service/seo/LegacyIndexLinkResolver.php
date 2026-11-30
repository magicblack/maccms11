<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\service\social\CommentPageService;
use app\common\service\UrlRuleService;
use app\common\util\LegacyPathinfo;
use think\facade\Db;

/**
 * v10 `index.php` 旧链接的第三环解析：把 v10 出厂动态 URL
 * （`index.php/vod/detail/id/123.html` 这类「控制器/动作/参数名/参数值」交替拼接的 PATHINFO 形态，
 * v10 `mac_url()` 调 ThinkPHP `url()` 生成，再在前面拼 `index.php/`）反解成「v11 当前 `url_rule` 生成的地址」，
 * 交给 `app\\web\\controller\\UrlRuleDispatch` 301。排在 `UrlRuleService::parseAny()`（现行 12 个模板）与
 * `UrlRuleService::resolveOldLink()`（`url_rule_history` 历史模板）之后、404 之前。
 *
 * **前提**：路径以字面量 `index.php/` 开头（前缀分隔符永远是 `/`，与 `legacy.pathinfo_depr` 无关）；也接受无
 * 前缀的同形地址（v10 `rewrite.status=1` 站点的 `/vod/detail/id/123.html`），但**只有「控制器/动作」命中白名单
 * 才处理**，否则返回 `null` 走 404，不误吞。白名单之外（`ajax`、接口、表单提交，以及 v11 没有落点的页面）
 * 一律 `null`，不猜测。v10 `index` 模块全部公开动作的去向见 
 * 。
 *
 * **解析**：去两端 `/`、剥后缀（`legacy.url_html_suffix`，覆盖 `suffix_hide=1` 的 `index.php/vod/detail/id/123/`
 * 形态）、按 `legacy.pathinfo_depr` 切段（{@see LegacyPathinfo}，与 `api.php` 旧入口同一份实现），取
 * controller（小写）、action（小写，缺省 `index`，ThinkPHP `default_action`）、其余成对参数。`index.php` 后面
 * 什么都没有等价于 v10 默认的 `index/index`。
 *
 * **`id` 的还原**：v10 链接里 `id` 的呈现随 `rewrite.<type>_id`（0 数字 / 1 `*_en` 别名 / 2 `mac_alphaID`
 * 加密），v11 对应 `url_rule.<type>_id_mode`；详情页型按自己的模式、`play`/`down` 按 `vod_id_mode`、
 * `manga/play` 按 `manga_id_mode`、分类页按 `type_id_mode`，都经 {@see UrlRuleService} 反解，还原失败即视为不存在。
 *
 * **结果形状**（`null` = 不处理，走 404）：
 * - `['type' => 页型, 'params' => 反解出的参数, 'query' => 要带到目标地址的查询串]`：交给
 *   `UrlRuleService::buildFromResolved()` 生成现行规则下的地址（内容不存在时它返回 `null`，调用方直接 404，
 *   不 301 到死链）；
 * - `['fixed_path' => '/gbook' 之类（含查询串）]`：固定页、搜索页，以及已经校验过内容存在的文章分页地址。
 *
 * **不做**：`rewrite.route` 自定义伪静态 DSL 的反解（如 `/voddetail/123.html`）、`view.*=2` 静态目录形态、
 * `?s=/vod/detail/id/123.html` 形态——见 「不做」。
 */
final class LegacyIndexLinkResolver
{
    private const LITERAL_PREFIX = 'index.php';

    /**
     * 详情页型：`controller/action` => [页型, `id` 反解用的 `<type>_id_mode` 键]。
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const DETAIL = [
        'vod/detail'     => ['vod', 'vod'],
        'art/detail'     => ['art', 'art'],
        'art/read'       => ['art', 'art'],
        'manga/detail'   => ['manga', 'manga'],
        'actor/detail'   => ['actor', 'actor'],
        'role/detail'    => ['role', 'role'],
        'topic/detail'   => ['topic', 'topic'],
        'website/detail' => ['website', 'website'],
        'live/play'      => ['live', 'live'],
    ];

    /**
     * 播放、下载、漫画章节：`controller/action` => [页型, `id` 反解用的 `<type>_id_mode` 键]。
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const EPISODE = [
        'vod/play'   => ['play', 'vod'],
        'vod/down'   => ['down', 'vod'],
        'manga/play' => ['manga_chapter', 'manga'],
    ];

    /**
     * 分类页（`type`/`show` 两种动作，v10 `mac_url('vod/type')`、`mac_url('vod/show')`）。v11 的 `type` 页型
     * 不分模块（`/type/{en}.html`），所以各模块的分类链接落到同一个页型。
     *
     * @var array<int, string>
     */
    private const TYPE_CONTROLLERS = ['vod', 'art', 'actor', 'website', 'manga'];

    /** v10 片段接口：控制器 => 有的 ajax 动作（`application/index/controller/*.php`）。 */
    private const AJAX_ACTIONS = [
        'vod'     => ['ajax_show', 'ajax_search', 'ajax_detail'],
        'art'     => ['ajax_show', 'ajax_search', 'ajax_detail'],
        'actor'   => ['ajax_show', 'ajax_search', 'ajax_detail'],
        'role'    => ['ajax_show', 'ajax_search', 'ajax_detail'],
        'website' => ['ajax_show', 'ajax_search', 'ajax_detail'],
        'topic'   => ['ajax_search', 'ajax_detail'],
        'plot'    => ['ajax_search', 'ajax_detail'],
    ];

    /**
     * 搜索：`controller` => `module`。v11 `/search` 的 `module` 取值见 `SearchService::MODULES`。
     *
     * @var array<string, string>
     */
    private const SEARCH_MODULES = [
        'vod' => 'vod', 'art' => 'art', 'manga' => 'manga', 'actor' => 'actor', 'role' => 'role', 'website' => 'website', 'topic' => 'topic',
    ];

    /**
     * 搜索旧地址要保留的 v10 变量 => v11 `/search` 查询键。网址的 `lang` 是网址语言筛选，换名 `website_lang`
     * 避开 v11 的界面语言参数。
     *
     * @var array<string, array<string, string>>
     */
    public const SEARCH_PASS_THROUGH = [
        '*'       => ['by' => 'by', 'order' => 'order'],
        'art'     => ['by' => 'by', 'order' => 'order', 'tag' => 'tag', 'class' => 'class', 'level' => 'level', 'letter' => 'letter'],
        'website' => [
            'by'   => 'by', 'order' => 'order', 'tag' => 'tag', 'class' => 'class', 'level' => 'level', 'letter' => 'letter',
            'area' => 'area', 'lang' => 'website_lang', 'ids' => 'ids', 'name' => 'name',
        ],
    ];

    /**
     * 固定页：`controller/action` => v11 路径。
     *
     * @var array<string, string>
     */
    private const FIXED = [
        'index/index'   => '/',
        'gbook/index'   => '/gbook',
        'topic/index'   => '/topic',
        'actor/index'   => '/actor',
        'role/index'    => '/role',
        'website/index' => '/website',
        'art/index'     => '/art',
        'manga/index'   => '/manga',
        'live/show'     => '/live',
        'search/index'  => '/search',
        // 
        'vod/index'      => '/vod',
        'vod/last_vod'   => '/vod/last',
        'vod/search_hub' => '/search/hub',
        'plot/index'     => '/plot',
        'role/show'      => '/role',
        'map/index'      => '/map',
        'rss/index'      => '/rss',
        'rss/baidu'      => '/rss/baidu.xml',
        'rss/google'     => '/rss/google.xml',
        'rss/so'         => '/rss/so.xml',
        'rss/sogou'      => '/rss/sogou.xml',
        'rss/bing'       => '/rss/bing.xml',
        'rss/sm'         => '/rss/sm.xml',
        'index/home'     => '/site-publish/enter',
        'index/ai_chat'  => '/ai-chat',
        'pwa/manifest'   => '/pwa/manifest.json',
        'pwa/sw'         => '/pwa/sw.js',
        'pwa/offline'    => '/pwa/offline',
        // ：v10 图形验证码图片（模板 `{:mac_url('verify/index')}`），会话 Cookie 在目标地址下发。
        'verify/index' => '/verify/index',
    ];

    /**
     * 挂在影片上的原生页：`controller/action` => v11 路径前缀，`id` 按 `vod_id_mode` 反解后拼在后面。
     * v10 这几个动作都走 `label_vod_detail()`（与 `vod/detail` 同一个 `id`）。
     *
     * @var array<string, string>
     */
    private const VOD_SUBPAGES = [
        'vod/plot'      => '/plot/',
        'plot/detail'   => '/plot/',
        'vod/role'      => '/vod/role/',
        'vod/copyright' => '/vod/copyright/',
    ];

    /**
     * 独立播放器 / 下载器页：`controller/action` => v11 路径前缀，`id` 按
     * `vod_id_mode` 反解，后面拼 `/{id}/{sid}/{nid}`。影片不存在即 404；集数越界由目标页 404。
     *
     * @var array<string, string>
     */
    private const PLAYER_PAGES = [
        'vod/player' => '/vod/player/',
        'vod/downer' => '/vod/downer/',
    ];

    /**
     * 会员中心页面：v10 `user/<action>` => v11 路径。v10 的 `user/<action>` 与 v11 路由一一对应，
     * 只有 `mall_orders` 在 v11 写成 `mall-orders`。参数语义不同的 `user/visit`（uid）、`user/order_info`（order_id）
     * 见 {@see userLegacyParamPath()}；`user/pay`、`user/gopay` 见 {@see userPayPath()}；
     * v11 没有页面的不在表里，见计划清单。
     *
     * @var array<string, string>
     */
    private const USER_PAGES = [
        'index'   => '/user/index', 'login' => '/user/login', 'ajax_login' => '/user/ajax_login', 'logout' => '/user/logout',
        'reg'     => '/user/reg', 'findpass' => '/user/findpass', 'info' => '/user/info', 'bind' => '/user/bind',
        'unbind'  => '/user/unbind', 'upgrade' => '/user/upgrade', 'benefits' => '/user/benefits', 'checkin' => '/user/checkin',
        'popedom' => '/user/popedom', 'plays' => '/user/plays', 'downs' => '/user/downs', 'favs' => '/user/favs',
        'notify'  => '/user/notify', 'dynamics' => '/user/dynamics', 'mall' => '/user/mall', 'mall_orders' => '/user/mall-orders',
        'cash'    => '/user/cash', 'reward' => '/user/reward', 'orders' => '/user/orders', 'cards' => '/user/cards',
        'comment' => '/user/comment', 'gbook' => '/user/gbook', 'invite' => '/user/invite',
        'plog'    => '/user/plog', 'ulog' => '/user/ulog', 'portrait' => '/user/portrait', 'findpass_msg' => '/user/findpass-msg',
        'buy'     => '/user/buy',
    ];

    /**
     * 单条内容 RSS：`controller/rss` 的 `id` 按该模块的 `<type>_id_mode` 反解，内容存在时 301 到
     * `/<module>/rss/<数字 id>`。v10 `Manga.php` 没有 `rss()`，`manga/rss` 不在表里（404）。
     * 模块 => id 反解与判存在用的 `<type>`：`plot`是影片。
     *
     * @var array<string, string>
     */
    private const RSS_MODULES = ['vod' => 'vod', 'art' => 'art', 'actor' => 'actor', 'role' => 'role', 'topic' => 'topic', 'website' => 'website', 'plot' => 'vod'];

    /** v11 `Label::show()` 认的模板文件名（`app/web/controller/Label.php`），不合规的不 301。 */
    private const LABEL_FILE = '/^[A-Za-z0-9_-]{1,60}$/';

    /** v11 `site-publish/group/:id` 路由的 `id` 形态。 */
    private const PUBLISH_GROUP_ID = '/^[a-z0-9_-]{1,32}$/';

    /**
     * v10 分类列表页的筛选参数 => v11 `Type::show()` 认的查询键。v10 `lang`（语种）对应 v11 的 `vod_lang`；
     * 排序字段 v10 叫 `by`（`order` 是升降序），v11 的 `order` 取的是排序字段，见 {@see ORDER_VALUES}。
     * `actor`、`director`、`wd`、`sex` 自  起 v11 也认（D103 改回 v10）；`ids`、`tid`、`isend`、`name`、
     * `blood`、`starsign` 自  起也认。各模块只带它自己认的键（{@see MODULE_FILTERS}，v10 对别的模块的参数是忽略）；
     * website 的 `lang` 写到 `website_lang`（{@see LANG_KEY}）。
     *
     * @var array<string, string>
     */
    private const SHOW_FILTERS = [
        'area'     => 'area',
        'lang'     => 'vod_lang',
        'year'     => 'year',
        'state'    => 'state',
        'version'  => 'version',
        'letter'   => 'letter',
        'class'    => 'class',
        'tag'      => 'tag',
        'level'    => 'level',
        'actor'    => 'actor',
        'director' => 'director',
        'wd'       => 'wd',
        'sex'      => 'sex',
        'ids'      => 'ids',
        'tid'      => 'tid',
        'isend'    => 'isend',
        'name'     => 'name',
        'blood'    => 'blood',
        'starsign' => 'starsign',
    ];

    /**
     * 各模块分类页认的 v10 筛选参数（，v10 `application/common/model/<M>.php::listCacheData()` 的 `paging=yes`
     * 分支逐个核对；与 v11 各 `*PublicService::ALLOWED_QUERY_KEYS` 对应）。
     *
     * @var array<string, array<int, string>>
     */
    private const MODULE_FILTERS = [
        'vod'     => ['area', 'lang', 'year', 'state', 'version', 'letter', 'class', 'tag', 'level', 'actor', 'director', 'wd', 'ids', 'tid', 'isend', 'name'],
        'art'     => ['letter', 'class', 'tag', 'level', 'wd', 'ids', 'tid', 'name'],
        'manga'   => ['letter', 'class', 'tag', 'level', 'wd', 'ids', 'tid', 'name'],
        'actor'   => ['letter', 'level', 'wd', 'sex', 'area', 'blood', 'starsign', 'ids'],
        'website' => ['letter', 'class', 'tag', 'level', 'wd', 'area', 'lang', 'name', 'ids'],
    ];

    /** v10 `lang`（语种）在各模块 v11 的查询键：vod `vod_lang`、website `website_lang`（`lang` 本身是界面语言）。 */
    private const LANG_KEY = ['vod' => 'vod_lang', 'website' => 'website_lang'];

    /**
     * v11 `order` 的取值（{@see \app\common\util\ContentListOrder::COLUMNS} 的键）；v10 `by` 取这些之外的值
     * v11 没有对应排序，丢弃；`rnd`（随机）自  起也认。v10 的 `order`（升降序）对应 v11 的 `sort`。
     *
     * @var array<int, string>
     */
    public const ORDER_VALUES = ['id', 'time', 'time_add', 'hits', 'hits_day', 'hits_week', 'hits_month', 'score', 'up', 'down', 'level', 'rnd'];

    public function __construct(
        private readonly LegacyPathinfo $pathinfo,
        private readonly UrlRuleService $urlRuleService,
        private readonly CommentPageService $commentPageService,
    ) {
    }

    /**
     * @param string               $path  `Route::miss()` 传来的 `$request->pathinfo()`（无前导 `/`，后缀原样保留）
     * @param array<string, mixed> $query 请求的查询串（`vod/search?wd=` 的 `wd`、分类页的筛选参数可能在这里）
     *
     * @return array{type: string, params: array<string, int|string>, query: array<string, string>}|array{fixed_path: string}|null
     */
    public function resolve(string $path, array $query = []): ?array
    {
        $path = ltrim($path, '/');

        // 前缀：`index.php` 后必须是 `/` 或到此为止（`index.phpX/...` 不是旧入口前缀）。
        $rest = $path;
        if (str_starts_with($path, self::LITERAL_PREFIX)) {
            $after = substr($path, strlen(self::LITERAL_PREFIX));
            if ($after === '' || $after[0] === '/') {
                $rest = ltrim($after, '/');
            }
        }

        // 覆盖 `suffix_hide=1` 形态（`.../id/123/`）：两端的 `/` 无论分隔符是什么都先去掉。
        $segments = $this->pathinfo->segments(trim($rest, '/'));

        $controller = $segments === [] ? 'index' : strtolower(array_shift($segments));
        $action     = $segments === [] ? 'index' : strtolower(array_shift($segments));
        $key        = $controller . '/' . $action;
        $pairs      = array_map(static fn (string $v): string => strip_tags($v), $this->pathinfo->pairs($segments));

        if (isset(self::FIXED[$key])) {
            return ['fixed_path' => self::FIXED[$key]];
        }

        if (isset(self::DETAIL[$key])) {
            return $this->resolveDetail($key, $pairs);
        }

        if (isset(self::EPISODE[$key])) {
            return $this->resolveEpisode($key, $pairs);
        }

        if (isset(self::VOD_SUBPAGES[$key])) {
            return $this->resolveVodSubpage($key, $pairs);
        }

        if (isset(self::PLAYER_PAGES[$key])) {
            return $this->resolvePlayerPage($key, $pairs);
        }

        if ($action === 'rss' && isset(self::RSS_MODULES[$controller])) {
            $type = self::RSS_MODULES[$controller];
            $id   = $this->contentId($type, $pairs['id'] ?? '');

            return $id !== null && $this->urlRuleService->buildFromResolved($type, ['id' => $id]) !== null
                ? ['fixed_path' => '/' . $controller . '/rss/' . $id]
                : null;
        }

        if ($controller === 'label') {
            return preg_match(self::LABEL_FILE, $action) === 1 ? ['fixed_path' => '/label/' . $action] : null;
        }

        if ($controller === 'user' && isset(self::USER_PAGES[$action])) {
            return ['fixed_path' => $this->userPath($action, array_merge($this->stringValues($query), $pairs))];
        }

        if ($key === 'user/visit' || $key === 'user/order_info') {
            return ['fixed_path' => $this->userLegacyParamPath($action, array_merge($this->stringValues($query), $pairs))];
        }

        if ($key === 'user/pay' || $key === 'user/gopay') {
            return $this->userPayPath(array_merge($this->stringValues($query), $pairs));
        }

        if ($key === 'index/publish_group') {
            $id = $pairs['id'] ?? '';

            return preg_match(self::PUBLISH_GROUP_ID, $id) === 1 ? ['fixed_path' => '/site-publish/group/' . $id] : null;
        }

        if ($key === 'comment/index') {
            return $this->commentPath(array_merge($this->stringValues($query), $pairs));
        }

        if ($key === 'plot/search') {
            return ['fixed_path' => $this->plotSearchPath(array_merge($this->stringValues($query), $pairs))];
        }

        if (in_array($controller, self::TYPE_CONTROLLERS, true) && in_array($action, ['type', 'show'], true)) {
            return $this->resolveType($controller, $pairs, $query);
        }

        if ($action === 'search' && isset(self::SEARCH_MODULES[$controller])) {
            // ：v10 影片搜索页（默认模板 `vod/search.html` → `api.php/search/index?module=all`）同时搜影片、文章、漫画。
            return $this->resolveSearch($controller === 'vod' ? 'all' : self::SEARCH_MODULES[$controller], $pairs, $query);
        }

        return null;
    }

    /**
     * v10 前台 JSON/图片小接口：控制器 => 认领的动作。
     * `search_history_clear`、`ai_chat` 由  补上。
     *
     * @var array<string, array<int, string>>
     */
    private const INDEX_AJAX = [
        'ajax'   => ['data', 'suggest', 'search_hot', 'search_history', 'search_history_clear', 'ai_chat', 'guess_manga', 'guess_art', 'home_hot_tab', 'hits', 'referer', 'digg', 'score', 'pwd', 'desktop'],
        'qrcode' => ['index'],
        'verify' => ['check'],
    ];

    /**
     * ：`[index.php/]ajax/<动作>`、`qrcode/index`、`verify/check` 旧地址（`verify/index` 归  的字面映射）（前缀、分隔符、后缀同 {@see resolve()}），
     * 不认领时返回 `null`。`params` 是路径参数两两配对的结果（查询串由调用方合并）。
     *
     * @return array{controller: string, action: string, params: array<string, string>}|null
     */
    public function resolveIndexAjax(string $path): ?array
    {
        $path = ltrim($path, '/');
        $rest = $path;
        if (str_starts_with($path, self::LITERAL_PREFIX)) {
            $after = substr($path, strlen(self::LITERAL_PREFIX));
            if ($after === '' || $after[0] === '/') {
                $rest = ltrim($after, '/');
            }
        }
        $segments = $this->pathinfo->segments(trim($rest, '/'));
        if (count($segments) < 2) {
            return null;
        }
        $controller = strtolower($segments[0]);
        $action     = strtolower($segments[1]);
        if (!in_array($action, self::INDEX_AJAX[$controller] ?? [], true)) {
            return null;
        }

        return ['controller' => $controller, 'action' => $action, 'params' => $this->pathinfo->pairs(array_slice($segments, 2))];
    }

    /**
     * v10 地址发布页的两条路由（，`PublishPage::mergePublishRoutes()`：门闸开启时前插 `sitehome` => `index/home`、
     * `publish-<id>` => `index/publish_group`）：单段路径 `sitehome`、`publish-<id>`，可带 `index.php/` 前缀，后缀按
     * `legacy.url_html_suffix` 剥离（隐藏后缀的无后缀、尾随 `/` 形态同样认）。是否开启门闸由调用方判断。不是这两条返回 `null`。
     *
     * @return array{action: 'home'}|array{action: 'group', id: string}|null
     */
    public function resolvePublishRoute(string $path): ?array
    {
        $path = ltrim($path, '/');
        $rest = $path;
        if (str_starts_with($path, self::LITERAL_PREFIX)) {
            $after = substr($path, strlen(self::LITERAL_PREFIX));
            if ($after === '' || $after[0] === '/') {
                $rest = ltrim($after, '/');
            }
        }
        // 整段匹配（不按 `pathinfo_depr` 切分：分隔符配成 `-` 时 `publish-3` 不能被切成两段）。
        $rest = $this->pathinfo->stripSuffix(trim($rest, '/'));
        if ($rest === 'sitehome') {
            return ['action' => 'home'];
        }
        if (preg_match('/\Apublish-([a-z0-9_-]{1,32})\z/', $rest, $m) === 1) {
            return ['action' => 'group', 'id' => $m[1]];
        }

        return null;
    }

    /**
     * v10 片段接口：`<模块>/ajax_show|ajax_search|ajax_detail`（v10 `application/index/controller/*.php`，共 19 个），
     * 前缀与参数解析同 {@see resolve()}。返回要渲染的模板与「同名非 ajax 页面」的转发目标；不是这 19 个动作返回 `null`。
     * 内容不存在时 `target` 为 `null`（调用方 404）。转发目标：
     * - `['handler' => 'type', 'en' => 分类 slug, 'query' => v11 筛选参数]`：分类页（ajax_show 的 vod/art/actor/website）；
     * - `['handler' => 'role_index', 'query' => []]`：角色列表页（role/ajax_show，v10 `label_role()`）；
     * - `['handler' => 'search', 'query' => ['module' => …, 'wd' => …, 'page' => …]]`：搜索页；plot 为 `plot_search`；
     * - `['handler' => 'detail', 'type' => 页型, 'id' => 主键]`：详情页；plot 为 `plot_detail`。
     *
     * @param array<string, mixed> $query
     *
     * @return array{template: string, target: array<string, mixed>|null}|null
     */
    public function resolveAjax(string $path, array $query = []): ?array
    {
        $path = ltrim($path, '/');
        $rest = $path;
        if (str_starts_with($path, self::LITERAL_PREFIX)) {
            $after = substr($path, strlen(self::LITERAL_PREFIX));
            if ($after === '' || $after[0] === '/') {
                $rest = ltrim($after, '/');
            }
        }
        $segments = $this->pathinfo->segments(trim($rest, '/'));
        if (count($segments) < 2) {
            return null;
        }
        $controller = strtolower($segments[0]);
        $action     = strtolower($segments[1]);
        $segments   = array_slice($segments, 2);
        if (!in_array($action, self::AJAX_ACTIONS[$controller] ?? [], true)) {
            return null;
        }
        $pairs    = array_map(static fn (string $v): string => strip_tags($v), $this->pathinfo->pairs($segments));
        $template = $controller . '/' . $action;

        if ($action === 'ajax_search') {
            $params = array_merge($this->stringValues($query), $pairs);
            return ['template' => $template, 'target' => $controller === 'plot'
                ? ['handler' => 'plot_search', 'query' => $this->plotSearchQuery($params)]
                : ['handler' => 'search', 'query' => $this->searchQuery(self::SEARCH_MODULES[$controller], $params)]];
        }

        if ($action === 'ajax_show') {
            if ($controller === 'role') {
                return ['template' => $template, 'target' => ['handler' => 'role_index', 'query' => []]];
            }
            $type = $this->resolveType($controller, $pairs, $query);

            return ['template' => $template, 'target' => $type === null ? null : ['handler' => 'type', 'en' => (string) $type['params']['en'], 'query' => $type['query']]];
        }

        // ajax_detail
        if ($controller === 'plot') {
            $id = $this->contentId('vod', $pairs['id'] ?? '');

            return ['template' => $template, 'target' => $id === null ? null : ['handler' => 'plot_detail', 'id' => $id]];
        }
        [$type, $modeType] = self::DETAIL[$controller . '/detail'];
        $id                = $this->contentId($modeType, $pairs['id'] ?? '');

        return ['template' => $template, 'target' => $id === null ? null : ['handler' => 'detail', 'type' => $type, 'id' => $id]];
    }

    /**
     * @param array<string, string> $pairs
     *
     * @return array{type: string, params: array<string, int|string>, query: array<string, string>}|array{fixed_path: string}|null
     */
    private function resolveDetail(string $key, array $pairs): ?array
    {
        [$type, $modeType] = self::DETAIL[$key];

        $id = $this->contentId($modeType, $pairs['id'] ?? '');
        if ($id === null) {
            return null;
        }

        if ($type === 'art') {
            $page = $this->positiveInt($pairs['page'] ?? '1');
            if ($page === null) {
                return null;
            }

            // 文章分页：`url_rule.art` 模板以纯 `{page}` 收尾时（UrlRuleTemplate §3.5）现行规则本身带分页，
            // 否则分页地址是原生 `/art/{id}/{page}`（`Art::page()` 的 canonical 同一口径）。先确认文章存在，
            // 不存在即 404，不 301 到死链。v10 阅读页 `art/read`第 1 页也去阅读页，不去详情页。
            if ($page >= 2 || $key === 'art/read') {
                $plain = $this->urlRuleService->buildFromResolved('art', ['id' => $id]);
                if ($plain === null) {
                    return null;
                }

                $withPage = $this->urlRuleService->buildFromResolved('art', ['id' => $id, 'page' => $page]);

                return ['fixed_path' => ($withPage !== null && $withPage !== $plain) ? $withPage : '/art/' . $id . '/' . $page];
            }
        }

        return ['type' => $type, 'params' => ['id' => $id], 'query' => []];
    }

    /**
     * @param array<string, string> $pairs
     *
     * @return array{type: string, params: array<string, int|string>, query: array<string, string>}|null
     */
    private function resolveEpisode(string $key, array $pairs): ?array
    {
        [$type, $modeType] = self::EPISODE[$key];

        $id  = $this->contentId($modeType, $pairs['id'] ?? '');
        $sid = $this->positiveInt($pairs['sid'] ?? '');
        $nid = $this->positiveInt($pairs['nid'] ?? '');
        if ($id === null || $sid === null || $nid === null) {
            return null;
        }

        return ['type' => $type, 'params' => ['id' => $id, 'sid' => $sid, 'nid' => $nid], 'query' => []];
    }

    /**
     * @param array<string, string> $pairs
     * @param array<string, mixed>  $query
     *
     * @return array{type: string, params: array<string, int|string>, query: array<string, string>}|null
     */
    private function resolveType(string $controller, array $pairs, array $query): ?array
    {
        $raw = $pairs['id'] ?? '';
        // ：v10 `Actor::show()` 不带 id 时落到第一个启用的演员分类（默认模板「更多」链接就是这个形态）。
        if ($raw === '' && $controller === 'actor') {
            $en = self::defaultActorTypeEn();
        } else {
            $en = $raw === '' ? null : $this->urlRuleService->realTypeEnFromSegment($raw);
        }
        if ($en === null) {
            return null;
        }

        // 路径参数优先于查询串（v10 `Request::param()` 的合并顺序，`LegacyApiPhpDispatch` 类文档第 4 点）。
        $merged = array_merge($this->stringValues($query), $pairs);

        $carried = [];
        foreach (self::MODULE_FILTERS[$controller] as $v10Key) {
            if (isset($merged[$v10Key]) && $merged[$v10Key] !== '') {
                $v11Key           = $v10Key === 'lang' ? self::LANG_KEY[$controller] : self::SHOW_FILTERS[$v10Key];
                $carried[$v11Key] = $merged[$v10Key];
            }
        }
        if (isset($merged['by']) && in_array($merged['by'], self::ORDER_VALUES, true)) {
            $carried['order'] = $merged['by'];
        }
        if (isset($merged['order']) && in_array($merged['order'], ['asc', 'desc'], true)) {
            $carried['sort'] = $merged['order'];
        }
        $page = $this->positiveInt($merged['page'] ?? '');
        if ($page !== null && $page >= 2) {
            $carried['page'] = (string) $page;
        }

        ksort($carried);

        return ['type' => 'type', 'params' => ['en' => $en], 'query' => $carried];
    }

    /**
     * 第一个启用的演员分类（`mid=8`）的 `en`（，v10 `Actor::show()` 的
     * `model('Type')->where(['type_mid'=>8,'type_status'=>1])->find()`，主键序第一个）；没有返回 `null`。
     * {@see LegacyRewriteLinkResolver} 的 `actorshow` 也用它。
     */
    public static function defaultActorTypeEn(): ?string
    {
        $en = Db::name('type')->where('mid', 8)->where('status', 1)->order('id', 'asc')->value('en');

        return is_string($en) && $en !== '' ? $en : null;
    }

    /**
     * `vod/plot`、`plot/detail`、`vod/role`、`vod/copyright`：影片不存在即 404，不 301 到死链（与详情页同一口径，
     * 用 `buildFromResolved('vod')` 判存在）。
     *
     * @param array<string, string> $pairs
     *
     * @return array{fixed_path: string}|null
     */
    private function resolveVodSubpage(string $key, array $pairs): ?array
    {
        $id = $this->contentId('vod', $pairs['id'] ?? '');
        if ($id === null || $this->urlRuleService->buildFromResolved('vod', ['id' => $id]) === null) {
            return null;
        }

        return ['fixed_path' => self::VOD_SUBPAGES[$key] . $id];
    }

    /**
     * @param array<string, string> $pairs
     *
     * @return array{fixed_path: string}|null
     */
    private function resolvePlayerPage(string $key, array $pairs): ?array
    {
        $id  = $this->contentId('vod', $pairs['id'] ?? '');
        $sid = $this->positiveInt($pairs['sid'] ?? '');
        $nid = $this->positiveInt($pairs['nid'] ?? '');
        if ($id === null || $sid === null || $nid === null || $this->urlRuleService->buildFromResolved('vod', ['id' => $id]) === null) {
            return null;
        }

        return ['fixed_path' => self::PLAYER_PAGES[$key] . $id . '/' . $sid . '/' . $nid];
    }

    /**
     * 会员中心：带上翻页（第 2 页起）；`bind`/`unbind`/`findpass_msg` 另带 `ac`（v10 与 v11 都只认 `email`/`phone`），
     * `plog` 带 `filter`，`ulog` 带 `mid`、`type`。
     *
     * @param array<string, string> $params
     */
    private function userPath(string $action, array $params): string
    {
        $out = [];

        $ac = $params['ac'] ?? '';
        if (in_array($action, ['bind', 'unbind', 'findpass_msg'], true) && in_array($ac, ['email', 'phone'], true)) {
            $out['ac'] = $ac;
        }

        // ：v10 `plog()`/`ulog()` 只认这些取值，其它值等于不筛，不带过去。
        $filter = $params['filter'] ?? '';
        if ($action === 'plog' && in_array($filter, ['income', 'expense'], true)) {
            $out['filter'] = $filter;
        }
        if ($action === 'ulog') {
            if (in_array($params['mid'] ?? '', ['1', '2', '3', '8'], true)) {
                $out['mid'] = $params['mid'];
            }
            if (in_array($params['type'] ?? '', ['1', '2', '3', '4', '5'], true)) {
                $out['type'] = $params['type'];
            }
        }

        $page = $this->positiveInt($params['page'] ?? '');
        if ($page !== null && $page >= 2) {
            $out['page'] = (string) $page;
        }

        ksort($out);

        return self::USER_PAGES[$action] . ($out === [] ? '' : '?' . http_build_query($out));
    }

    /**
     * ：v10 `comment/index`（`mid`、`rid`，分页 `page`；参数可在查询串或 pathinfo 键值对里）→ 独立评论页。
     * `mid`/`rid` 非法或内容不存在/不可见时 null（404，不 301 到死链），判定同 `/comment` 页本身。
     *
     * @param array<string, string> $params
     *
     * @return array{fixed_path: string}|null
     */
    private function commentPath(array $params): ?array
    {
        $mid = $this->positiveInt($params['mid'] ?? '');
        $rid = $this->positiveInt($params['rid'] ?? '');
        if ($mid === null || $rid === null || $this->commentPageService->contentUrl($mid, $rid) === null) {
            return null;
        }

        $out  = ['mid' => (string) $mid, 'rid' => (string) $rid];
        $page = $this->positiveInt($params['page'] ?? '');
        if ($page !== null && $page >= 2) {
            $out['page'] = (string) $page;
        }
        ksort($out);

        return ['fixed_path' => '/comment?' . http_build_query($out)];
    }

    /**
     * ：`user/pay?order_code=` 与 `user/gopay`（提交动作，GET 旧链接带 `order_code` 时）都 301 到支付页；
     * 不带合规 `order_code`（形态同 `trade/orders/:code`）不 301。
     *
     * @param array<string, string> $params
     *
     * @return array{fixed_path: string}|null
     */
    private function userPayPath(array $params): ?array
    {
        $code = trim($params['order_code'] ?? '');
        if (preg_match('/^[0-9A-Za-z]{1,30}$/', $code) !== 1) {
            return null;
        }

        return ['fixed_path' => '/user/pay?' . http_build_query(['order_code' => $code])];
    }

    /**
     * ：参数语义与 v11 不同的两个会员旧链接，原样带参数 301 到 v11 的同名兼容路由，由路由去做记账/鉴权：
     * `user/visit` → `/user/visit?uid=&url=`（`uid` 照 v10 取 `abs(intval())`），`user/order_info` →
     * `/user/order_info?order_id=`。
     *
     * @param array<string, string> $params
     */
    private function userLegacyParamPath(string $action, array $params): string
    {
        if ($action === 'visit') {
            $out = ['uid' => (string) abs((int) ($params['uid'] ?? '0'))];
            $url = $params['url'] ?? '';
            if ($url !== '') {
                $out['url'] = $url;
            }

            return '/user/visit?' . http_build_query($out);
        }

        return '/user/order_info?' . http_build_query(['order_id' => (string) abs((int) ($params['order_id'] ?? '0'))]);
    }

    /**
     * @param array<string, string> $params
     */
    private function plotSearchPath(array $params): string
    {
        $out = $this->plotSearchQuery($params);

        return '/plot/search' . ($out === [] ? '' : '?' . http_build_query($out));
    }

    /**
     * @param array<string, string> $params
     *
     * @return array<string, string>
     */
    private function plotSearchQuery(array $params): array
    {
        $out = [];

        $wd = trim($params['wd'] ?? '');
        if ($wd !== '') {
            $out['wd'] = $wd;
        }

        $page = $this->positiveInt($params['page'] ?? '');
        if ($page !== null && $page >= 2) {
            $out['page'] = (string) $page;
        }

        ksort($out);

        return $out;
    }

    /**
     * @param array<string, string> $pairs
     * @param array<string, mixed>  $query
     *
     * @return array{fixed_path: string}
     */
    private function resolveSearch(string $module, array $pairs, array $query): array
    {
        return ['fixed_path' => $this->searchPath($module, array_merge($this->stringValues($query), $pairs))];
    }

    /**
     * @param array<string, string> $params
     */
    private function searchPath(string $module, array $params): string
    {
        return '/search?' . http_build_query($this->searchQuery($module, $params));
    }

    /**
     * @param array<string, string> $params
     *
     * @return array<string, string>
     */
    private function searchQuery(string $module, array $params): array
    {
        $out = ['module' => $module];

        $wd = trim($params['wd'] ?? '');
        if ($wd !== '') {
            $out['wd'] = $wd;
        }

        $page = $this->positiveInt($params['page'] ?? '');
        if ($page !== null && $page >= 2) {
            $out['page'] = (string) $page;
        }

        // ：排序与文章/网址搜索页的附加条件（v10 `listCacheData()` 读的分页参数）原样带上，换算由搜索页按模块取舍。
        foreach (self::SEARCH_PASS_THROUGH[$module] ?? self::SEARCH_PASS_THROUGH['*'] as $v10Key => $v11Key) {
            $value = trim($params[$v10Key] ?? '');
            if ($value !== '') {
                $out[$v11Key] = $value;
            }
        }

        ksort($out);

        return $out;
    }

    /**
     * 内容 id 取值 -> 数字主键（按该类型的 id_mode）；空、非法、还原失败都返回 `null`。
     */
    private function contentId(string $modeType, string $raw): ?int
    {
        if ($raw === '') {
            return null;
        }

        return $this->urlRuleService->reverseContentId($modeType, $raw);
    }

    /**
     * 十进制正整数（拒绝空串、非数字、前导零、0）。
     */
    private function positiveInt(string $raw): ?int
    {
        if ($raw === '' || !ctype_digit($raw) || $raw[0] === '0') {
            return null;
        }

        return (int) $raw;
    }

    /**
     * 查询串里只取标量字符串值（数组形态的参数 v10 的 `mac_param_url()` 也不会当字符串用，丢弃）。
     *
     * @param array<string, mixed> $query
     *
     * @return array<string, string>
     */
    private function stringValues(array $query): array
    {
        $out = [];
        foreach ($query as $key => $value) {
            if (is_string($value)) {
                $out[(string) $key] = strip_tags($value);
            }
        }

        return $out;
    }
}
