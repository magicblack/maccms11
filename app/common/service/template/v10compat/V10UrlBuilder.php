<?php

declare(strict_types=1);

namespace app\common\service\template\v10compat;

use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\seo\LegacyLinkFormService;

/**
 * v10 模板里的地址函数（`mac_url()`、`url()`、`mac_url_type()`、`mac_url_<kind>_detail()` …，maccms10 `application/common.php`）
 * 在 v11 的落点。
 *
 * - 内容详情、播放/下载、分类页：经 {@see LegacyApiSupport::contentLink()}/`episodeLink()`/`typeLink()` 由 v11 当前 `url_rule`
 *   生成（与 v11 原生页面、站点地图同一份地址）；
 * - v11 有同名页面的「控制器/动作」（首页、留言、专题首页、会员中心各页 …）给 v11 路径，其余参数拼查询串；
 * - 搜索：`/search?module=<模块>&…`，v10 的 `actor`/`director`/`tag` 等参数原样带上（转换后的搜索页模板用 `v10_list()` 读它们）；
 * - 分类页筛选参数按 v11 分类页认的键名带上（`lang` → `vod_lang`、`by` → `order`，同 `LegacyIndexLinkResolver`）；
 * - v11 没有对应页面的（`ajax/*`、`user/ajax_*` 等 v10 动态接口）给 v10 出厂动态地址 `/index.php/<控制器>/<动作>/<键>/<值>.html`。
 *
 * ：站点在 v10 开了静态生成或自定义伪静态时，先按 v10 形态生成（{@see LegacyLinkFormService}）——开了静态的页型给静态
 * 路径（含分页 `PAGELINK`），伪静态开关打开时列表、分类分页、筛选、搜索等按规则反向生成；两者都不适用时才落到上面的 v11 地址。
 */
final class V10UrlBuilder
{
    /** v10 「控制器/动作」 => v11 路径。 */
    private const FIXED = [
        'index/index'      => '/',
        'gbook/index'      => '/gbook',
        'topic/index'      => '/topic',
        'actor/index'      => '/actor',
        'role/index'       => '/role',
        'website/index'    => '/website',
        'art/index'        => '/art',
        'manga/index'      => '/manga',
        'vod/index'        => '/vod',
        'live/index'       => '/live',
        'live/show'        => '/live',
        'map/index'        => '/map',
        'plot/index'       => '/plot',
        'plot/search'      => '/plot/search',
        'rss/index'        => '/rss',
        'label/rank'       => '/label/rank',
        'vod/last'         => '/vod/last',
        'search/index'     => '/search',
        'ai_chat/index'    => '/ai-chat',
        'user/index'       => '/user/index',
        'user/login'       => '/user/login',
        'user/ajax_login'  => '/user/ajax_login',
        'user/reg'         => '/user/reg',
        'user/logout'      => '/user/logout',
        'user/findpass'    => '/user/findpass',
        'user/info'        => '/user/info',
        'user/favs'        => '/user/favs',
        'user/plays'       => '/user/plays',
        'user/downs'       => '/user/downs',
        'user/checkin'     => '/user/checkin',
        'user/notify'      => '/user/notify',
        'user/dynamics'    => '/user/dynamics',
        'user/popedom'     => '/user/popedom',
        'user/benefits'    => '/user/benefits',
        'user/upgrade'     => '/user/upgrade',
        'user/buy'         => '/user/buy',
        'user/pay'         => '/user/pay',
        'user/mall'        => '/user/mall',
        'user/mall_orders' => '/user/mall-orders',
        'user/orders'      => '/user/orders',
        'user/order_info'  => '/user/order-info',
        'user/cash'        => '/user/cash',
        'user/cards'       => '/user/cards',
        'user/comment'     => '/user/comment',
        'user/gbook'       => '/user/gbook',
        'user/invite'      => '/user/invite',
        'user/reward'      => '/user/reward',
        'user/bind'        => '/user/bind',
        'user/unbind'      => '/user/unbind',
    ];

    /** 详情页型（`mac_url('<kind>/detail', [], $info)`）。 */
    private const DETAIL = ['vod', 'art', 'manga', 'actor', 'role', 'topic', 'website', 'live'];

