<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\service\ConfigService;
use app\common\service\UrlRuleService;
use app\common\util\LegacyRewriteRoute;

/**
 * v10 自定义伪静态（`rewrite.route`）旧地址的兜底解析。
 *
 * 规则来自 `legacy.rewrite_routes`（迁移步骤 `url_rule_config` 写入 v10 原文；开关 `legacy.rewrite_route_status` 关着时不识别，），按 v10 顺序逐条用
 * {@see LegacyRewriteRoute::match()} 匹配，第一条命中的决定去向。排在 `app\web\controller\UrlRuleDispatch` 兜底链的
 * 第二环：现行 `url_rule` 已经命中的地址（迁移把 v10 主形态写成了现行模板）根本到不了这里。
 *
 * 去向（结果形状）：
 * - `['forward' => 处理器, 'args' => [...], 'query' => [...]]`：v11 有同一个页面、但不是 `url_rule` 管的（频道首页、
 *   列表分页、筛选页、搜索、标签页、地图、RSS、剧情页、文章分页）——同址 200，`query` 是换算成 v11 查询键的 v10 变量，
 *   由调用方注入请求后转发。处理器取值：`index` `map` `gbook` `topic` `actor` `role` `type` `search` `search_hub` `plot`
 *   `label` `label_rank` `rss` `art_page`。
 * - `['type' => 页型, 'params' => [...], 'query' => []]`：内容页的非主形态（v10 同一页型的另一种规则，或
 *   主形态已被换成静态路径），由调用方 `buildFromResolved()` 后 301。内容不存在时调用方得到 `null`，继续往下走到 404。
 * - `['fixed_path' => ...]`：单片 RSS（`<module>/rss`，）301 到 `/<module>/rss/<id>`（内容不存在时 `null`）；
 *   v10 规则指向 v11 没有对应动作的页面（站长自定义的目标）时 301 到该模块频道首页，模块也不认识时 301 到首页——
 *   迁移报告里已经列为 error，这里只保证不 404。
 * - `null`：没有规则命中。
 *
 * 变量换算与  的 `LegacyIndexLinkResolver` 同一口径：`id` 按该模块的 `<type>_id_mode` 反解；分类筛选键
 * `lang`→`vod_lang`、`by`→`order`（只认 v11 支持的排序字段）；`page` 只在 ≥2 时带上。
 */
final class LegacyRewriteLinkResolver
{
    /** 内容详情：v10 目标 => [v11 页型, id 反解用的 `<type>_id_mode` 键]。 */
    private const DETAIL = [
        'vod/detail'     => ['vod', 'vod'],
        'art/detail'     => ['art', 'art'],
        'manga/detail'   => ['manga', 'manga'],
        'actor/detail'   => ['actor', 'actor'],
        'role/detail'    => ['role', 'role'],
        'topic/detail'   => ['topic', 'topic'],
        'website/detail' => ['website', 'website'],
        // ：v10 伪静态 `liveplay/<id>` => `live/play`，301 到频道现行地址（同 `LegacyIndexLinkResolver`）。
        'live/play' => ['live', 'live'],
    ];

    /** 播放、下载、漫画章节：v10 目标 => [v11 页型, id 反解用的 `<type>_id_mode` 键]。 */
    private const EPISODE = [
        'vod/play'   => ['play', 'vod'],
        'vod/down'   => ['down', 'vod'],
        'manga/play' => ['manga_chapter', 'manga'],
    ];

    /** 分类页与筛选页的模块（v11 `type` 页型不分模块）。 */
    private const TYPE_MODULES = ['vod', 'art', 'manga', 'website'];

    /** 搜索模块（v11 `SearchService::MODULES` 里有的）。 */
    private const SEARCH_MODULES = ['vod', 'art', 'actor', 'website', 'topic', 'manga'];

    /** v10 筛选变量 => v11 `Type::show()` 查询键（同 `LegacyIndexLinkResolver::SHOW_FILTERS`）。 */
    private const SHOW_FILTERS = [
        'area'   => 'area', 'lang' => 'vod_lang', 'year' => 'year', 'state' => 'state', 'version' => 'version',
        'letter' => 'letter', 'class' => 'class', 'tag' => 'tag', 'level' => 'level',
    ];

    /** v11 分类页 `order` 的取值（同 `LegacyIndexLinkResolver::ORDER_VALUES`）。 */
    private const ORDER_VALUES = ['time', 'hits', 'hits_day', 'hits_week', 'hits_month', 'score'];

