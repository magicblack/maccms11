<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\exception\ApiException;
use app\common\service\captcha\CaptchaService;
use app\common\service\captcha\LegacyCaptchaSession;
use app\common\service\ConfigService;
use app\common\service\SearchService;
use app\common\service\security\AntiScrapeService;
use app\common\service\ThemeDisplayConfigService;
use app\common\service\tools\QrCodeService;
use app\common\service\TypeVisibilityService;
use app\common\util\CacheKey;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 前台 `index.php/ajax/*`、`qrcode/index`、`verify/check` 旧地址。地址由
 * `LegacyIndexLinkResolver::resolveIndexAjax()` 认领、`UrlRuleDispatch` 兜底链转来；参数是查询串与路径参数的合并（路径优先，
 * 同 v10 `mac_param_url()`）。逐个照 v10 `application/index/controller/{Ajax,Qrcode,Verify}.php`，响应形状照 v10：
 *
 * - `ajax/data`（`Ajax.php:28-92`）：防采集——页码只认 1..20、每页只认 10/20/30；
 * - `ajax/suggest`（`:94-183`）：单模块联想，开关、最少字数、(IP, 访客) 限流、结果缓存、`suggest_order`；
 * - `ajax/search_hot`（`:186-216`）：搜索日志热词 + 站长手工热词；
 * - `ajax/search_history`（`:219-231`）：会员搜索历史，按关键词去重；
 * - `ajax/search_history_clear`（`:236-247`，）：清空会员搜索历史；
 * - `ajax/ai_chat`（`:960-1110`，）：见 {@see LegacyIndexAiChatService}；
 * - `ajax/guess_manga|guess_art`（`:590-682`）：按总点击降序，前 min(5, 总页数) 页里随机一页，服务端排除当前 id；
 * - `ajax/home_hot_tab`（`:685-929`）：首页热门 tab 的图列表 + 文字列表 + 收藏态；
 * - `qrcode/index`（`Qrcode.php:14-24`）、`verify/check`（`Verify.php:21-31`）；
 * - `ajax/{hits,referer,digg,score,pwd,desktop}`：见 {@see LegacyIndexInteractionService}。
 *
 * 参数是查询串、表单（POST 由 `app\web\middleware\LegacyIndexAjaxPost` 转来）与路径参数的合并，路径参数优先。
 *
 * 防爬限频：`suggest`/`data`/`search_hot`/`search_history`
 * 在分发前经 {@see AntiScrapeService::indexAjaxRetryAfter()} 计数，超限照 v10 `denyIndex()` 输出 429。
 *
 * `verify/index` 取图由  的 `app\web\controller\Verify` 提供；`verify/check` 按同一会话 Cookie
 * （{@see LegacyCaptchaSession}）取回验证码 id 校验（v10 存 Session；v11 无状态，架构强制）。
 */
final class LegacyIndexAjaxService
{
    /** v10 `ajax/data`、`ajax/suggest` 认的模块：mid => 表。 */
    private const DATA_MIDS = [1 => 'vod', 2 => 'art', 3 => 'topic', 8 => 'actor', 9 => 'role', 11 => 'website'];

    /** v10 `ajax/data` 每页条数白名单与页码上限（`Ajax.php:36-42`）。 */
    public const DATA_LIMITS = [10, 20, 30];

    public const DATA_MAX_PAGE = 20;

    /** v10 `ajax/data` 去掉的影片播放/下载列（`Ajax.php:62-63`）。 */
    private const VOD_URL_COLUMNS = ['vod_play_from', 'vod_play_server', 'vod_play_note', 'vod_play_url', 'vod_down_from', 'vod_down_server', 'vod_down_note', 'vod_down_url'];

    public function __construct(
        private readonly LegacyApiSupport $support,
        private readonly LegacyContentRows $contentRows,
        private readonly SearchService $searchService,
        private readonly ConfigService $configService,
        private readonly ThemeDisplayConfigService $themeDisplay,
        private readonly CacheKey $cacheKey,
        private readonly QrCodeService $qrCodeService,
        private readonly CaptchaService $captchaService,
        private readonly LegacyCaptchaSession $captchaSession,
        private readonly LegacyIndexInteractionService $interaction,
        private readonly AntiScrapeService $antiScrape,
        private readonly LegacyIndexAiChatService $aiChat,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
    }