    /** 分类 `mid` => v10 控制器（`V10PageContextMaps::TYPE_DIR`）。 */
    private const TYPE_MODULE = [1 => 'vod', 2 => 'art', 8 => 'actor', 11 => 'website', 12 => 'manga'];

    /** v10 分类筛选参数 => v11 分类页查询键（`LegacyIndexLinkResolver::SHOW_FILTERS`）。 */
    private const TYPE_FILTERS = ['area' => 'area', 'lang' => 'vod_lang', 'year' => 'year', 'state' => 'state', 'version' => 'version', 'letter' => 'letter', 'class' => 'class', 'tag' => 'tag', 'level' => 'level'];

    public function __construct(
        private readonly LegacyApiSupport $support,
        private readonly LegacyLinkFormService $linkForm,
    ) {
    }

    /**
     * v10 `mac_url($model, $param, $info)`：空值参数去掉，`page` 为 1 时不出现。
     *
     * @param array<string, mixed> $param
     * @param array<string, mixed> $info
     */
    public function model(string $model, array $param = [], array $info = []): string
    {
        $model = strtolower(trim(str_replace('.html', '', $model), '/'));
        if (!str_contains($model, '/')) {
            $model .= '/index';
        }
        [$controller, $action] = explode('/', $model, 2);
        $param                 = self::clean($param);

        $legacy = $this->linkForm->staticLink($model, $param, $info);
        if ($legacy !== null) {
            return $legacy;
        }
        // 详情、播放、分类页的 v11 地址本来就按 url_rule（伪静态开关打开时已派生成 v10 形态），其余按规则反向生成。
        if ($info === [] && !in_array($action, ['detail', 'play', 'down'], true)) {
            $legacy = $this->linkForm->routeLink($model, $param);
            if ($legacy !== null) {
                return $legacy;
            }
        }

        if ($action === 'detail' && in_array($controller, self::DETAIL, true) && $info !== []) {
            return $this->detail($controller, $info);
        }
        if (in_array($action, ['play', 'down'], true) && $controller === 'vod' && $info !== []) {
            return $this->episode($action, $info, (int) ($param['sid'] ?? 1), (int) ($param['nid'] ?? 1));
        }
        if ($action === 'play' && $controller === 'manga' && $info !== []) {
            return $this->episode('manga_chapter', $info, (int) ($param['sid'] ?? 1), (int) ($param['nid'] ?? 1));
        }
        if ($controller === 'art' && $action === 'read') {
            $id = (int) ($param['id'] ?? $info['art_id'] ?? 0);
            if ($id < 1) {
                return '';
            }

            return $this->support->artReadLink($id, (int) ($param['page'] ?? 1));
        }
        if (in_array($action, ['type', 'show'], true) && $info !== []) {
            return $this->type($info, $param, $action);
        }
        if ($action === 'search' && $controller !== 'plot') {
            $query = ['module' => $controller] + $param;

            return '/search?' . http_build_query($query);
        }
        if ($controller === 'label' && $action !== 'rank' && preg_match('/\A[A-Za-z0-9_-]{1,60}\z/', $action) === 1) {
            return '/label/' . $action . self::query($param);
        }
        if ($controller === 'plot' && $action === 'detail' && $info !== []) {
            return '/plot/' . (int) ($info['vod_id'] ?? 0) . self::query($param);
        }
        // ：影片的分集剧情页与角色页（v11 `plot/:id`、`vod/role/:id`）
        if ($controller === 'vod' && $action === 'plot' && $info !== []) {
            return '/plot/' . (int) ($info['vod_id'] ?? 0) . self::query($param);
        }
        if ($controller === 'vod' && $action === 'role' && $info !== []) {
            return '/vod/role/' . (int) ($info['vod_id'] ?? 0) . self::query($param);
        }
        if (isset(self::FIXED[$model])) {
            return self::FIXED[$model] . self::query($param);
        }

        $path = '/index.php/' . $controller . '/' . $action;
        foreach ($param as $k => $v) {
            $path .= '/' . rawurlencode((string) $k) . '/' . rawurlencode((string) $v);
        }

        return $path . '.html';
    }