    /** v10 目标模块 => v11 频道首页（规则目标是 v11 没有的动作时 301 去这里）。 */
    private const CHANNEL = [
        'vod'     => '/vod', 'art' => '/art', 'manga' => '/manga', 'actor' => '/actor', 'role' => '/role', 'topic' => '/topic',
        'website' => '/website', 'gbook' => '/gbook', 'plot' => '/plot', 'map' => '/map', 'live' => '/live',
    ];

    /**
     * 单片 RSS：模块 => `id` 反解与判存在用的 `<type>`
     * （按 `<type>_id_mode`）。`plot`是影片。
     */
    private const RSS_MODULES = ['vod' => 'vod', 'art' => 'art', 'actor' => 'actor', 'role' => 'role', 'topic' => 'topic', 'website' => 'website', 'plot' => 'vod'];

    /** {@see dispatch()} 里 `match` 认的固定目标。 */
    private const FIXED_TARGETS = [
        'index/index', 'map/index', 'gbook/index', 'topic/index', 'actor/index', 'actor/show', 'role/index', 'role/show',
        'vod/plot', 'plot/detail', 'plot/plot', 'label/index',
    ];

    /**
     * 迁移报告用：v10 规则的目标在 v11 是否有同一个页面（同址 200、内容页现行地址或单片 RSS 页）。`false` 的目标访问时
     * 301 到频道首页。
     */
    public static function hasSamePage(string $target): bool
    {
        [$controller, $action] = explode('/', $target, 2) + [1 => ''];

        return isset(self::DETAIL[$target]) || ($action === 'rss' && isset(self::RSS_MODULES[$controller])) || isset(self::EPISODE[$target]) || in_array($target, self::FIXED_TARGETS, true)
                                            || (in_array($controller, self::TYPE_MODULES, true) && in_array($action, ['type', 'show'], true))
                                            || ($action === 'search' && in_array($controller, self::SEARCH_MODULES, true))
                                            || ($controller === 'rss' && in_array($action, ['index', 'baidu', 'google', 'so', 'sogou', 'bing', 'sm'], true));
    }

    public function __construct(
        private readonly ConfigService $configService,
        private readonly UrlRuleService $urlRuleService,
    ) {
    }

    /**
     * @param string $path `Route::miss()` 传来的 `$request->pathinfo()`（无前导 `/`，后缀原样保留）
     *
     * @return array{forward: string, args: array<string, int|string>, query: array<string, string>}|array{type: string, params: array<string, int|string>, query: array<string, string>}|array{fixed_path: string}|null
     */
    public function resolve(string $path): ?array
    {
        $legacy = $this->configService->get('legacy');
        // ：照 v10 `Init.php:118`（`url_route_on` = `rewrite.route_status`），开关关着时规则不参与识别（规则本身保留）。
        if (strlen($path) > LegacyRewriteRoute::MAX_PATH || !(bool) ($legacy['rewrite_route_status'] ?? false)) {
            return null;
        }

        foreach ((array) ($legacy['rewrite_routes'] ?? []) as $line) {
            $route = is_string($line) ? LegacyRewriteRoute::parse($line) : null;
            if ($route === null) {
                continue;
            }
            $vars = LegacyRewriteRoute::match($route, $path);
            if ($vars === null) {
                continue;
            }

            // 第一条命中的规则决定去向（v10 ThinkPHP 按声明顺序匹配）；目标对应的内容不存在时就是 404，不再试下一条。
            return $this->dispatch($route['target'], array_map(static fn (string $v): string => strip_tags(rawurldecode($v)), $vars));
        }

        return null;
    }