    /**
     * @param array<string, string> $pathParams 路径参数（`/mid/1/page/2`）
     */
    public function handle(string $controller, string $action, Request $request, array $pathParams): Response
    {
        if ($controller === 'ajax') {
            $retryAfter = $this->antiScrape->indexAjaxRetryAfter(ClientIp::resolve($request), $action);
            if ($retryAfter !== null) {
                return self::rateLimited($retryAfter);
            }
        }

        /** @var array<string, mixed> $params */
        $params = array_merge((array) $request->get(), (array) $request->post(), $pathParams);

        return match ($controller . '/' . $action) {
            'ajax/hits'                 => $this->interaction->hits($params),
            'ajax/referer'              => $this->interaction->referer($params, $request),
            'ajax/digg'                 => $this->interaction->digg($params, $request),
            'ajax/score'                => $this->interaction->score($params, $request),
            'ajax/pwd'                  => $this->interaction->pwd($params, $request),
            'ajax/desktop'              => $this->interaction->desktop($params),
            'ajax/data'                 => $this->data($params),
            'ajax/suggest'              => $this->suggest($params, $request),
            'ajax/search_hot'           => $this->searchHot($params),
            'ajax/search_history'       => $this->searchHistory($params, $request),
            'ajax/search_history_clear' => $this->searchHistoryClear($request),
            'ajax/ai_chat'              => $this->aiChat->chat($params, $request),
            'ajax/guess_manga'          => $this->guess('manga', $params),
            'ajax/guess_art'            => $this->guess('art', $params),
            'ajax/home_hot_tab'         => $this->homeHotTab($params, $request),
            'qrcode/index'              => $this->qrcode($params),
            default                     => $this->verifyCheck($params, $request),
        };
    }

    /** @param array<string, mixed> $params */
    private function data(array $params): Response
    {
        // v10 `in_array($mid, ['1','2',…])` 是宽松比较：数字串都认，`abc`/空串不认。
        $mid = is_numeric(self::str($params, 'mid')) ? (int) self::str($params, 'mid') : 0;
        if (!isset(self::DATA_MIDS[$mid])) {
            return LegacyApiEnvelope::raw(['code' => 1001, 'msg' => LegacyLang::t('param_err')]);
        }
        $kind  = self::DATA_MIDS[$mid];
        $limit = is_numeric(self::str($params, 'limit')) ? (int) self::str($params, 'limit') : 0;
        if (!in_array($limit, self::DATA_LIMITS, true)) {
            $limit = 10;
        }
        $page = (int) self::str($params, 'page');
        if ($page < 1 || $page > self::DATA_MAX_PAGE) {
            $page = 1;
        }

        // ：禁用分类（含父分类禁用的子分类）下的内容不出现（同 #1700）。
        $query = $this->typeVisibility->excludeDisabledFor($kind, Db::name($kind)->where('status', 1)->whereNull('recycled_at'));
        $tid   = (int) self::str($params, 'tid');
        if ($tid > 0 && in_array($mid, [1, 2], true)) {
            $ids = $this->support->typeFilterIds($tid);
            $query->where(static function ($q) use ($ids): void {
                $q->whereIn('type_id', $ids)->whereOr('type_id_1', 'in', $ids);
            });
        }
        $total = (clone $query)->count();
        $rows  = $query->order('updated_at', 'desc')->order('id', 'desc')->page($page, $limit)->select()->toArray();

        $fields = array_values(array_diff(LegacyContentRows::allColumns($kind), [$kind . '_time_hits', $kind . '_time_make'], self::VOD_URL_COLUMNS));
        $list   = $this->contentRows->rows($kind, $rows, $fields);
        foreach ($list as &$v) {
            $v[$kind . '_time']      = date('Y-m-d H:i:s', (int) ($v[$kind . '_time'] ?? 0));
            $v[$kind . '_time_add']  = date('Y-m-d H:i:s', (int) ($v[$kind . '_time_add'] ?? 0));
            $v['detail_link']        = $this->support->contentLink($kind, (int) $v[$kind . '_id'], (string) ($v[$kind . '_en'] ?? ''), (int) ($v['type_id'] ?? 0));
            $v[$kind . '_pic']       = LegacyApiSupport::imageUrl($v[$kind . '_pic'] ?? '');
            $v[$kind . '_pic_thumb'] = LegacyApiSupport::imageUrl($v[$kind . '_pic_thumb'] ?? '');
            $v[$kind . '_pic_slide'] = LegacyApiSupport::imageUrl($v[$kind . '_pic_slide'] ?? '');
        }
        unset($v);

        return LegacyApiEnvelope::raw([
            'code' => 1, 'msg' => LegacyLang::t('data_list'), 'page' => $page, 'pagecount' => (int) ceil($total / $limit), 'limit' => $limit, 'total' => $total, 'list' => $list,
        ]);
    }

