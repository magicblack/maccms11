<?php

declare(strict_types=1);

namespace app\common\twig;

use app\common\cache\SingleFlight;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\ContentVoteService;
use app\common\service\DataCache;
use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\legacyapi\LegacyContentRows;
use app\common\service\legacyapi\LegacyLiveApiService;
use app\common\service\MangaPublicService;
use app\common\service\OptionsService;
use app\common\service\pagebuilder\PageBuilderKitPaths;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSearchGateway;
use app\common\service\template\v10compat\V10Functions;
use app\common\service\template\v10compat\V10UrlBuilder;
use app\common\service\ThemeDisplayConfigService;
use app\common\service\trade\ContentUnlockService;
use app\common\service\TypeService;
use app\common\service\TypeVisibilityService;
use app\common\service\UrlRuleService;
use app\common\service\user\LegacyUserPortrait;
use app\common\service\UserAuthService;
use app\common\service\VodTypeListQuery;
use app\common\util\CacheKey;
use app\common\util\ContentListFilters;
use app\common\util\ContentListOrder;
use app\common\util\ExternalImageProxy;
use app\common\util\ImageProtocol;
use app\common\util\InstallDir;
use app\common\util\LegacyUploadUrl;
use think\facade\Config;
use think\facade\Db;

/**
 * Page Builder kit 模板所需的 v10 形状 `mac_*` 辅助（B 段预览/前台 PB 页）。
 */
final class PageBuilderMacBridge
{
    /** @var array<string, string> */
    private const ORDER_COLUMNS = [
        'time'       => 'updated_at',
        'time_add'   => 'created_at',
        'hits'       => 'hits',
        'hits_day'   => 'hits_day',
        'hits_week'  => 'hits_week',
        'hits_month' => 'hits_month',
        'score'      => 'score',
        'level'      => 'level',
        'up'         => 'up',
        'id'         => 'id',
        'duration'   => 'duration',
        'episodes'   => 'episodes',
    ];

    /**
     * ：页面构建器 `mac_vod()` 列表缓存时长下限 3600 秒（1 小时）。
     *
     * 与 #1835 的影片列表下限一致：`max(3600, page_cache.data_ttl_seconds)`，配置更长时用配置值，
     * 配置更短也按 3600 秒兜住。
     */
    private const VOD_LIST_MIN_CACHE_SECONDS = 3600;

    /** ：单飞锁兜底 TTL（秒），正常路径在 `finally` 主动释放。 */
    private const VOD_LIST_LOCK_TTL_SECONDS = 10;

    /** ：kit 列表卡片读、而 {@see toLegacyVodRow()} 没给的 v10 列（列名照 v10 `mac_vod`）。 */
    private const VOD_LIST_EXTRA_FIELDS = [
        'vod_duration', 'vod_year', 'vod_area', 'vod_lang', 'vod_class', 'vod_tag', 'vod_isend', 'vod_serial', 'vod_total',
        'vod_blurb', 'vod_level', 'vod_hits_week', 'vod_points', 'vod_points_play', 'vod_play_url',
    ];

    public function __construct(
        private readonly TypeService $types,
        private readonly UrlRuleService $urlRules,
        private readonly LegacyApiSupport $legacy,
        private readonly V10UrlBuilder $v10UrlBuilder,
        private readonly ConfigService $config,
        private readonly OptionsService $options,
        private readonly ContentVoteService $contentVote,
        private readonly UserAuthService $userAuth,
        private readonly LegacyContentRows $contentRows,
        private readonly ContentUnlockService $contentUnlock,
        private readonly TypeVisibilityService $typeVisibility,
        private readonly MeiliSearchGateway $meili,
        private readonly CacheKey $cacheKey,
        private readonly DataCache $dataCache,
        private readonly SingleFlight $singleFlight,
    ) {
    }

    /**
     * v10 `Type::getCache('type_list')` 形状，供 `mac_type_cover` 沿父链读封面比例。
     *
     * @return array<int, array<string, mixed>>
     */
    public function typeList(): array
    {
        return $this->legacy->typeList();
    }

    /** v10 `mac_td_preview_mode()`：主题设计器前台预览态。 */
    public function tdPreviewMode(): bool
    {
        /** @var \app\Request $req */
        $req = request();

        return $req->themeDesignPreview !== null;
    }

    /**
     * v10 `mac_module_label()`：模块入口文案（单顶级分类改名时跟随分类名）。
     *
     * @return array{name: string, lang: string, type_id: int}
     */
    public function macModuleLabel(int $mid): array
    {
        $defaults = [
            1  => ['视频', 'string_vod'],
            2  => ['小说', 'string_art'],
            12 => ['漫画', 'string_manga'],
        ];
        if (!isset($defaults[$mid])) {
            return ['name' => '', 'lang' => '', 'type_id' => 0];
        }
        [$name, $lang] = $defaults[$mid];
        $typeId        = 0;
        $tops          = $this->topTypes($mid);
        if (count($tops) === 1) {
            $typeId   = (int) ($tops[0]['type_id'] ?? 0);
            $typeName = trim((string) ($tops[0]['type_name'] ?? ''));
            if ($typeName !== '' && $typeName !== $name) {
                $name = $typeName;
                $lang = '';
            }
        }

        return ['name' => $name, 'lang' => $lang, 'type_id' => $typeId];
    }

    /** kit 语言包默认中文文案（`title_key` 仅 key、无标题正文时 SSR 回退）。 */
    public function macLangDefault(string $key): string
    {
        $key = trim($key);
        if ($key === '') {
            return '';
        }

        return $this->pbZhString($key) ?? '';
    }

    /** v10 `mac_i18n_key()`：文案仍为默认中文时返回 key，供 `data-lang` 使用。 */
    public function macI18nKey(string $text, string $key): string
    {
        $key = trim($key);
        if ($key === '') {
            return '';
        }
        $text = trim($text);
        if ($text === '') {
            return $key;
        }
        $zh = $this->pbZhString($key);
        if ($zh === null) {
            return $text === $key ? $key : '';
        }
        if ($text === $zh) {
            return $key;
        }
        if (str_contains($zh, '%s')) {
            $re = '/^' . str_replace('%s', '.*', preg_quote($zh, '/')) . '$/su';
            if (preg_match($re, $text) === 1) {
                return $key;
            }
        }

        return '';
    }