    /**
     * @param array<string, string> $vars
     *
     * @return array{forward: string, args: array<string, int|string>, query: array<string, string>}|array{type: string, params: array<string, int|string>, query: array<string, string>}|array{fixed_path: string}|null
     */
    private function dispatch(string $target, array $vars): ?array
    {
        [$controller, $action] = explode('/', $target, 2);
        $page                  = self::page($vars);

        if (isset(self::DETAIL[$target])) {
            [$type, $modeType] = self::DETAIL[$target];
            $id                = $this->contentId($modeType, $vars['id'] ?? '');
            if ($id === null) {
                return null;
            }
            if ($target === 'art/detail' && $page !== null) {
                return ['forward' => 'art_page', 'args' => ['id' => $id, 'page' => $page], 'query' => []];
            }

            return ['type' => $type, 'params' => ['id' => $id], 'query' => []];
        }

        if ($action === 'rss' && isset(self::RSS_MODULES[$controller])) {
            $type = self::RSS_MODULES[$controller];
            $id   = $this->contentId($type, $vars['id'] ?? '');

            return $id !== null && $this->urlRuleService->buildFromResolved($type, ['id' => $id]) !== null
                ? ['fixed_path' => '/' . $controller . '/rss/' . $id]
                : null;
        }

        if (isset(self::EPISODE[$target])) {
            [$type, $modeType] = self::EPISODE[$target];
            $id                = $this->contentId($modeType, $vars['id'] ?? '');
            $sid               = self::digits($vars['sid'] ?? '');
            $nid               = self::digits($vars['nid'] ?? '');
            if ($id === null || $sid === null || $nid === null) {
                return null;
            }

            return ['type' => $type, 'params' => ['id' => $id, 'sid' => $sid, 'nid' => $nid], 'query' => []];
        }

        if (in_array($controller, self::TYPE_MODULES, true) && in_array($action, ['type', 'show'], true)) {
            return $this->typePage($action, $vars, $page);
        }

        if ($action === 'search' && in_array($controller, self::SEARCH_MODULES, true)) {
            // ：排序与文章/网址的附加条件照 v10 保留（如 `artsearch/<wd>-<by>-<class>-<level>-<letter>-<order>-<page>-<tag>`），
            // 同 `LegacyIndexLinkResolver` 的换算；文章、网址搜索页不要求 wd（v10 列出全部），影片搜索页搜 vod+art+manga（module=all）。
            $query = [];
            foreach (LegacyIndexLinkResolver::SEARCH_PASS_THROUGH[$controller] ?? LegacyIndexLinkResolver::SEARCH_PASS_THROUGH['*'] as $v10Key => $v11Key) {
                if (trim($vars[$v10Key] ?? '') !== '') {
                    $query[$v11Key] = trim($vars[$v10Key]);
                }
            }
            $wd = trim($vars['wd'] ?? '');
            if ($wd === '' && $query === [] && !isset(LegacyIndexLinkResolver::SEARCH_PASS_THROUGH[$controller])) {
                return ['forward' => 'search_hub', 'args' => [], 'query' => []];
            }
            $query['module'] = $controller === 'vod' ? 'all' : $controller;
            if ($wd !== '') {
                $query['wd'] = $wd;
            }
            if ($page !== null) {
                $query['page'] = (string) $page;
            }
            ksort($query);

            return ['forward' => 'search', 'args' => [], 'query' => $query];
        }

        // ：`actorshow`（`actor/show`）落到第一个演员分类的筛选页；v10 `roleshow` 的变量 by/letter/level/order/page/rid
        // v11 `/role` 原样认（`RolePublicService::PAGE_QUERY_KEYS`）。
        return match ($target) {
            'index/index'                          => ['forward' => 'index', 'args' => [], 'query' => []],
            'map/index'                            => ['forward' => 'map', 'args' => [], 'query' => self::pageQuery($page)],
            'gbook/index'                          => ['forward' => 'gbook', 'args' => [], 'query' => self::pageQuery($page)],
            'topic/index'                          => ['forward' => 'topic', 'args' => [], 'query' => self::pageQuery($page)],
            'actor/index'                          => ['forward' => 'actor', 'args' => [], 'query' => self::pick($vars, ['letter', 'level']) + self::pageQuery($page)],
            'actor/show'                           => $this->actorShow($vars, $page),
            'role/index', 'role/show'              => ['forward' => 'role', 'args' => [], 'query' => self::pick($vars, ['by', 'letter', 'level', 'order', 'rid']) + self::pageQuery($page)],
            'vod/plot', 'plot/detail', 'plot/plot' => $this->plotPage($vars),
            // v11 的 `/label/rank` 是专用路由（`Label::rank`），其余文件名走 `Label::show`，与原生路由一致。
            'label/index' => isset($vars['file']) && preg_match('/^[A-Za-z0-9_-]{1,60}\z/', $vars['file']) === 1
                ? ['forward' => $vars['file'] === 'rank' ? 'label_rank' : 'label', 'args' => ['file' => $vars['file']], 'query' => []]
                : null,
            default => $controller === 'rss' && in_array($action, ['index', 'baidu', 'google', 'so', 'sogou', 'bing', 'sm'], true)
                ? ['forward' => 'rss', 'args' => ['variant' => $action], 'query' => []]
                : ['fixed_path' => self::CHANNEL[$controller] ?? '/'],
        };
    }