    /** @param array<string, mixed> $params */
    private function suggest(array $params, Request $request): Response
    {
        if (!(bool) $this->configService->get('search')['enabled']) {
            return LegacyApiEnvelope::raw(['code' => 999, 'msg' => LegacyLang::t('suggest_close')]);
        }
        $mid = is_numeric(self::str($params, 'mid')) ? (int) self::str($params, 'mid') : 0;
        $wd  = mb_substr(LegacyApiSupport::filterXss(trim(urldecode(self::str($params, 'wd')))), 0, 64);
        if ($wd === '' || !isset(self::DATA_MIDS[$mid])) {
            return LegacyApiEnvelope::raw(['code' => 1001, 'msg' => LegacyLang::t('param_err')]);
        }
        $kind  = self::DATA_MIDS[$mid];
        $limit = (int) self::str($params, 'limit');
        $limit = $limit < 1 ? 20 : min(50, $limit);
        $url   = LegacySuggest::searchUrl('mac_wd', $kind);
        $empty = ['code' => 1, 'msg' => LegacyLang::t('data_list'), 'page' => 1, 'pagecount' => 0, 'limit' => $limit, 'total' => 0, 'list' => [], 'url' => $url];

        $config = $this->configService->get('search');
        if (mb_strlen($wd) < max(1, (int) ($config['suggest_min_chars'] ?? 2))) {
            return LegacyApiEnvelope::raw($empty);
        }
        $userId    = $this->support->currentUserId($request);
        $agent     = $request->header('user-agent');
        $visitorId = md5(($userId > 0 ? 'u:' . $userId : 'guest') . '|' . (is_string($agent) ? $agent : ''));
        if (!$this->searchService->consumeSuggestQuota(ClientIp::resolve($request), $visitorId)) {
            return LegacyApiEnvelope::raw($empty);
        }

        $key = $this->cacheKey->make('search', 'legacy', 'ajax_suggest:' . md5($kind . '|' . mb_strtolower($wd) . '|' . $limit . '|' . (string) ($config['suggest_order'] ?? 'popular')));
        /** @var array<string, mixed>|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached === null) {
            $ids  = $this->searchService->suggestIds($kind, $wd, $limit);
            $rows = $ids === [] ? [] : Db::name($kind)->whereIn('id', $ids)->where('status', 1)->whereNull('recycled_at')->column('id,name,en,pic', 'id');
            $list = [];
            foreach ($ids as $id) {
                if (isset($rows[$id])) {
                    $list[] = ['id' => $id, 'name' => (string) $rows[$id]['name'], 'en' => (string) $rows[$id]['en'], 'pic' => LegacyApiSupport::imageUrl($rows[$id]['pic'])];
                }
            }
            $n      = count($list);
            $cached = ['code' => 1, 'msg' => LegacyLang::t('data_list'), 'page' => 1, 'pagecount' => $n > 0 ? (int) ceil($n / $limit) : 0, 'limit' => $limit, 'total' => $n, 'list' => $list];
            $this->cacheKey->put($key, $cached, max(30, (int) ($config['suggest_cache_sec'] ?? 180)));
        }
        $cached['url'] = $url;

        return LegacyApiEnvelope::raw($cached);
    }

    /** @param array<string, mixed> $params */
    private function searchHistory(array $params, Request $request): Response
    {
        if (!(bool) $this->configService->get('search')['enabled']) {
            return LegacyApiEnvelope::raw(['code' => 999, 'msg' => LegacyLang::t('suggest_close')]);
        }
        $userId = $this->support->currentUserId($request);
        if ($userId <= 0) {
            return LegacyApiEnvelope::raw(['code' => 1001, 'msg' => 'not logged in', 'list' => []]);
        }
        $limit = array_key_exists('limit', $params) ? (int) self::str($params, 'limit') : 15;
        $list  = array_map(
            static fn (array $row): array => ['word' => $row['keyword'], 'time' => LegacyContentRows::unixTs($row['created_at'])],
            $this->searchService->userHistory($userId, $limit),
        );

        return LegacyApiEnvelope::raw(['code' => 1, 'list' => $list]);
    }

    /**
     * v10 `Ajax::search_history_clear()`（`:236-247`）+ `SearchService::clearUserHistory()`（`common/util/SearchService.php:135-147`）：
     * 搜索关 999、游客 1001；关键词日志关（v10 `isQueryLogEnabled()` 为假）或删除失败 1002 `clear failed`；成功 1，`msg` 是 v10
     * `lang('ok')`——语言包没有这个键，原样输出 `ok`。
     */
    private function searchHistoryClear(Request $request): Response
    {
        if (!(bool) $this->configService->get('search')['enabled']) {
            return LegacyApiEnvelope::raw(['code' => 999, 'msg' => LegacyLang::t('suggest_close')]);
        }
        $userId = $this->support->currentUserId($request);
        if ($userId <= 0) {
            return LegacyApiEnvelope::raw(['code' => 1001, 'msg' => 'not logged in']);
        }
        if (!$this->searchService->isQueryLogEnabled()) {
            return LegacyApiEnvelope::raw(['code' => 1002, 'msg' => 'clear failed']);
        }
        try {
            $this->searchService->clearUserHistory($userId);
        } catch (\Throwable) {
            return LegacyApiEnvelope::raw(['code' => 1002, 'msg' => 'clear failed']);
        }

        return LegacyApiEnvelope::raw(['code' => 1, 'msg' => 'ok']);
    }

    /** v10 `AntiScrape::denyIndex()`（`:175-187`）：429 + `Retry-After`，体 `{code:100429,msg,data:{retry_after}}`，文案 zh-cn `anti_scrape/rate_limited`。 */
    private static function rateLimited(int $retryAfter): Response
    {
        return LegacyApiEnvelope::raw(['code' => 100429, 'msg' => LegacyLang::t('anti_scrape/rate_limited', $retryAfter), 'data' => ['retry_after' => $retryAfter]])
            ->code(429)->header(['Retry-After' => (string) $retryAfter]);
    }

    /**
     * v10 `Ajax::search_hot()`（`:186-216`）：`limit` 钳到 1..50、`days` 钳到 1..365；`hot` 为搜索日志聚合，`config_hot` 为站长手工热词
     * （`legacy.search_hot`），`count` 恒 0。聚合缓存在 `SearchService::hotWords()` 内（同原生 `GET /api/search/hot`）。
     *
     * @param array<string, mixed> $params
     */
    private function searchHot(array $params): Response
    {
        if (!(bool) $this->configService->get('search')['enabled']) {
            return LegacyApiEnvelope::raw(['code' => 999, 'msg' => LegacyLang::t('suggest_close')]);
        }
        $limit = max(1, min(50, array_key_exists('limit', $params) ? (int) self::str($params, 'limit') : 15));
        $days  = max(1, min(365, array_key_exists('days', $params) ? (int) self::str($params, 'days') : 30));
        $hot   = array_map(static fn (array $row): array => ['word' => $row['keyword'], 'count' => $row['count']], $this->searchService->hotWords($limit, $days));
        $conf  = array_map(static fn (string $word): array => ['word' => $word, 'count' => 0], $this->searchService->configHotWords());

        return LegacyApiEnvelope::raw(['code' => 1, 'data' => ['hot' => $hot, 'config_hot' => $conf]]);
    }

    /** @param array<string, mixed> $params */
    private function guess(string $kind, array $params): Response
    {
        $id  = (int) self::str($params, 'id');
        $tid = (int) self::str($params, 'tid');
        $num = (int) self::str($params, 'num', '9');
        if ($num < 1 || $num > 20) {
            $num = 9;
        }

        // ：禁用分类（含父分类禁用的子分类）下的内容不出现（同 #1700）。
        $query = $this->typeVisibility->excludeDisabledFor($kind, Db::name($kind)->where('status', 1)->whereNull('recycled_at'));
        if ($id > 0) {
            $query->where('id', '<>', $id);
        }
        if ($tid > 0) {
            $query->where('type_id', $tid);
        }
        $pagecount = max(1, (int) ceil((clone $query)->count() / $num));
        $page      = random_int(1, min(5, $pagecount));
        $rows      = $query->order('hits', 'desc')->order('id', 'desc')->page($page, $num)->field($kind === 'art' ? ['id', 'name', 'en', 'pic', 'type_id', 'content'] : ['id', 'name', 'en', 'pic', 'type_id'])->select()->toArray();

        $counts = [];
        if ($kind === 'manga' && $rows !== []) {
            /** @var \think\db\Query $chapters */
            $chapters = Db::name('manga_chapter');
            $counts   = $chapters->whereIn('manga_id', array_column($rows, 'id'))->group('manga_id')->column('COUNT(*)', 'manga_id');
        }

        $list = [];
        foreach ($rows as $row) {
            $rid  = (int) $row['id'];
            $item = [
                $kind . '_id'   => $rid,
                $kind . '_name' => (string) $row['name'],
                $kind . '_pic'  => LegacyApiSupport::imageUrl($row['pic']),
                'link'          => $this->support->contentLink($kind, $rid, (string) $row['en'], (int) $row['type_id']),
            ];
            if ($kind === 'manga') {
                $item['ep_count'] = (int) ($counts[$rid] ?? 0);
            } else {
                $content            = (string) ($row['content'] ?? '');
                $item['page_total'] = $content === '' ? 0 : count(explode('$$$', $content));
            }
            $list[] = $item;
        }

        return LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('data_list'), 'list' => $list]);
    }

    /** @param array<string, mixed> $params */
    private function homeHotTab(array $params, Request $request): Response
    {
        $tab = (int) self::str($params, 'tab');
        if ($tab <= 0) {
            $tab = (int) self::str($params, 'id');
        }
        if ($tab < 2 || $tab > 7) {
            return LegacyApiEnvelope::raw(['code' => 1001, 'msg' => LegacyLang::t('param_err')]);
        }

        $theme = $this->themeDisplay->getPublic();
        if ($tab <= 5) {
            $tabs   = is_array($theme['hotvod']['tabs'] ?? null) ? array_values($theme['hotvod']['tabs']) : [];
            $typeId = (int) ($tabs[$tab - 2]['id'] ?? 0);
            $data   = $this->hotVod($tab, $typeId, $this->support->currentUserId($request));
        } else {
            $kind = $tab === 6 ? 'manga' : 'art';
            $data = $this->hotOther($tab, $kind, is_array($theme[$kind] ?? null) ? $theme[$kind] : []);
        }

        return LegacyApiEnvelope::raw(['code' => 1, 'msg' => 'ok', 'data' => $data]);
    }

    /** @return array<string, mixed> */
    private function hotVod(int $tab, int $typeId, int $userId): array
    {
        $out = ['tab' => $tab, 'content_type' => 'vod', 'append_remarks' => $tab === 2 ? 1 : 0, 'img_list' => [], 'txt_list' => []];
        if ($typeId <= 0) {
            return $out;
        }
        $ids  = $this->support->typeFilterIds($typeId);
        $base = $this->typeVisibility->excludeDisabled(Db::name('vod')->where('status', 1)->whereNull('recycled_at'))->where(static function ($q) use ($ids): void {
            $q->whereIn('type_id', $ids)->whereOr('type_id_1', 'in', $ids);
        })->order('hits_month', 'desc')->order('id', 'desc');
        $img = (clone $base)->limit(0, 6)->select()->toArray();
        $txt = (clone $base)->limit(6, 12)->select()->toArray();

        $imgV10 = $this->contentRows->rows('vod', $img, ['vod_id', 'vod_name', 'vod_sub', 'vod_en', 'vod_pic', 'type_id', 'vod_points_play', 'vod_class', 'vod_area', 'vod_year', 'vod_lang', 'vod_version', 'vod_state', 'vod_actor', 'vod_isend']);
        foreach ($imgV10 as $v) {
            $vodId             = (int) $v['vod_id'];
            $parts             = preg_split('/[\s,，\/|]+/u', (string) $v['vod_class'], -1, PREG_SPLIT_NO_EMPTY);
            $fav               = $this->support->favState($userId, 1, $vodId);
            $out['img_list'][] = [
                'name'                  => (string) $v['vod_name'],
                'pic'                   => LegacyApiSupport::imageUrl($v['vod_pic']),
                'link'                  => $this->support->contentLink('vod', $vodId, (string) $v['vod_en'], (int) $v['type_id']),
                'sub'                   => (string) $v['vod_sub'],
                'id'                    => $vodId,
                'points_play'           => (string) $v['vod_points_play'],
                'vod_class'             => (string) $v['vod_class'],
                'vod_area'              => (string) $v['vod_area'],
                'vod_year'              => (string) $v['vod_year'],
                'vod_lang'              => (string) $v['vod_lang'],
                'vod_version'           => (string) $v['vod_version'],
                'vod_state'             => (string) $v['vod_state'],
                'vod_actor'             => (string) $v['vod_actor'],
                'vod_isend'             => (int) $v['vod_isend'],
                'type_is_vip_exclusive' => $this->support->isVipExclusive((int) $v['type_id']),
                'class_badge'           => is_array($parts) && $parts !== [] ? trim((string) $parts[0]) : '',
                'is_fav'                => $fav['is_fav'],
                'fav_uid'               => $fav['fav_ulog_id'],
            ];
        }
        foreach ($txt as $row) {
            $ts                = LegacyContentRows::unixTs($row['updated_at']);
            $out['txt_list'][] = [
                'id'      => (int) $row['id'],
                'name'    => (string) $row['name'],
                'link'    => $this->support->contentLink('vod', (int) $row['id'], (string) $row['en'], (int) $row['type_id']),
                'time_md' => $ts > 0 ? LegacyApiSupport::monthDay($ts) : '',
                'remarks' => (string) $row['remarks'],
            ];
        }

        return $out;
    }

    /**
     * v10 `buildMangaHotTabData()`/`buildArtHotTabData()`：`hbtn` 关闭时空列表；图 `hnum`（12 或 6）条、文字从第 `hnum` 条起取 `hnum*2` 条。
     * 漫画按 `hits_month`、文章按更新时间。
     *
     * @param array<string, mixed> $cfg
     *
     * @return array<string, mixed>
     */
    private function hotOther(int $tab, string $kind, array $cfg): array
    {
        $out = ['tab' => $tab, 'content_type' => $kind, 'img_list' => [], 'txt_list' => []];
        if (($cfg['hbtn'] ?? true) === false || (string) ($cfg['hbtn'] ?? '1') === '0') {
            return $out;
        }
        $hnum  = (int) ($cfg['hnum'] ?? 6) === 12 ? 12 : 6;
        $order = $kind                     === 'manga' ? 'hits_month' : 'updated_at';
        $base  = $this->typeVisibility->excludeDisabledFor($kind, Db::name($kind)->where('status', 1)->whereNull('recycled_at'))->order($order, 'desc')->order('id', 'desc');
        foreach ((clone $base)->limit(0, $hnum)->select()->toArray() as $row) {
            $item = [
                'name'                  => (string) $row['name'],
                'pic'                   => LegacyApiSupport::imageUrl($row['pic']),
                'link'                  => $this->support->contentLink($kind, (int) $row['id'], (string) $row['en'], (int) $row['type_id']),
                'sub'                   => $kind === 'manga' ? (string) ($row['remarks'] ?? '') : '',
                'type_is_vip_exclusive' => $this->support->isVipExclusive((int) $row['type_id']),
                $kind . '_points'       => (string) ($row['points'] ?? ''),
            ];
            if ($kind === 'art') {
                $item['art_remarks'] = (string) ($row['remarks'] ?? '');
            }
            $out['img_list'][] = $item;
        }
        foreach ((clone $base)->limit($hnum, $hnum * 2)->select()->toArray() as $row) {
            $ts                = LegacyContentRows::unixTs($row['updated_at']);
            $out['txt_list'][] = [
                'name'    => (string) $row['name'],
                'link'    => $this->support->contentLink($kind, (int) $row['id'], (string) $row['en'], (int) $row['type_id']),
                'time_md' => $ts > 0 ? LegacyApiSupport::monthDay($ts) : '',
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $params */
    private function qrcode(array $params): Response
    {
        try {
            $png = $this->qrCodeService->png(self::str($params, 'url'));
        } catch (ApiException) {
            // v10：`url` 为空或不是合法 URL 时什么都不输出（`die`）。
            return Response::create('', 'html');
        }

        return Response::create($png, 'html')->header(['Content-Type' => 'image/png']);
    }

    /** @param array<string, mixed> $params */
    private function verifyCheck(array $params, Request $request): Response
    {
        $captchaId = self::str($params, 'captcha_id');
        if ($captchaId === '') {
            $captchaId = $this->captchaSession->captchaId($request);
        }

        return Response::create($this->captchaService->verify($captchaId, self::str($params, 'verify')) ? '1' : '0', 'html');
    }

    /** @param array<string, mixed> $params */
    private static function str(array $params, string $key, string $default = ''): string
    {
        $value = $params[$key] ?? null;

        return is_scalar($value) ? trim((string) $value) : $default;
    }
}