    /**
     * v10 `mac_url_type($info, $param, $flag)`。
     *
     * @param array<string, mixed> $typeRow
     * @param array<string, mixed> $param
     */
    public function type(array $typeRow, array $param = [], string $flag = 'type'): string
    {
        $module = self::TYPE_MODULE[(int) ($typeRow['type_mid'] ?? 1)] ?? 'vod';
        $clean  = self::clean($param);
        $model  = $module . '/' . ($flag === 'show' ? 'show' : 'type');
        if ($flag !== 'show') {
            $legacy = $this->linkForm->staticLink($model, $clean, $typeRow);
            if ($legacy !== null) {
                return $legacy;
            }
        }
        $typeId = $this->linkForm->typeIdValue($typeRow);
        if ($typeId !== '') {
            $legacy = $this->linkForm->routeLink($model, ['id' => $typeId] + $clean);
            if ($legacy !== null) {
                return $legacy;
            }
        }

        $base = $this->support->typeLink($typeRow);
        if ($base === '') {
            return '';
        }
        $query = [];
        foreach (self::clean($param) as $k => $v) {
            if ($k === 'id') {
                continue;
            }
            if (isset(self::TYPE_FILTERS[$k])) {
                $query[self::TYPE_FILTERS[$k]] = $v;
            } elseif ($k === 'by') {
                $query['order'] = $v;
            } elseif ($k === 'page') {
                $query['page'] = $v;
            } elseif ($k !== 'order') {
                $query[(string) $k] = $v;
            }
        }

        // v11 分类页与筛选页是同一个页面（`$flag` 的 type/show 之分体现在渲染哪个模板，见 V10PageContext）。
        return $base . self::query($query);
    }

    /**
     * @param array<string, mixed> $info v10 形状行
     */
    public function detail(string $kind, array $info): string
    {
        $legacy = $this->linkForm->staticLink($kind . '/detail', [], $info);
        if ($legacy !== null) {
            return $legacy;
        }
        $id = (int) ($info[$kind . '_id'] ?? 0);

        return $this->support->contentLink($kind, $id, (string) ($info[$kind . '_en'] ?? ''), (int) ($info['type_id'] ?? 0));
    }

    /**
     * 开了静态生成的页型的第 `$page` 页（v10 `path + page_sp + N`）；该页型没开静态时 `null`。
     *
     * @param array<string, mixed> $info v10 形状行
     */
    public function staticPage(string $model, int $page, array $info): ?string
    {
        return $this->linkForm->staticLink($model, ['page' => (string) $page], $info);
    }

    /**
     * @param array<string, mixed> $info
     */
    public function episode(string $pageType, array $info, int $sid, int $nid): string
    {
        $kind   = $pageType === 'manga_chapter' ? 'manga' : 'vod';
        $legacy = $this->linkForm->staticLink($pageType === 'manga_chapter' ? 'manga/play' : 'vod/' . $pageType, ['sid' => (string) $sid, 'nid' => (string) $nid], $info);
        if ($legacy !== null) {
            return $legacy;
        }

        return $this->support->episodeLink($pageType, (int) ($info[$kind . '_id'] ?? 0), (string) ($info[$kind . '_en'] ?? ''), (int) ($info['type_id'] ?? 0), max(1, $sid), max(1, $nid));
    }

    /**
     * ThinkPHP `url($url, $vars)`：`$vars` 可以是数组或 `a=1&b=2` 字符串。
     */
    public function think(string $url, mixed $vars = []): string
    {
        if (is_string($vars)) {
            parse_str($vars, $parsed);
            $vars = $parsed;
        }

        return $this->model($url, is_array($vars) ? $vars : []);
    }

    /**
     * @param array<string, mixed> $param
     *
     * @return array<string, string>
     */
    private static function clean(array $param): array
    {
        $out = [];
        foreach ($param as $k => $v) {
            if (!is_scalar($v) || empty($v)) {
                continue;
            }
            if ($k === 'page' && (string) $v === '1') {
                continue;
            }
            $out[(string) $k] = (string) $v;
        }
        ksort($out);

        return $out;
    }

    /**
     * @param array<string, mixed> $param
     */
    private static function query(array $param): string
    {
        if ($param === []) {
            return '';
        }

        return '?' . http_build_query($param);
    }
}