    /**
     * @param array<string, string> $vars
     *
     * @return array{forward: string, args: array<string, int|string>, query: array<string, string>}|array{type: string, params: array<string, int|string>, query: array<string, string>}|null
     */
    private function typePage(string $action, array $vars, ?int $page): ?array
    {
        $en = ($vars['id'] ?? '') === '' ? null : $this->urlRuleService->realTypeEnFromSegment($vars['id']);
        if ($en === null) {
            return null;
        }

        $query = [];
        foreach (self::SHOW_FILTERS as $v10Key => $v11Key) {
            if (($vars[$v10Key] ?? '') !== '') {
                $query[$v11Key] = $vars[$v10Key];
            }
        }
        if (isset($vars['by']) && in_array($vars['by'], self::ORDER_VALUES, true)) {
            $query['order'] = $vars['by'];
        }
        $query += self::pageQuery($page);
        ksort($query);

        if ($action === 'type' && $query === []) {
            // 分类页本身：v11 的主形态是现行 `url_rule.type`，非主形态 301 过去（已命中现行模板的请求到不了这里）。
            return ['type' => 'type', 'params' => ['en' => $en], 'query' => []];
        }

        return ['forward' => 'type', 'args' => ['en' => $en], 'query' => $query];
    }

    /**
     * ：v10 `actorshow/<area?>-<blood?>-<by?>-<letter?>-<level?>-<order?>-<page?>-<sex?>-<starsign?>` → `actor/show`（不带 id），
     * 即第一个启用的演员分类的筛选页（{@see LegacyIndexLinkResolver::defaultActorTypeEn()}）。同址转发到该分类页（`Type::show` 认全部演员筛选参数），
     * `by` → `order`、`order` → `sort`（同分类页换算）。没有演员分类时转发到全部演员 `/actor`。
     *
     * @param array<string, string> $vars
     *
     * @return array{forward: string, args: array<string, int|string>, query: array<string, string>}
     */
    private function actorShow(array $vars, ?int $page): array
    {
        $query = self::pick($vars, ['area', 'blood', 'letter', 'level', 'sex', 'starsign']);
        if (isset($vars['by']) && in_array($vars['by'], LegacyIndexLinkResolver::ORDER_VALUES, true)) {
            $query['order'] = $vars['by'];
        }
        if (isset($vars['order']) && in_array($vars['order'], ['asc', 'desc'], true)) {
            $query['sort'] = $vars['order'];
        }
        $query += self::pageQuery($page);
        ksort($query);

        $en = LegacyIndexLinkResolver::defaultActorTypeEn();

        return $en === null
            ? ['forward' => 'actor', 'args' => [], 'query' => $query]
            : ['forward' => 'type', 'args' => ['en' => $en], 'query' => $query];
    }

    /**
     * @param array<string, string> $vars
     *
     * @return array{forward: string, args: array<string, int|string>, query: array<string, string>}|null
     */
    private function plotPage(array $vars): ?array
    {
        $id = $this->contentId('vod', $vars['id'] ?? '');

        return $id === null ? null : ['forward' => 'plot', 'args' => ['id' => $id], 'query' => []];
    }

    private function contentId(string $modeType, string $raw): ?int
    {
        return $raw === '' ? null : $this->urlRuleService->reverseContentId($modeType, $raw);
    }

    /** @param array<string, string> $vars */
    private static function page(array $vars): ?int
    {
        $page = self::digits($vars['page'] ?? '');

        return $page !== null && $page >= 2 ? $page : null;
    }

    /** @return array<string, string> */
    private static function pageQuery(?int $page): array
    {
        return $page === null ? [] : ['page' => (string) $page];
    }

    /**
     * @param array<string, string> $vars
     * @param list<string>          $keys
     *
     * @return array<string, string>
     */
    private static function pick(array $vars, array $keys): array
    {
        return array_filter(array_intersect_key($vars, array_flip($keys)), static fn (string $v): bool => $v !== '');
    }

    /** 十进制非负整数（拒绝空串、非数字、前导零）。 */
    private static function digits(string $raw): ?int
    {
        if ($raw === '' || !ctype_digit($raw) || (strlen($raw) > 1 && $raw[0] === '0')) {
            return null;
        }

        return (int) $raw;
    }
}