    /**
     * v10 `mac_get_user_portrait()`（顶栏用户区等 PB chrome）。
     *
     * @param mixed $userId 模板传入的任意标量，内部按 int 收敛
     */
    public function macGetUserPortrait($userId = null): string
    {
        $id = $userId === null || $userId === '' ? 0 : (int) $userId;

        return LegacyUserPortrait::forUserIds([$id])[$id] ?? LegacyUserPortrait::DEFAULT;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{code: int, msg: string, page: int, limit: int, total: int, list: list<array<string, string>>}
     */
    public function macClass(array $args = []): array
    {
        return $this->macExtendFacet('class', 'class_name', $args);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{code: int, msg: string, page: int, limit: int, total: int, list: list<array<string, string>>}
     */
    public function macArea(array $args = []): array
    {
        return $this->macExtendFacet('area', 'area_name', $args);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{code: int, msg: string, page: int, limit: int, total: int, list: list<array<string, string>>}
     */
    public function macLang(array $args = []): array
    {
        return $this->macExtendFacet('lang', 'lang_name', $args);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{code: int, msg: string, page: int, limit: int, total: int, list: list<array<string, string>>}
     */
    public function macYear(array $args = []): array
    {
        return $this->macExtendFacet('year', 'year_name', $args);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{code: int, msg: string, page: int, limit: int, total: int, list: list<array<string, string>>}
     */
    public function macVersion(array $args = []): array
    {
        return $this->macExtendFacet('version', 'version_name', $args);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{code: int, msg: string, page: int, limit: int, total: int, list: list<array<string, string>>}
     */
    public function macState(array $args = []): array
    {
        return $this->macExtendFacet('state', 'state_name', $args);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{code: int, msg: string, page: int, limit: int, total: int, list: list<array<string, string>>}
     */
    public function macLetter(array $args = []): array
    {
        $args    = $this->coerceTwigNumericArgs($args);
        $order   = isset($args['order']) && (string) $args['order'] === 'desc' ? 'desc' : 'asc';
        $start   = max(0, abs((int) ($args['start'] ?? 0)));
        $limit   = (int) ($args['num'] ?? 0);
        $letters = explode(',', 'A,B,C,D,E,F,G,H,I,J,K,L,M,N,O,P,Q,R,S,T,U,V,W,X,Y,Z,0-9');
        if ($order === 'desc') {
            $letters = array_reverse($letters);
        }
        if ($limit <= 0) {
            $limit = count($letters);
        }
        if ($start > 0) {
            --$start;
        }

        $list = [];
        foreach ($letters as $k => $value) {
            if ($k >= $start && $k < $limit) {
                $list[] = ['letter_name' => $value];
            }
        }

        return $this->macExtendListEnvelope($list, $limit);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function topTypes(int $mid, int $limit = 0): array
    {
        if ($mid < 1) {
            return [];
        }
        $lang = (string) $this->config->get('lang')['default'];
        $tree = $this->types->publicTree($mid, $lang);
        $out  = [];
        foreach ($tree as $row) {
            $out[] = $this->toLegacyTypeRow($row);
        }
        if ($limit > 0) {
            $out = array_slice($out, 0, $limit);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function macVod(array $args = []): array
    {
        return $this->cachedVodList($args);
    }

    /**
     * ：PB `mac_vod()` 的数据缓存（v10 `Vod.php` `listCacheData()`）。
     *
     * 线上 `paging` 列表每个请求都要跑一次 `think_count`（ThinkPHP 分页把 `ORDER BY` 克隆到
     * `COUNT(*)` 上）加一次分页 `SELECT`，同分类同排序同页码叠加把 MySQL 顶满。这里缓存整份
     * 返回值，命中后两条 SQL 都不发。
     *
     * - 开关走 {@see DataCache}（`page_cache.core_enabled`）；时长取
     *   `max(3600, page_cache.data_ttl_seconds)`，配置更长时用配置值，配置更短按 3600 秒兜住。
     * - `by=rnd` 不读不写（v10 `$use_rand ? null : Cache::get()`）。
     * - 未命中单飞复用 {@see SingleFlight}；Valkey 不可用时 `acquire()` 返回 `false`，直接查库。
     * - key 挂在 `vod` 域（后台保存影片的 `bumpDomain('vod')` 立即失效），并把 `config`/`type` 域
     *   版本号与生效禁用分类 id 集合一起拼进 key：配置、分类状态变化都会换键。
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function cachedVodList(array $args): array
    {
        $args   = $this->coerceTwigNumericArgs($args);
        $paging = self::argPaging($args);

        if (!$this->dataCache->enabled() || (string) ($args['by'] ?? '') === 'rnd') {
            return $this->fetchEntityList('vod', $args, [$this, 'toLegacyVodRow'], [$this, 'withVodListExtras']);
        }

        $hidden   = $this->typeVisibility->disabledTypeIds();
        $versions = $this->cacheKey->versions(['config', 'type']);

        // 参数值统一转成字符串再 `ksort`：同一组 Twig 参数里 `true` 与 `1`、`12` 与 `'12'`
        // 会产生同一份查询，不该各占一条缓存。
        $keyArgs = [];
        foreach ($args as $k => $v) {
            $keyArgs[(string) $k] = is_scalar($v) || $v === null
                ? (string) $v
                : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        ksort($keyArgs);

        $parts = [
            'args'   => $keyArgs,
            'paging' => $paging,
            'page'   => $paging ? max(1, (int) input('page', 1)) : 1,
            'hidden' => $hidden,
        ];
        // 非法 UTF-8（如 `?wd=%FF`）不能让 `json_encode()` 返回 false 后撞键。
        $key = $this->cacheKey->make('vod', '', sprintf(
            'cfg:v%d:type:v%d:pbvod:%s',
            $versions['config'],
            $versions['type'],
            md5((string) json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)),
        ));

        $cached = $this->dataCache->get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $ttl     = max(self::VOD_LIST_MIN_CACHE_SECONDS, $this->dataCache->ttl());
        $lockKey = 'pbvod:lock:' . md5($key);
        $token   = $this->singleFlight->acquire($lockKey, self::VOD_LIST_LOCK_TTL_SECONDS);
        if ($token === null) {
            // ：等待方用 getFresh() 绕过 L0 请求内备忘——抢锁前读到的那次未命中会被
            // 备忘 1 秒，赢家 0.4 秒后写完并释放锁时等待方仍读到 null，看到 isLocked()=false 后
            // 早退去查库，单飞失效。
            $waited = $this->singleFlight->await($lockKey, fn (): mixed => $this->dataCache->getFresh($key));
            if (is_array($waited)) {
                return $waited;
            }
            // 锁已释放但仍无缓存（赢家抛异常等）或等待超时：自己查一次，不把请求卡住。
        }

        try {
            $res = $this->fetchEntityList('vod', $args, [$this, 'toLegacyVodRow'], [$this, 'withVodListExtras']);
            $this->dataCache->put($key, $res, $ttl);

            return $res;
        } finally {
            // `false`（Valkey 不可用）没有持有锁，不需要释放。
            if (is_string($token)) {
                $this->singleFlight->release($lockKey, $token);
            }
        }
    }

    /**
     * `paging` 的取值口径（`mac_vod` 缓存键与 {@see fetchEntityList()} 共用，避免两处判定不一致
     * 导致分页结果被当成非分页结果缓存）。
     *
     * @param array<string, mixed> $args
     */
    private static function argPaging(array $args): bool
    {
        return !empty($args['paging']) && ($args['paging'] === true || $args['paging'] === 1 || $args['paging'] === 'yes');
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function macArt(array $args = []): array
    {
        return $this->fetchEntityList('art', $args, [$this, 'toLegacyArtRow'], [$this, 'withArtListExtras']);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function macManga(array $args = []): array
    {
        return $this->fetchEntityList('manga', $args, [$this, 'toLegacyMangaRow'], [$this, 'withMangaListExtras']);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function macTopic(array $args = []): array
    {
        return $this->fetchEntityList('topic', $args, [$this, 'toLegacyTopicRow']);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function macActor(array $args = []): array
    {
        return $this->fetchEntityList('actor', $args, [$this, 'toLegacyActorRow']);
    }

    /**
     * v10 `mac_role()`：影视角色列表（PB `role_list` 等）。
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function macRole(array $args = []): array
    {
        return $this->fetchEntityList('role', $args, [$this, 'toLegacyRoleRow']);
    }

    /**
     * v10 `mac_live_cates()`：直播分类 Tab。
     *
     * @return list<array<string, mixed>>
     */
    public function macLiveCates(): array
    {
        $rows = Db::name('live_category')->where('status', 1)->order('sort', 'asc')->order('id', 'asc')->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'cate_id'     => (int) ($row['id'] ?? 0),
                'cate_name'   => (string) ($row['name'] ?? ''),
                'cate_en'     => (string) ($row['en'] ?? ''),
                'cate_sort'   => (int) ($row['sort'] ?? 0),
                'cate_status' => (int) ($row['status'] ?? 0),
            ];
        }

        return $list;
    }

    /**
     * v10 `mac_website()`：网址导航列表（PB `website_list` 等）。
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function macWebsite(array $args = []): array
    {
        return $this->fetchEntityList('website', $args, [$this, 'toLegacyWebsiteRow']);
    }

    /**
     * v10 `mac_live_list()`：直播列表（PB `live_list` / `live_player`）。
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function macLiveList(array $args = []): array
    {
        $args   = $this->coerceTwigNumericArgs($args);
        $num    = max(1, min(60, (int) ($args['num'] ?? 24)));
        $by     = (string) ($args['by'] ?? 'sort');
        $paging = !empty($args['paging']) && ($args['paging'] === true || $args['paging'] === 1 || $args['paging'] === 'yes');
        $page   = $paging ? max(1, (int) input('page', 1)) : max(1, (int) ($args['page'] ?? 1));
        $half   = isset($args['half']) ? (int) $args['half'] : 5;

        $orderMap = [
            'sort'      => [['sort', 'desc'], ['id', 'asc']],
            'hits'      => [['hits', 'desc']],
            'hits_day'  => [['hits_day', 'desc']],
            'hits_week' => [['hits_week', 'desc']],
            'time'      => [['updated_at', 'desc']],
            'id'        => [['id', 'desc']],
        ];
        $orders = $orderMap[$by] ?? $orderMap['sort'];

        $q      = Db::name('live')->where('status', 1);
        $cateId = (int) ($args['cate'] ?? 0);
        if ($cateId > 0) {
            $q->where('cate_id', $cateId);
        }
        $name = trim((string) ($args['name'] ?? ''));
        if ($name !== '') {
            $q->whereLike('name', '%' . $name . '%');
        }

        $total = $paging ? (int) (clone $q)->count() : 0;

        foreach ($orders as [$col, $dir]) {
            $q->order($col, $dir);
        }

        if ($paging) {
            $offset = ($page - 1) * $num;
            $rows   = $q->limit($offset, $num)->select()->toArray();
        } else {
            $rows = $q->limit($num)->select()->toArray();
        }

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->toLegacyLiveRow($row);
        }

        $pageurl = (string) ($args['pageurl'] ?? 'live/show');
        $result  = [
            'list'  => $list,
            'page'  => $page,
            'limit' => $num,
        ];

        if ($paging) {
            $result['total']     = $total;
            $result['pagecount'] = (int) ceil($total / $num);
            $result['pageurl']   = $this->buildLivePageUrl($pageurl, $cateId);
            $result['half']      = $half;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function macGbook(array $args = []): array
    {
        return $this->fetchGbookList($args);
    }

    /**
     * v10 `mac_comment()`（`@shared/components.twig` 评论宏）；mid/rid 缺省时由 Twig 上下文注入。
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function macComment(array $context, array $args = []): array
    {
        // needs_context：第一参为 Twig 上下文，第二参为 `mac_comment({ num, paging, … })` 的 hash（hash 覆盖同名键）。
        $params = array_merge($context, $args);
        if (!isset($params['mid']) && isset($params['comment_mid'])) {
            $params['mid'] = $params['comment_mid'];
        }
        if (!isset($params['rid']) && isset($params['comment_rid'])) {
            $params['rid'] = $params['comment_rid'];
        }

        return $this->fetchCommentList($params);
    }

    /**
     * v10 `mac_rank_boards()` 子集：预览/前台 PB 页至少渲染一个默认榜单。
     *
     * @return list<array{type_id: int, title: string, num: int, mid: int}>
     */
    public function macRankBoards(): array
    {
        return [
            ['type_id' => 0, 'title' => '视频排行榜', 'num' => 10, 'mid' => 1],
        ];
    }

    public function macTxtMerge(string $txt, string $str): string
    {
        if ($str === '') {
            return $txt;
        }
        $arr1 = array_values(array_filter(explode(',', $txt), static fn (string $s): bool => $s !== ''));
        $arr2 = array_values(array_filter(explode(',', $str), static fn (string $s): bool => $s !== ''));
        if ($arr1 === [] && $arr2 === []) {
            return '';
        }

        return implode(',', array_unique(array_merge($arr1, $arr2)));
    }

    /**
     * @param array<string, mixed> $info
     * @param array<string, mixed>|string $param
     */
    public function macUrlVodPlay(array $info, $param = []): string
    {
        if ($param === 'first') {
            $playList = $info['vod_play_list'] ?? [];
            if (!is_array($playList) || $playList === []) {
                return '';
            }
            $sid  = (int) key($playList);
            $urls = $playList[$sid]['urls'] ?? [];
            if (!is_array($urls) || $urls === []) {
                return '';
            }
            $nid = (int) key($urls);
            if ($sid < 1 || $nid < 1) {
                return '';
            }
            $param = ['sid' => $sid, 'nid' => $nid];
        }
        if (!is_array($param)) {
            $param = [];
        }
        $sid = (int) ($param['sid'] ?? 1);
        $nid = (int) ($param['nid'] ?? 1);
        if ($sid < 1) {
            $sid = 1;
        }
        if ($nid < 1) {
            $nid = 1;
        }
        $id = (int) ($info['vod_id'] ?? $info['id'] ?? 0);
        if ($id < 1) {
            return '';
        }

        return $this->legacy->episodeLink(
            'play',
            $id,
            (string) ($info['vod_en'] ?? $info['en'] ?? ''),
            (int) ($info['type_id'] ?? 0),
            $sid,
            $nid,
        );
    }

    /**
     * @param mixed $t
     */
    public function macDay($t, string $f = '', string $c = '#FF0000'): string
    {
        if ($t === null || $t === '' || $t === 0) {
            return '';
        }
        if (is_numeric($t)) {
            $t = date('Y-m-d H:i:s', (int) $t);
        } else {
            $t = (string) $t;
        }
        $now = date('Y-m-d');
        if ($f === 'color' && str_contains($t, $now)) {
            return '<font color="' . htmlspecialchars($c, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($t, ENT_QUOTES, 'UTF-8') . '</font>';
        }

        return $t;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{code: int, msg: string, page: int, limit: int, total: int, list: list<array<string, mixed>>}
     */
    public function macLink(array $args = []): array
    {
        $num = (int) ($args['num'] ?? 20);
        if ($num < 1) {
            $num = 20;
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = Db::name('link')
            ->where('status', 1)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->limit($num)
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'link_id'   => (int) ($row['id'] ?? 0),
                'link_name' => (string) ($row['name'] ?? ''),
                'link_url'  => (string) ($row['url'] ?? ''),
                'link_logo' => (string) ($row['logo'] ?? ''),
                'link_type' => (int) ($row['type'] ?? 0),
            ];
        }

        return [
            'code'  => 1,
            'msg'   => 'data_list',
            'page'  => 1,
            'limit' => $num,
            'total' => count($list),
            'list'  => $list,
        ];
    }

    /**
     * v10 `mac_paging()`：由 mac_* 列表结果生成分页导航结构。
     *
     * @param array<string, mixed> $list
     *
     * @return array<string, mixed>
     */
    public function macPaging(array $list): array
    {
        if (!isset($list['total'])) {
            return [];
        }

        $half = isset($list['half']) && $list['half'] !== '' ? (int) $list['half'] : 5;

        return PageBuilderMacPaging::pageParam(
            (int) $list['total'],
            isset($list['limit']) ? (int) $list['limit'] : 1,
            isset($list['page']) ? (int) $list['page'] : 1,
            isset($list['pageurl']) ? (string) $list['pageurl'] : '',
            $half,
        );
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{list: list<array<string, mixed>>}
     */
    public function macType(array $args = []): array
    {
        $parentId = (int) ($args['parent'] ?? 0);
        $mid      = (int) ($args['mid'] ?? 0);
        // 数值 parent: 按 type_pid in (...)——filter_panel 等已用，保持。
        if ($parentId > 0) {
            return ['list' => $this->listTypesByPid($mid, $parentId, null, $args)];
        }

        $ids = (string) ($args['ids'] ?? '');
        // 对齐 V10TagListService::types：ids parent/child/current 写 type_pid，数字列表写 type_id。
        if ($ids === 'parent') {
            // type_pid === 0；默认 mid=1 与旧 topTypes 回退一致。
            return ['list' => $this->listTypesByPid($mid > 0 ? $mid : 1, null, false, $args)];
        }
        if ($ids === 'child') {
            // type_pid > 0；勿把字面量 'child' 丢进 intval 数字 id 列表。
            return ['list' => $this->listTypesByPid($mid, null, true, $args)];
        }
        if ($ids === 'current') {
            // v10 依赖页内 type_id；PB 桥无该上下文。勿把 'current' 当数字 id。
            return ['list' => []];
        }

        $list = $this->topTypes($mid > 0 ? $mid : 1, 0);
        if ($ids !== '') {
            $want = [];
            foreach (explode(',', $ids) as $part) {
                $part = trim($part);
                if ($part !== '' && ctype_digit($part)) {
                    $want[] = (int) $part;
                }
            }
            if ($want !== []) {
                // ：显式 id 一律跨模块查（v10 `mac_label_type` 按 ids 不限 mid）。
                // 忽略 args 里的 mid：旧页脚 twig 曾写 mid:1，线上主题包未重发时也能混选小说/漫画。
                $list = $this->listTypesByExplicitIds(null, $want);
                $num  = $this->macTypeNum($args);
                if ($num > 0) {
                    $list = array_slice($list, 0, $num);
                }

                return ['list' => $list];
            }

            return ['list' => []];
        }

        return ['list' => $list];
    }

    /**
     * 主题设计 navbar / 频道条 / 页脚：按勾选 id 列表解析分类（含二级），顺序与 id 列表一致。
     * `$mid` 为 null 时在全部模块里找（页脚可混选多个模块的分类，）。
     *
     * @param list<int> $wantIds
     *
     * @return list<array<string, mixed>>
     */
    private function listTypesByExplicitIds(?int $mid, array $wantIds): array
    {
        if ($wantIds === []) {
            return [];
        }

        try {
            $tree = $this->types->publicTree($mid, (string) $this->config->get('lang')['default']);
        } catch (ApiException) {
            return [];
        }

        $byId = [];
        foreach ($tree as $top) {
            $legacy                         = $this->toLegacyTypeRow($top);
            $byId[(int) $legacy['type_id']] = $legacy;
            foreach ((array) ($top['children'] ?? []) as $child) {
                $legacyChild                         = $this->toLegacyTypeRow($child);
                $byId[(int) $legacyChild['type_id']] = $legacyChild;
            }
        }

        $list = [];
        foreach ($wantIds as $id) {
            if (isset($byId[$id])) {
                $list[] = $byId[$id];
            }
        }

        return $list;
    }

    /**
     * 从 {@see TypeService::publicTree()} 取分类（与 {@see topTypes()} 同源：数据缓存 + 会员组隐藏 #262），
     * 不直接查 `type` 表，否则被会员组隐藏的分类会出现在导航/题材条里。
     * `$exactPid` 取某个一级分类的子类；否则 `$childOnly` true 取全部子类（v10 `type_pid > 0`）、false 取一级（`type_pid = 0`）。
     *
     * @param array<string, mixed> $args
     *
     * @return list<array<string, mixed>>
     */
    private function listTypesByPid(int $mid, ?int $exactPid, ?bool $childOnly, array $args): array
    {
        try {
            $tree = $this->types->publicTree($mid > 0 ? $mid : null, (string) $this->config->get('lang')['default']);
        } catch (ApiException) {
            return [];
        }

        $rows = [];
        foreach ($tree as $top) {
            if ($exactPid !== null) {
                if ((int) $top['id'] === $exactPid) {
                    $rows = array_values((array) ($top['children'] ?? []));
                }
            } elseif ($childOnly === true) {
                foreach ((array) ($top['children'] ?? []) as $child) {
                    $rows[] = $child;
                }
            } else {
                $rows[] = $top;
            }
        }
        if ($childOnly === true && $exactPid === null) {
            // v10 `type_pid > 0 ORDER BY type_sort`：跨父类整体按 sort、id 排，不是按父类分组
            usort($rows, static fn (array $a, array $b): int => [(int) $a['sort'], (int) $a['id']] <=> [(int) $b['sort'], (int) $b['id']]);
        }

        $list = array_map(fn (array $row): array => $this->toLegacyTypeRow($row), $rows);
        $num  = $this->macTypeNum($args);

        return $num > 0 ? array_slice($list, 0, $num) : $list;
    }

    /** @param array<string, mixed> $args */
    private function macTypeNum(array $args): int
    {
        if (!isset($args['num'])) {
            return 0;
        }

        return max(0, (int) $args['num']);
    }

    /**
     * @param array<string, mixed> $typeRow
     * @param array<string, mixed> $param
     */
    public function macUrlType(array $typeRow, array $param = [], string $flag = 'type'): string
    {
        if ($flag === 'show') {
            $en = (string) ($typeRow['type_en'] ?? $typeRow['en'] ?? '');
            if ($en === '' && isset($typeRow['type_id']) && (int) $typeRow['type_id'] > 0) {
                $resolved = Db::name('type')->where('id', (int) $typeRow['type_id'])->value('en');
                $en       = is_string($resolved) ? $resolved : '';
            }
            if ($en === '') {
                return '';
            }
            $base = $this->urlRules->build('type', ['en' => $en]);
            if ($param !== []) {
                return $base . '?' . http_build_query($param);
            }

            return $base;
        }

        return $this->legacy->typeLink($typeRow);
    }

    /**
     * PB `filter_panel` 行链接：Twig 宏里 `{(field): val}` 无法可靠写入 `class` 等键，改由 PHP 合并查询串。
     *
     * @param array<string, mixed> $obj
     * @param array<string, mixed> $param
     * @param array<string, mixed> $row
     */
    public function macFilterRowUrl(array $obj, array $param, array $row, string $field, string $val): string
    {
        $field = preg_replace('/[^a-z_]/', '', $field) ?? '';
        if ($field === '') {
            return '';
        }

        $langCarry = (string) ($param['lang'] ?? '');
        if (self::isUiLangCode($langCarry)) {
            $langCarry = '';
        }
        $carry = [
            'state'   => (string) ($param['state'] ?? ''),
            'area'    => (string) ($param['area'] ?? ''),
            'year'    => (string) ($param['year'] ?? ''),
            'lang'    => $langCarry,
            'letter'  => (string) ($param['letter'] ?? ''),
            'class'   => (string) ($param['class'] ?? ''),
            'version' => (string) ($param['version'] ?? ''),
            'by'      => (string) ($param['by'] ?? ''),
            'order'   => (string) ($param['order'] ?? ''),
            'wd'      => (string) ($param['wd'] ?? ''),
            'type'    => (string) ($param['type'] ?? ''),
            'cate'    => (string) ($param['cate'] ?? ''),
        ];
        if (isset($row['carry']) && is_array($row['carry'])) {
            foreach ($row['carry'] as $k => $v) {
                if (is_string($k) && is_scalar($v)) {
                    $carry[$k] = (string) $v;
                }
            }
        }

        $merged = array_merge($carry, [$field => trim($val), 'page' => 1]);

        $mode = (string) ($row['url_mode'] ?? 'type');
        if ($mode === 'route') {
            return $this->macUrl((string) ($row['route'] ?? ''), $merged);
        }
        if ($mode === 'search') {
            return $this->macUrlVodSearch($merged);
        }

        $typeRow = [
            'type_id'  => (int) ($obj['type_id'] ?? $obj['id'] ?? 0),
            'type_mid' => (int) ($obj['type_mid'] ?? $obj['mid'] ?? 1),
            'type_en'  => (string) ($obj['type_en'] ?? $obj['en'] ?? ''),
        ];
        $flag = (string) ($row['flag'] ?? 'show');

        return $this->macUrlType($typeRow, $merged, $flag !== '' ? $flag : 'show');
    }

    /**
     * @param array<string, mixed> $param
     * @param array<string, mixed> $info
     */
    public function macUrl(string $model, array $param = [], array $info = []): string
    {
        $model  = trim($model, '/');
        $static = [
            'index/index'   => '/',
            'vod/index'     => '/vod',
            'vod/last'      => '/vod/last',
            'art/search'    => '/search?module=art',
            'art/index'     => '/art',
            'manga/index'   => '/manga',
            'topic/index'   => '/topic',
            'gbook/index'   => '/gbook',
            'actor/index'   => '/actor',
            'website/index' => '/website',
            'vod/show'      => '/vod/show',
            'label/rank'    => '/label/rank',
            'live/show'     => '/live',
            'live/index'    => '/live',
            'plot/index'    => '/plot',
            'role/index'    => '/role',
            'map/index'     => '/map',
        ];
        if (isset($static[$model])) {
            $base = $static[$model];
            if ($param !== []) {
                $query = [];
                foreach ($param as $key => $value) {
                    if ($value === '' || $value === null) {
                        continue;
                    }
                    if (is_scalar($value)) {
                        $query[(string) $key] = (string) $value;
                    }
                }
                if ($query !== []) {
                    return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($query);
                }
            }

            return $base;
        }

        return $this->v10Urls()->model($model, $param, $info);
    }

    public function macUrlImg(?string $url): string
    {
        return $this->legacy->imageUrl($url ?? '');
    }

    /** v10 `mac_url_content_img()`：正文 HTML 内图片地址（协议、外链代理、upload 改写）。 */
    public function macUrlContentImg(mixed $content): string
    {
        $upload = $this->config->get('upload');
        $html   = ExternalImageProxy::applyToContent(
            ImageProtocol::apply(V10Functions::str($content), ImageProtocol::fromConfig($this->config)),
            (string) ($upload['img_key'] ?? ''),
            (string) ($upload['img_api'] ?? ''),
        );

        return (string) ($upload['mode'] ?? 'local') === 'remote'
            ? $html
            : LegacyUploadUrl::rewriteContent($html, InstallDir::current());
    }

    public function macUrlPage(string $url, int $num): string
    {
        return PageBuilderMacPaging::urlPage($url, $num);
    }

    /**
     * @param array<string, mixed> $vo
     */
    public function macUrlVodDetail(array $vo): string
    {
        $id = (int) ($vo['vod_id'] ?? $vo['id'] ?? 0);

        return $id > 0 ? $this->legacy->contentLink('vod', $id, (string) ($vo['vod_en'] ?? $vo['en'] ?? ''), (int) ($vo['type_id'] ?? 0)) : '';
    }

    /**
     * 列表/卡片入口：跟 `theme.playlink.btn`。
     * 开 → 播放页（首线首集）；关 → 详情页。
     *
     * @param array<string, mixed> $vo
     */
    public function macUrlVodClick(array $vo): string
    {
        $on = (bool) (app(ThemeDisplayConfigService::class)->getPublic()['playlink']['btn'] ?? false);

        return $on ? $this->macUrlVodPlay($vo) : $this->macUrlVodDetail($vo);
    }

    /**
     * @param array<string, mixed> $param
     */
    public function macUrlVodSearch(array $param = []): string
    {
        $query = ['module' => 'vod'];
        foreach ($param as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            if (is_scalar($value)) {
                $query[(string) $key] = (string) $value;
            }
        }

        return '/search?' . http_build_query($query);
    }

    /**
     * @param array<string, mixed> $vo
     */
    public function macUrlArtDetail(array $vo): string
    {
        $id = (int) ($vo['art_id'] ?? $vo['id'] ?? 0);

        return $id > 0 ? $this->legacy->contentLink('art', $id, (string) ($vo['art_en'] ?? $vo['en'] ?? ''), (int) ($vo['type_id'] ?? 0)) : '';
    }

    /**
     * @param array<string, mixed> $vo
     */
    public function macUrlMangaDetail(array $vo): string
    {
        $id = (int) ($vo['manga_id'] ?? $vo['id'] ?? 0);

        return $id > 0 ? $this->legacy->contentLink('manga', $id, (string) ($vo['manga_en'] ?? $vo['en'] ?? ''), (int) ($vo['type_id'] ?? 0)) : '';
    }

    /**
     * @param array<string, mixed> $info
     * @param array<string, mixed>|string $param
     */
    public function macUrlMangaPlay(array $info, $param = []): string
    {
        if ($param === 'first') {
            $playList = $info['manga_page_list'] ?? [];
            if (!is_array($playList) || $playList === []) {
                return '';
            }
            $sid  = (int) key($playList);
            $urls = $playList[$sid]['urls'] ?? [];
            if (!is_array($urls) || $urls === []) {
                return '';
            }
            $nid = (int) key($urls);
            if ($sid < 1 || $nid < 1) {
                return '';
            }
            $param = ['sid' => $sid, 'nid' => $nid];
        }
        if (!is_array($param)) {
            $param = [];
        }
        $sid = (int) ($param['sid'] ?? 1);
        $nid = (int) ($param['nid'] ?? 1);
        if ($sid < 1) {
            $sid = 1;
        }
        if ($nid < 1) {
            $nid = 1;
        }
        $id = (int) ($info['manga_id'] ?? $info['id'] ?? 0);
        if ($id < 1) {
            return '';
        }

        return $this->legacy->episodeLink(
            'manga_chapter',
            $id,
            (string) ($info['manga_en'] ?? $info['en'] ?? ''),
            (int) ($info['type_id'] ?? 0),
            $sid,
            $nid,
        );
    }

    /**
     * @param array<string, mixed> $vo
     */
    public function macUrlTopicDetail(array $vo): string
    {
        $id = (int) ($vo['topic_id'] ?? $vo['id'] ?? 0);

        return $id > 0 ? $this->legacy->contentLink('topic', $id, (string) ($vo['topic_en'] ?? $vo['en'] ?? ''), 0) : '';
    }

    /**
     * @param array<string, mixed> $vo
     */
    public function macUrlActorDetail(array $vo): string
    {
        $id = (int) ($vo['actor_id'] ?? $vo['id'] ?? 0);

        return $id > 0 ? $this->legacy->contentLink('actor', $id, (string) ($vo['actor_en'] ?? $vo['en'] ?? ''), (int) ($vo['type_id'] ?? 0)) : '';
    }

    /**
     * @param array<string, mixed> $vo
     */
    public function macUrlRoleDetail(array $vo): string
    {
        return $this->v10Urls()->detail('role', $vo);
    }

    /**
     * @param array<string, mixed> $info
     * @param array<string, mixed> $param
     */
    public function macUrlPlotDetail(array $info, array $param = []): string
    {
        return $this->v10Urls()->model('plot/detail', $param, $info);
    }

    /**
     * @param array<string, mixed> $vo
     */
    public function macUrlWebsiteDetail(array $vo): string
    {
        $id = (int) ($vo['website_id'] ?? $vo['id'] ?? 0);

        return $id > 0 ? $this->legacy->contentLink('website', $id, (string) ($vo['website_en'] ?? $vo['en'] ?? ''), (int) ($vo['type_id'] ?? 0)) : '';
    }

    /**
     * @param array<string, mixed>|string $param
     */
    public function macUrlWebsiteIndex($param = []): string
    {
        if (!is_array($param)) {
            $param = [];
        }

        return $this->macUrl('website/index', $param);
    }

    /**
     * @param mixed $rid     模板传入的任意标量，内部按 int 收敛
     * @param mixed $ulogMid 模板传入的任意标量，内部按 int 收敛
     */
    public function macUserFavId($rid, $ulogMid = 1): int
    {
        $rid    = (int) $rid;
        $userId = $this->pageUserId();
        if ($userId < 1 || $rid < 1) {
            return 0;
        }

        $state = $this->legacy->favState($userId, (int) $ulogMid, $rid);

        return $state['fav_ulog_id'];
    }

    /**
     * @param mixed $rid     模板传入的任意标量，内部按 int 收敛
     * @param mixed $ulogMid 模板传入的任意标量，内部按 int 收敛
     */
    public function macUserLikeId($rid, $ulogMid = 1): int
    {
        $rid = (int) $rid;
        if ($rid < 1) {
            return 0;
        }
        /** @var \app\Request $req */
        $req = request();
        if ($this->legacy->hasDigg($req, (int) $ulogMid, $rid) !== 1) {
            return 0;
        }

        return $rid;
    }

    /**
     * @param mixed $rid     模板传入的任意标量，内部按 int 收敛
     * @param mixed $ulogMid 模板传入的任意标量，内部按 int 收敛
     */
    public function macContentLikeCount($rid, $ulogMid = 1): int
    {
        $rid = (int) $rid;
        $mid = (int) $ulogMid;
        if ($rid < 1) {
            return 0;
        }
        $contentType = $this->diggContentTypeForMid($mid);
        $digg        = $this->contentVote->displayedDigg($contentType, $rid);

        return $digg['up'];
    }

    private function diggContentTypeForMid(int $ulogMid): string
    {
        return match ($ulogMid) {
            2       => 'art',
            3       => 'topic',
            8       => 'actor',
            9       => 'role',
            11      => 'website',
            12      => 'manga',
            default => 'vod',
        };
    }

    private function pageUserId(): int
    {
        /** @var \app\Request $req */
        $req      = request();
        $pageUser = $this->userAuth->resolvePageUser($req);
        if ($pageUser !== null) {
            return (int) $pageUser->id;
        }

        return 0;
    }

    public function macVerifyOn(string $scope): bool
    {
        $map = [
            'comment' => ['comment', 'verify'],
            'gbook'   => ['gbook', 'verify'],
            'login'   => ['user', 'login_verify'],
            'reg'     => ['user', 'reg_verify'],
        ];
        if (!isset($map[$scope])) {
            return false;
        }
        [$section, $key] = $map[$scope];
        $cfg             = $this->config->get($section);

        return !empty($cfg[$key]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toLegacyTypeRow(array $row): array
    {
        return [
            'type_id'   => (int) ($row['id'] ?? 0),
            'type_en'   => (string) ($row['en'] ?? ''),
            'type_name' => (string) ($row['name'] ?? ''),
            'type_mid'  => (int) ($row['mid'] ?? 0),
            'type_pid'  => (int) ($row['pid'] ?? 0),
            'type_sort' => (int) ($row['sort'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @param callable(array<string, mixed>): array<string, mixed> $mapRow
     *
     * @return array<string, mixed>
     */
    private function fetchEntityList(string $entity, array $args, callable $mapRow, ?callable $mapList = null): array
    {
        $args   = $this->coerceTwigNumericArgs($args);
        $num    = max(1, min(50, (int) ($args['num'] ?? 12)));
        $by     = (string) ($args['by'] ?? 'time');
        $order  = strtolower((string) ($args['order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $paging = self::argPaging($args);
        $page   = $paging ? max(1, (int) input('page', 1)) : 1;
        $half   = isset($args['half']) ? (int) $args['half'] : 5;

        $orderCol = self::ORDER_COLUMNS[$by] ?? self::ORDER_COLUMNS['time'];

        $q = $this->visibleQuery($entity);

        // ：`vod` 带分类 + 热度/更新时间排序时拆成子分类段/父分类段，各走自己的索引；
        // `ids`（IN 收窄）与 Meili 召回顺序不进入该路径（下面会回退到原来的 `type_id OR type_id_1`）。
        $typeId      = $entity === 'topic' ? 0 : max(0, (int) ($args['type'] ?? 0));
        $splitSort   = $entity === 'vod' && VodTypeListQuery::supports($typeId, $orderCol) ? $orderCol : null;
        $idsArg      = (string) ($args['ids'] ?? '');
        $splitTypeId = $splitSort !== null && ($idsArg === '' || $idsArg === 'all') ? $typeId : 0;
        $excludeIds  = $splitTypeId > 0
            ? array_values(array_filter(array_map('intval', explode(',', (string) ($args['not'] ?? ''))), static fn (int $id): bool => $id > 0))
            : [];

        // ：vod 的 `wd` 走过 Meili 时用召回 id（顺序即相关度），其余实体恒 null。
        $recalled = $this->applyListFilters($entity, $q, $args, $splitTypeId > 0);

        if ($splitTypeId > 0 && $recalled !== null && $recalled !== []) {
            $q->where(static function ($sub) use ($typeId): void {
                $sub->where('type_id', $typeId)->whereOr('type_id_1', $typeId);
            });
            if ($excludeIds !== []) {
                $q->whereNotIn('id', $excludeIds);
            }
            $splitTypeId = 0;
        }

        $applyOrder = static function ($query) use ($entity, $by, $order, $orderCol, $recalled) {
            if ($recalled !== null && $recalled !== []) {
                // v10 `MeilisearchListBridge::applyForVod()`：`FIELD(vod_id, 召回顺序)`，相关度优先
                return $query->orderRaw('FIELD(id, ' . implode(',', $recalled) . ')');
            }
            if ($entity === 'vod' && ($by === 'duration' || $by === 'episodes')) {
                return $query->orderRaw(ContentListOrder::computedSql($by, $order));
            }

            return $query->order($orderCol, $order)->order('id', 'desc');
        };

        if ($splitTypeId > 0) {
            $split = VodTypeListQuery::page(
                $q,
                $splitTypeId,
                $splitSort,
                $order,
                'desc',
                $paging ? ($page - 1) * $num : 0,
                $num,
                $excludeIds,
                $paging,
            );
            $total = $split['total'];
            $rows  = $split['rows'];
        } elseif ($paging) {
            $total  = (int) (clone $q)->count();
            $offset = ($page - 1) * $num;
            $rows   = $applyOrder(clone $q)->limit($offset, $num)->select()->toArray();
        } else {
            $total = 0;
            $rows  = $applyOrder($q)->limit($num)->select()->toArray();
        }

        if ($entity === 'manga') {
            $rows = $this->attachMangaChapterCounts(array_values($rows));
        }

        $list = [];
        foreach ($rows as $row) {
            $list[] = $mapRow($row);
        }
        if ($mapList !== null) {
            $list = $mapList(array_values($rows), $list);
        }

        $result = [
            'code'  => 1,
            'list'  => $list,
            'page'  => $page,
            'limit' => $num,
        ];

        if ($paging) {
            $result['total']     = $total;
            $result['pagecount'] = (int) ceil($total / $num);
            $result['pageurl']   = $this->buildPageUrl((string) ($args['pageurl'] ?? $this->defaultPageUrl($entity)), $args);
            $result['half']      = $half;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $args
     */
    private function buildPageUrl(string $pageurl, array $args): string
    {
        $pageurl = trim($pageurl, '/');
        if ($pageurl === '') {
            return '';
        }

        $params = ['page' => PageBuilderMacPaging::PAGE_PLACEHOLDER];
        // 评论页 / 留言板按 `num` 控制每页条数：把它带进翻页地址，否则第 2 页回到默认条数，
        // 每页条数与后台「默认分页」对不上（只对 /comment、/gbook 这类纯分页页加，
        // 不污染其它 mac_* 列表已经稳定下来的翻页 URL）。
        if ($pageurl === 'comment/index' || $pageurl === 'gbook/index') {
            $params['num'] = $args['num'] ?? null;
            if ($params['num'] === null || $params['num'] === '') {
                unset($params['num']);
            }
        }
        foreach (['class', 'area', 'lang', 'year', 'state', 'version', 'letter', 'wd', 'actor', 'director', 'by', 'order', 'type', 'tid', 'sub'] as $key) {
            if (!isset($args[$key]) || $args[$key] === '' || $args[$key] === 0) {
                continue;
            }
            $params[$key] = $args[$key];
        }

        // ：PB 主题里 `<模块>/show` 编译进 `type/index`，`/vod/show` 没有模板会 404。
        // 列表限定单个分类时分页落到该分类页（v10 `/vod/show/id/N/page/M.html` 在 v11 也是 301 到这里）。
        $typeId = $params['type'] ?? '';
        if (preg_match('#^(vod|art|manga|actor|website)/(show|type)$#', $pageurl) === 1
            && is_scalar($typeId) && ctype_digit((string) $typeId) && (int) $typeId > 0) {
            $typeParams = $params;
            unset($typeParams['type']);
            $typeUrl = $this->macUrlType(['type_id' => (int) $typeId], $typeParams, 'show');
            if ($typeUrl !== '') {
                return $typeUrl;
            }
        }

        $base = $this->macUrl($pageurl);

        return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($params);
    }

    private function defaultPageUrl(string $entity): string
    {
        return match ($entity) {
            'art'     => 'art/show',
            'manga'   => 'manga/show',
            'actor'   => 'actor/show',
            'role'    => 'role/show',
            'website' => 'website/show',
            'topic'   => 'topic/index',
            default   => 'vod/show',
        };
    }

    private function buildLivePageUrl(string $pageurl, int $cateId): string
    {
        $params = ['page' => PageBuilderMacPaging::PAGE_PLACEHOLDER];
        if ($cateId > 0) {
            $params['cate_id'] = $cateId;
        }
        $base = $this->macUrl($pageurl);

        return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($params);
    }

    /**
     * @param \think\db\Query     $q
     * @param array<string, mixed> $args
     * @param bool                 $splitCategory ：分类条件交给 `VodTypeListQuery::page()` 拆两段，
     *                                           这里不再写 `type_id OR type_id_1`，也不把排除 id 写进 SQL
     *
     * @return array<int, int>|null ：vod 的 `wd` 经 Meili 召回时的 id（按相关度）；其余情形 null
     */
    private function applyListFilters(string $entity, $q, array $args, bool $splitCategory = false): ?array
    {
        if ($entity !== 'topic') {
            $typeId = (int) ($args['type'] ?? 0);
            if ($typeId > 0 && !$splitCategory) {
                if (in_array($entity, ['vod', 'art', 'manga'], true)) {
                    $q->where(static function ($sub) use ($typeId): void {
                        $sub->where('type_id', $typeId)->whereOr('type_id_1', $typeId);
                    });
                } else {
                    $q->where('type_id', $typeId);
                }
            }
        }

        $ids = (string) ($args['ids'] ?? '');
        if ($ids !== '' && $ids !== 'all') {
            $idList = array_values(array_filter(array_map('intval', explode(',', $ids)), static fn (int $id): bool => $id > 0));
            if ($idList !== []) {
                $q->whereIn('id', $idList);
            }
        }

        $not = (string) ($args['not'] ?? '');
        if ($not !== '' && !$splitCategory) {
            $notIds = array_values(array_filter(array_map('intval', explode(',', $not)), static fn (int $id): bool => $id > 0));
            if ($notIds !== []) {
                $q->whereNotIn('id', $notIds);
            }
        }

        if ($entity === 'vod') {
            return $this->applyVodMacListFilters($q, $args);
        }

        if ($entity === 'art') {
            $letter = trim((string) ($args['letter'] ?? ''));
            if ($letter !== '') {
                $q->where('letter', $letter);
            }
            $wd = trim((string) ($args['wd'] ?? ''));
            if ($wd !== '') {
                $q->where(static function ($sub) use ($wd): void {
                    $sub->whereLike('name', '%' . $wd . '%')->whereOr('author', 'like', '%' . $wd . '%');
                });
            }
        }

        if ($entity === 'manga' || $entity === 'website') {
            $letter = trim((string) ($args['letter'] ?? ''));
            if ($letter !== '') {
                $q->where('letter', $letter);
            }
            $wd = trim((string) ($args['wd'] ?? ''));
            if ($wd !== '') {
                $q->where(static function ($sub) use ($wd, $entity): void {
                    $sub->whereLike('name', '%' . $wd . '%');
                    if ($entity === 'manga') {
                        $sub->whereOr('author', 'like', '%' . $wd . '%');
                    } else {
                        $sub->whereOr('en', 'like', '%' . $wd . '%');
                    }
                });
            }
        }

        if ($entity === 'actor' || $entity === 'role') {
            if ($entity === 'actor') {
                $area = trim((string) ($args['area'] ?? ''));
                if ($area !== '') {
                    $q->where('area', $area);
                }
            }
            $letter = trim((string) ($args['letter'] ?? ''));
            if ($letter !== '') {
                $q->where('letter', $letter);
            }
            $wd = trim((string) ($args['wd'] ?? ''));
            if ($wd !== '') {
                $q->where(function ($sub) use ($wd): void {
                    $sub->whereLike('name', '%' . $wd . '%')->whereOr('en', 'like', '%' . $wd . '%');
                });
            }
        }

        return null;
    }


    /**
     * 是否为界面语言码（`config/lang.php` `allow_lang_list` 天花板），与影片语种（国语/粤语等）区分。
     */
    private static function isUiLangCode(string $lang): bool
    {
        if ($lang === '') {
            return false;
        }

        return in_array($lang, (array) Config::get('lang.allow_lang_list', []), true);
    }

    /**
     * PB `mac_vod()` 筛选参数（对齐 {@see \app\common\service\VodPublicService::buildList()}）。
     *
     * ：`wd` 照 v10 `MeilisearchListBridge::applyForVod()` 先走 Meili 召回（`tag`/`class`/`actor`/`director`
     * 下推为 filter），成功时用 `id IN (召回)` 并交回召回 id 供调用方按相关度排序；未开启 / 熔断中 / 失败 /
     * `search_only_wd=1` 且带文本筛选时回退原来的 `name LIKE`。
     *
     * @param \think\db\Query     $q
     * @param array<string, mixed> $args
     *
     * @return array<int, int>|null 召回 id（按相关度）；未走 Meili 时 null
     */
    private function applyVodMacListFilters($q, array $args): ?array
    {
        $query = [];
        foreach (['area', 'year', 'state', 'version', 'letter', 'class', 'tag', 'wd', 'level'] as $key) {
            $v = trim((string) ($args[$key] ?? ''));
            if ($v !== '' && $v !== '0') {
                $query[$key] = $v;
            }
        }
        $lang = trim((string) ($args['lang'] ?? ($args['vod_lang'] ?? '')));
        // 界面语言九码（路由 :lang）不得写入 vod_lang，否则前缀路径下列表查空。
        if ($lang !== '' && $lang !== '0' && !self::isUiLangCode($lang)) {
            $query['vod_lang'] = $lang;
        }

        $filters = ContentListFilters::common($query, true, [
            'area'     => 'area',
            'vod_lang' => 'lang',
            'state'    => 'state',
            'version'  => 'version',
        ]);
        ContentListFilters::apply($q, $filters);

        $class = $query['class'] ?? '';
        if ($class !== '') {
            $q->whereRaw(
                'EXISTS (SELECT 1 FROM content_class INNER JOIN class ON class.id = content_class.class_id WHERE content_class.mid = 1 AND content_class.rid = vod.id AND class.name = ?)',
                [$class],
            );
        }

        $tag = $query['tag'] ?? '';
        if ($tag !== '') {
            $q->whereRaw(
                'EXISTS (SELECT 1 FROM content_tag INNER JOIN tag ON tag.id = content_tag.tag_id WHERE content_tag.mid = 1 AND content_tag.rid = vod.id AND tag.name = ?)',
                [$tag],
            );
        }

        $wd       = $query['wd'] ?? '';
        $actor    = trim((string) ($args['actor'] ?? ''));
        $director = trim((string) ($args['director'] ?? ''));
        $recalled = null;
        if ($wd !== '') {
            $recalled = $this->meili->recall(MeiliMid::VOD, $wd, [
                'tags'      => $tag      !== '' ? [$tag] : [],
                'classes'   => $class    !== '' ? [$class] : [],
                'actors'    => $actor    !== '' ? [$actor] : [],
                'directors' => $director !== '' ? [$director] : [],
            ], $tag !== '' || $class !== '' || $actor !== '' || $director !== '');
            if ($recalled !== null) {
                $q->whereIn('id', $recalled === [] ? [0] : $recalled);
            } else {
                $q->whereLike('name', '%' . addcslashes($wd, "%_\\") . '%');
            }
        }

        $level = $query['level'] ?? '';
        if ($level !== '' && !isset($filters['in:level'])) {
            $q->where('level', (int) $level);
        }

        if ($actor !== '') {
            $like = '%' . addcslashes($actor, "%_\\") . '%';
            $q->whereRaw(
                'EXISTS (SELECT 1 FROM vod_person WHERE vod_person.vod_id = vod.id AND vod_person.role = 1 AND vod_person.name LIKE ?)',
                [$like],
            );
        }

        if ($director !== '') {
            $like = '%' . addcslashes($director, "%_\\") . '%';
            $q->whereRaw(
                'EXISTS (SELECT 1 FROM vod_person WHERE vod_person.vod_id = vod.id AND vod_person.role = 2 AND vod_person.name LIKE ?)',
                [$like],
            );
        }

        return $recalled;
    }

    private function visibleQuery(string $entity): \think\db\Query
    {
        /** @var \think\db\Query $q */
        $q = Db::name($entity);
        $q->where('status', 1);
        if ($entity !== 'gbook') {
            $q->whereNull('recycled_at');
        }

        // ：禁用分类（含父分类禁用的子分类）下的视频/文章/漫画不进 mac_vod/mac_art/mac_manga 区块，同 #1700 公开服务。
        return $this->typeVisibility->excludeDisabledFor($entity, $q);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    /**
     * 评论列表每页条数：模板给的 `num` 优先，否则读后台「评论 → 默认分页」（`config.comment.pagesize`）。
     * 上限与 `CommentService::list()` 一致取 100（`CommentListValidate` 的 `per_page` 上限），
     * 后台可把 pagesize 配到 100，组件写死 50 会让设置看着生效、实际被截断。
     *
     * @param array<string, mixed> $args
     */
    private function commentPageSize(array $args): int
    {
        if (isset($args['num']) && (int) $args['num'] > 0) {
            return max(1, min(100, (int) $args['num']));
        }

        return max(1, min(100, (int) ($this->config->get('comment')['pagesize'] ?? 20)));
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function fetchCommentList(array $args): array
    {
        $args   = $this->coerceTwigNumericArgs($args);
        $mid    = (int) ($args['mid'] ?? 0);
        $rid    = (int) ($args['rid'] ?? 0);
        $num    = $this->commentPageSize($args);
        $paging = !empty($args['paging']) && ($args['paging'] === true || $args['paging'] === 1 || $args['paging'] === 'yes');
        $page   = $paging ? max(1, (int) ($args['page'] ?? input('page', 1))) : 1;
        $half   = isset($args['half']) ? (int) $args['half'] : 5;

        if ($mid < 1 || $rid < 1) {
            return [
                'code'  => 1,
                'list'  => [],
                'page'  => $page,
                'limit' => $num,
                'total' => 0,
            ];
        }

        $q = Db::name('comment')->where(['mid' => $mid, 'rid' => $rid, 'pid' => 0, 'status' => 1]);
        if ($paging) {
            $total  = (int) (clone $q)->count();
            $offset = ($page - 1) * $num;
            $rows   = (clone $q)->order('created_at', 'desc')->order('id', 'desc')->limit($offset, $num)->select()->toArray();
        } else {
            $total = 0;
            $rows  = $q->order('created_at', 'desc')->order('id', 'desc')->limit($num)->select()->toArray();
        }

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->toLegacyCommentRow($row);
        }

        $result = [
            'code'  => 1,
            'list'  => $list,
            'page'  => $page,
            'limit' => $num,
        ];
        if ($paging) {
            $result['total']     = $total;
            $result['pagecount'] = (int) ceil(max(1, $total) / $num);
            $result['pageurl']   = $this->buildPageUrl((string) ($args['pageurl'] ?? 'comment/index'), $args + ['num' => $num]);
            $result['half']      = $half;
        }

        return $result;
    }

    private function v10Urls(): V10UrlBuilder
    {
        return $this->v10UrlBuilder;
    }

    /**
     * 键的默认中文。与前台 mac-theme-runtime.js 的加载顺序一致：先读默认主题的 strings_zh，
     * 再叠加 kit 的 strings_zh（kit 包只放默认包没有的键与要覆盖的键）。
     */
    private function pbZhString(string $key): ?string
    {
        static $map = null;
        if ($map === null) {
            $map   = [];
            $files = [
                rtrim(root_path(), '/\\') . '/public/theme/default/asset/language/strings_zh.properties',
                PageBuilderKitPaths::kitRoot() . '/shared/language/strings_zh.properties',
            ];
            foreach ($files as $file) {
                if (!is_readable($file)) {
                    continue;
                }
                foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                    if ($line[0] === '#' || $line[0] === '!' || !str_contains($line, '=')) {
                        continue;
                    }
                    [$k, $v]       = explode('=', $line, 2);
                    $map[trim($k)] = trim($v);
                }
            }
        }

        return $map[$key] ?? null;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function fetchGbookList(array $args): array
    {
        $args = $this->coerceTwigNumericArgs($args);
        // 模板显式 `num` 优先；否则跟 `config.gbook.pagesize`（后台「留言 → 默认分页」），
        // 与 `Gbook::index()` / `GbookService::list()` 同一口径，上限 100 同该配置。
        $num = isset($args['num']) && (int) $args['num'] > 0
            ? max(1, min(100, (int) $args['num']))
            : max(1, min(100, (int) ($this->config->get('gbook')['pagesize'] ?? 20)));
        $paging = !empty($args['paging']) && ($args['paging'] === true || $args['paging'] === 1 || $args['paging'] === 'yes');
        $page   = $paging ? max(1, (int) input('page', 1)) : 1;
        $half   = isset($args['half']) ? (int) $args['half'] : 5;

        $q = $this->visibleQuery('gbook');
        if ($paging) {
            $total  = (int) (clone $q)->count();
            $offset = ($page - 1) * $num;
            $rows   = (clone $q)->order('id', 'desc')->limit($offset, $num)->select()->toArray();
        } else {
            $total = 0;
            $rows  = $q->order('id', 'desc')->limit($num)->select()->toArray();
        }

        $list    = [];
        $userIds = [];
        foreach ($rows as $row) {
            $userIds[] = (int) ($row['user_id'] ?? 0);
        }
        $portraits = LegacyUserPortrait::forUserIds($userIds);
        foreach ($rows as $row) {
            $item                  = $this->toLegacyGbookRow($row);
            $uid                   = (int) ($row['user_id'] ?? 0);
            $item['user_id']       = $uid;
            $item['user_portrait'] = $uid > 0 ? (string) ($portraits[$uid] ?? '') : '';
            $list[]                = $item;
        }

        $result = [
            'code'  => 1,
            'list'  => $list,
            'page'  => $page,
            'limit' => $num,
        ];
        if ($paging) {
            $result['total']     = $total;
            $result['pagecount'] = (int) ceil($total / $num);
            $result['pageurl']   = $this->buildPageUrl((string) ($args['pageurl'] ?? 'gbook/index'), ['num' => $num] + $args);
            $result['half']      = $half;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toLegacyCommentRow(array $row): array
    {
        return [
            'comment_id'      => (int) ($row['id'] ?? 0),
            'comment_mid'     => (int) ($row['mid'] ?? 0),
            'comment_rid'     => (int) ($row['rid'] ?? 0),
            'comment_pid'     => (int) ($row['pid'] ?? 0),
            'comment_name'    => (string) ($row['name'] ?? ''),
            'comment_content' => (string) ($row['content'] ?? ''),
            'comment_time'    => $this->rowTimestamp($row['created_at'] ?? null),
            'user_id'         => (int) ($row['user_id'] ?? 0),
            'comment_up'      => (int) ($row['up'] ?? 0),
            'comment_down'    => (int) ($row['down'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toLegacyGbookRow(array $row): array
    {
        $created = $row['created_at'] ?? null;
        $replied = $row['replied_at'] ?? null;

        return [
            'gbook_id'         => (int) ($row['id'] ?? 0),
            'gbook_name'       => (string) ($row['name'] ?? ''),
            'gbook_content'    => (string) ($row['content'] ?? ''),
            'gbook_reply'      => (string) ($row['reply'] ?? ''),
            'gbook_time'       => $this->rowTimestamp($created),
            'gbook_reply_time' => $this->rowTimestamp($replied),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toLegacyVodRow(array $row): array
    {
        $updated = $row['updated_at'] ?? null;
        $created = $row['created_at'] ?? null;

        return [
            'vod_id'        => (int) ($row['id'] ?? 0),
            'vod_name'      => (string) ($row['name'] ?? ''),
            'vod_en'        => (string) ($row['en'] ?? ''),
            'vod_pic'       => (string) ($row['pic'] ?? ''),
            'vod_pic_slide' => (string) ($row['pic_slide'] ?? ''),
            'vod_remarks'   => (string) ($row['remarks'] ?? ''),
            'vod_score'     => (float) ($row['score'] ?? 0),
            'vod_hits'      => (int) ($row['hits'] ?? 0),
            'type_id'       => (int) ($row['type_id'] ?? 0),
            'vod_time'      => $this->rowTimestamp($updated),
            'vod_time_add'  => $this->rowTimestamp($created),
        ];
    }

    /**
     * ：v10 `mac_vod` 列表行是 `mac_vod` 整行加 `type`（`model/Vod.php:83` `$list[$k]['type'] = $type_list[$v['type_id']]`）。
     * kit 卡片读的时长、年份、地区、扩展分类、完结、分类名（`shared/vod_card.twig`、`rank/rank_card`、`list/content_feed`），
     * 以及短视频竖滑取首个播放地址用的 `vod_play_url`（`play/np2_short_feed`，v10 的 `$$$`/`#`/`$` 串）
     * 按 v10 列名补上，取值口径与旧接口同一份（{@see LegacyContentRows}，扩展分类等关联按整块批量查）。
     *
     * @param array<int, array<string, mixed>> $rows v11 `vod` 行
     * @param array<int, array<string, mixed>> $list {@see toLegacyVodRow()} 的结果，与 `$rows` 一一对应
     *
     * @return array<int, array<string, mixed>>
     */
    private function withVodListExtras(array $rows, array $list): array
    {
        if ($rows === []) {
            return $list;
        }
        $extras = $this->contentRows->rows('vod', $rows, self::VOD_LIST_EXTRA_FIELDS);
        $types  = $this->legacy->typeList();
        foreach ($list as $i => $item) {
            $type             = $types[(int) $item['type_id']] ?? null;
            $list[$i]         = $item + $extras[$i];
            $list[$i]['type'] = $type;
            // v10 列表行没有顶层 `type_name`，kit 部分组件写成 `vo.type_name`，同值补上
            $list[$i]['type_name'] = is_array($type) ? (string) ($type['type_name'] ?? '') : '';
            // 卡片 VIP 专享角标（`shared/vod_paytag.twig`）读它；不加则 VIP 专享片永远不显示角标
            $list[$i]['type_is_vip_exclusive'] = $this->legacy->isVipExclusive((int) $item['type_id']);
        }

        return $list;
    }

    /**
     * art 卡片角标：`art_points` 按 art 当前计价口径算（`art_points_type=0` 取 `points_detail`，
     * 否则取 `points`，与 {@see ContentUnlockService::resolvePrice()} 同一份），再补分类 VIP 专享。
     *
     * @param array<int, array<string, mixed>> $rows v11 `art` 行
     * @param array<int, array<string, mixed>> $list {@see toLegacyArtRow()} 的结果
     *
     * @return array<int, array<string, mixed>>
     */
    private function withArtListExtras(array $rows, array $list): array
    {
        return $this->withPaytagExtras('art', $rows, $list);
    }

    /**
     * manga 卡片角标：口径同 {@see withArtListExtras()}（`manga_points_type`）。
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $list
     *
     * @return array<int, array<string, mixed>>
     */
    private function withMangaListExtras(array $rows, array $list): array
    {
        return $this->withPaytagExtras('manga', $rows, $list);
    }

    /**
     * @param 'art'|'manga'                    $mid
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $list
     *
     * @return array<int, array<string, mixed>>
     */
    private function withPaytagExtras(string $mid, array $rows, array $list): array
    {
        if ($rows === []) {
            return $list;
        }
        $prefix = $mid . '_';
        foreach ($list as $i => $item) {
            $row = $rows[$i] ?? [];
            // 卡片只做展示：这里只算「标多少」，不判定登录/会员是否已解锁（锁态在详情/阅读页处理）
            $list[$i][$prefix . 'points']      = $this->contentUnlock->resolvePrice($mid, 'view', $row);
            $list[$i]['type_is_vip_exclusive'] = $this->legacy->isVipExclusive((int) ($item['type_id'] ?? 0));
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toLegacyArtRow(array $row): array
    {
        $typeId    = (int) ($row['type_id'] ?? 0);
        $typeName  = '';
        $topTypeId = (int) ($row['type_id_1'] ?? 0);
        $topName   = '';
        if ($typeId > 0) {
            $types    = $this->typeList();
            $typeName = (string) ($types[$typeId]['type_name'] ?? '');
            $pid      = (int) ($types[$typeId]['type_pid'] ?? 0);
            if ($pid > 0 && isset($types[$pid])) {
                $topTypeId = $pid;
                $topName   = (string) ($types[$pid]['type_name'] ?? '');
            } else {
                $topTypeId = $typeId;
                $topName   = $typeName;
            }
        }

        $blurb = self::resolveArtBlurb(
            (string) ($row['blurb'] ?? ''),
            (string) ($row['content'] ?? ''),
        );

        return [
            'art_id'        => (int) ($row['id'] ?? 0),
            'art_name'      => (string) ($row['name'] ?? ''),
            'art_en'        => (string) ($row['en'] ?? ''),
            'art_pic'       => (string) ($row['pic'] ?? ''),
            'art_author'    => (string) ($row['author'] ?? ''),
            'art_blurb'     => $blurb,
            'art_remarks'   => (string) ($row['remarks'] ?? ''),
            'art_hits'      => (int) ($row['hits'] ?? 0),
            'art_hits_week' => (int) ($row['hits_week'] ?? 0),
            'art_score'     => (float) ($row['score'] ?? 0),
            'art_level'     => (int) ($row['level'] ?? 0),
            'art_time'      => $this->rowTimestamp($row['updated_at'] ?? null),
            'type_id'       => $typeId,
            'type_name'     => $typeName,
            'type_id_1'     => $topTypeId,
            'type_name_1'   => $topName,
        ];
    }

    /**
     * 简介为空时从正文去 HTML 标签后截取前 $maxChars 字兜底，避免卡片列表空白或全是“暂无简介”。
     */
    private static function resolveArtBlurb(string $blurb, string $content, int $maxChars = 80): string
    {
        $trimmed = trim((string) preg_replace('/[\s\x{00A0}\x{3000}]+/u', ' ', $blurb));
        if ($trimmed !== '') {
            return $trimmed;
        }
        if (trim($content) === '') {
            return '';
        }

        // 先截取前 4000 字符，避免对超长小说全文做正则和实体解码
        $slice = mb_substr($content, 0, 4000, 'UTF-8');
        $slice = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $slice);
        $slice = str_replace('$$$', ' ', $slice);
        $plain = html_entity_decode(strip_tags($slice), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = trim((string) preg_replace('/[\s\x{00A0}\x{3000}]+/u', ' ', $plain));

        if ($plain === '') {
            return '';
        }

        if (mb_strlen($plain, 'UTF-8') > $maxChars) {
            return rtrim(mb_substr($plain, 0, $maxChars, 'UTF-8')) . '…';
        }

        return $plain;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toLegacyMangaRow(array $row): array
    {
        $chapterCount = (int) ($row['_chapter_count'] ?? 0);

        return [
            'manga_id'            => (int) ($row['id'] ?? 0),
            'manga_name'          => (string) ($row['name'] ?? ''),
            'manga_en'            => (string) ($row['en'] ?? ''),
            'manga_pic'           => (string) ($row['pic'] ?? ''),
            'manga_pic_slide'     => (string) ($row['pic_slide'] ?? ''),
            'manga_remarks'       => MangaPublicService::remarksAlignedWithChapterCount((string) ($row['remarks'] ?? ''), $chapterCount),
            'manga_serial'        => (string) ($row['serial'] ?? ''),
            'manga_total'         => (int) ($row['total'] ?? 0),
            'manga_chapter_count' => $chapterCount,
            'manga_sub'           => (string) ($row['sub'] ?? ''),
            'manga_score'         => (float) ($row['score'] ?? 0),
            'manga_year'          => (int) ($row['year'] ?? 0),
            'manga_area'          => (string) ($row['area'] ?? ''),
            'manga_hits'          => (int) ($row['hits'] ?? 0),
            'manga_hits_week'     => (int) ($row['hits_week'] ?? 0),
            'manga_hits_month'    => (int) ($row['hits_month'] ?? 0),
            'manga_class'         => (string) ($row['class'] ?? ''),
            'type_id'             => (int) ($row['type_id'] ?? 0),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function attachMangaChapterCounts(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);

        $counts = MangaPublicService::chapterCountsByMangaIds($ids);

        foreach ($rows as &$row) {
            $row['_chapter_count'] = $counts[(int) $row['id']] ?? 0;
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toLegacyTopicRow(array $row): array
    {
        return [
            'topic_id'   => (int) ($row['id'] ?? 0),
            'topic_name' => (string) ($row['name'] ?? ''),
            'topic_en'   => (string) ($row['en'] ?? ''),
            'topic_sub'  => (string) ($row['sub'] ?? ''),
            'topic_pic'  => (string) ($row['pic'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toLegacyActorRow(array $row): array
    {
        $updated = $row['updated_at'] ?? null;

        return [
            'actor_id'    => (int) ($row['id'] ?? 0),
            'actor_name'  => (string) ($row['name'] ?? ''),
            'actor_en'    => (string) ($row['en'] ?? ''),
            'actor_pic'   => (string) ($row['pic'] ?? ''),
            'actor_area'  => (string) ($row['area'] ?? ''),
            'actor_blood' => (string) ($row['blood'] ?? ''),
            'type_id'     => (int) ($row['type_id'] ?? 0),
            'actor_time'  => $this->rowTimestamp($updated),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toLegacyRoleRow(array $row): array
    {
        $updated = $row['updated_at'] ?? null;

        return [
            'role_id'      => (int) ($row['id'] ?? 0),
            'role_rid'     => (int) ($row['vod_id'] ?? 0),
            'role_name'    => (string) ($row['name'] ?? ''),
            'role_en'      => (string) ($row['en'] ?? ''),
            'role_pic'     => (string) ($row['pic'] ?? ''),
            'role_actor'   => (string) ($row['actor_name'] ?? ''),
            'role_remarks' => (string) ($row['remarks'] ?? ''),
            'type_id'      => (int) ($row['type_id'] ?? 0),
            'role_time'    => $this->rowTimestamp($updated),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toLegacyWebsiteRow(array $row): array
    {
        $updated = $row['updated_at'] ?? null;
        $pic     = (string) ($row['pic'] ?? '');
        $logo    = (string) ($row['logo'] ?? $pic);

        return [
            'website_id'    => (int) ($row['id'] ?? 0),
            'website_name'  => (string) ($row['name'] ?? ''),
            'website_en'    => (string) ($row['en'] ?? ''),
            'website_pic'   => $pic,
            'website_logo'  => $logo,
            'website_blurb' => (string) ($row['blurb'] ?? ''),
            'website_jump'  => (string) ($row['jump_url'] ?? ''),
            'type_id'       => (int) ($row['type_id'] ?? 0),
            'website_time'  => $this->rowTimestamp($updated),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function toLegacyLiveRow(array $row): array
    {
        $urlRaw = (string) ($row['live_url'] ?? $row['url'] ?? '');

        return [
            'live_id'   => (int) ($row['id'] ?? 0),
            'live_name' => (string) ($row['name'] ?? ''),
            'live_sub'  => (string) ($row['sub'] ?? ''),
            'live_pic'  => (string) ($row['pic'] ?? ''),
            'cate_id'   => (int) ($row['cate_id'] ?? 0),
            'urls'      => LegacyLiveApiService::parseUrlList($urlRaw),
        ];
    }

    /**
     * @param mixed $value
     */
    private function rowTimestamp($value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }

        $ts = strtotime((string) $value);

        return $ts !== false ? $ts : 0;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{code: int, msg: string, page: int, limit: int, total: int, list: list<array<string, string>>}
     */
    private function macExtendFacet(string $field, string $valueKey, array $args): array
    {
        $args   = $this->coerceTwigNumericArgs($args);
        $tid    = (int) ($args['tid'] ?? 0);
        $mid    = (int) ($args['mid'] ?? 0);
        $values = [];

        if ($tid > 0) {
            $lang   = (string) ($this->config->get('lang')['default'] ?? 'zh-Hans');
            $extend = $this->types->effectiveExtend($tid, $lang)['extend'];
            if (is_array($extend) && isset($extend[$field]) && is_array($extend[$field])) {
                $values = array_values(array_map('strval', $extend[$field]));
            }
        } else {
            $values = $this->globalExtendValues($field, $mid);
        }

        $order = isset($args['order']) && (string) $args['order'] === 'desc' ? 'desc' : 'asc';
        if ($order === 'desc') {
            $values = array_reverse($values);
        }

        $start = max(0, abs((int) ($args['start'] ?? 0)));
        $limit = (int) ($args['num'] ?? 0);
        if ($limit <= 0) {
            $limit = count($values) > 0 ? count($values) : 20;
        }
        if ($start > 0) {
            --$start;
        }

        $list = [];
        foreach ($values as $k => $value) {
            if ($k >= $start && $k < $limit) {
                $list[] = [$valueKey => $value];
            }
        }

        return $this->macExtendListEnvelope($list, $limit);
    }

    /**
     * 键沿用 OptionsService::get() 原样返回（调用方按键做 start/num 区间筛选，不重排）。
     *
     * @return array<int, string>
     */
    private function globalExtendValues(string $field, int $mid): array
    {
        if ($field === 'class') {
            if ($mid === 2) {
                return $this->options->get('art_class');
            }

            return $this->options->get('vod_class');
        }

        $map = [
            'area'    => 'vod_area',
            'lang'    => 'vod_lang',
            'year'    => 'vod_year',
            'state'   => 'vod_state',
            'version' => 'vod_version',
        ];
        if (!isset($map[$field])) {
            return [];
        }

        return $this->options->get($map[$field]);
    }

    /**
     * @param list<array<string, string>> $list
     *
     * @return array{code: int, msg: string, page: int, limit: int, total: int, list: list<array<string, string>>}
     */
    private function macExtendListEnvelope(array $list, int $limit): array
    {
        $list = array_values(array_filter($list));

        return [
            'code'  => 1,
            'msg'   => 'data_list',
            'page'  => 1,
            'limit' => $limit,
            'total' => count($list),
            'list'  => $list,
        ];
    }

    /**
     * @param array<string, mixed> $lp
     *
     * @return array<string, mixed>
     */
    private function coerceTwigNumericArgs(array $lp): array
    {
        foreach (['num', 'start', 'half', 'type', 'page'] as $key) {
            if (!isset($lp[$key]) || $lp[$key] === '') {
                continue;
            }
            if (is_object($lp[$key])) {
                $obj      = $lp[$key];
                $lp[$key] = method_exists($obj, '__toString') ? $obj->__toString() : '0';
            }
            if (is_numeric($lp[$key])) {
                $lp[$key] = (int) $lp[$key];
            }
        }

        return $lp;
    }
}
