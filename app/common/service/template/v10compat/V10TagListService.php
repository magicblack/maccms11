<?php

declare(strict_types=1);

namespace app\common\service\template\v10compat;

use app\common\cache\SingleFlight;
use app\common\model\TypeI18n;
use app\common\service\ConfigService;
use app\common\service\DataCache;
use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\legacyapi\LegacyContentRows;
use app\common\service\OptionsService;
use app\common\service\PopedomFilterService;
use app\common\service\search\MeiliSearchGateway;
use app\common\service\TypeVisibilityService;
use app\common\service\user\LegacyUserPortrait;
use app\common\service\VodTypeListQuery;
use app\common\util\CacheKey;
use app\common\util\ContentListRandom;
use app\common\util\GbookText;
use think\db\Query;
use think\facade\Db;

/**
 * v10 模板列表标签（`{maccms:vod}` 等）的取数。
 *
 * 逐个照 v10 各模型的 `listCacheData()`（maccms10 `application/common/model/Vod.php:140-640`，Art/Manga/Actor/Role/Topic/Website/
 * Type/Comment/Gbook/Link 同形，`Extend.php` 的 area/lang/… 字典）：参数缺省值、`by`/`order` 白名单、`start` 从 1 起、`type` 含子分类、
 * `paging=yes` 时读地址栏参数并算分页。查询条件用 v10 列名经 {@see LegacyContentRows::column()} 换成 v11 列；返回的行是 v10 列名
 * （{@see LegacyContentRows::rows()}），内容行另带 `type`/`type_1`/`group`/`type_is_vip_exclusive`（v10 `listData()`）。
 *
 * 可见性同 v10：`*_status = 1`；v11 多一个回收站（`recycled_at`），回收站里的内容 v10 也看不到（v10 `mergeRecycleWhere()`）。
 *
 * type/comment/gbook/role 照 v10：type 按会员组隐藏、按页面语言覆盖译文、`not` 覆盖 `ids`；comment/gbook 行带
 * `user_portrait`，正文照 `mac_restore_htmlfilter` 还原（{@see self::restoreText()}），comment 另带 `sub`（楼中楼）与 `data`（所属内容）；
 * role 进 {@see self::V10_STRICT}，行带 `data`（所属影片）。comment 的页面变量覆盖在 {@see \app\common\twig\V10CompatExtension::list()}。
 *
 * art/manga/actor/topic 逐条照各自 v10 `listCacheData()`：`start>1` 才减一、ids/not/rel 后写覆盖、
 * `typenot` 覆盖 `type`、各自的 `wd` 列与地址栏覆盖集合、art/manga 非数字 `rel` 与会员组隐藏分类、actor `name` 精确、topic `class` 查 `topic_type`、
 * `wd` 走 Meilisearch 时按召回顺序输出。vod/website 同样逐条照 v10：vod `start>0`、`typenot` 与 `type` 取差集、`wd` 另搜
 * `search.match_vod` 勾的列/标签/演职员；website `name` 精确、`wd` 搜 name/en、不读地址栏 `tid`。各类共用：hits* 两段式运算符白名单
 * （{@see self::hitsFilter()}）、`paging=yes` 时地址栏文本参数按 `search.search_len` 截断（v10 `mac_search_len_check()`）。
 */
final class V10TagListService
{
    /** 内容类标签：表名、`by` 白名单（v10 各模型 `in_array($by, …)`）。 */
    private const CONTENT = [
        'vod'     => ['id', 'time', 'time_add', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month', 'up', 'down', 'level', 'rnd'],
        'art'     => ['id', 'time', 'time_add', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month', 'up', 'down', 'level', 'rnd'],
        'manga'   => ['id', 'time', 'time_add', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month', 'up', 'down', 'level', 'rnd'],
        'actor'   => ['id', 'time', 'time_add', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month', 'up', 'down', 'level', 'rnd', 'in'],
        'role'    => ['id', 'time', 'time_add', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month', 'up', 'down', 'level', 'rnd', 'sort'],
        'topic'   => ['id', 'time', 'time_add', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month', 'up', 'down', 'level', 'rnd'],
        'website' => ['id', 'time', 'time_add', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month', 'up', 'down', 'level', 'rnd', 'in', 'referer', 'referer_day', 'referer_week', 'referer_month'],
    ];

    /** 带分类（`type_id`）的内容。 */
    private const TYPED = ['vod', 'art', 'manga', 'actor', 'website'];

    /** `in` 过滤：v10 参数名 => v10 列后缀。 */
    private const IN_FILTERS = ['level' => 'level', 'year' => 'year', 'area' => 'area', 'lang' => 'lang', 'state' => 'state', 'version' => 'version', 'tv' => 'tv', 'sex' => 'sex', 'starsign' => 'starsign', 'blood' => 'blood'];

    /** `paging=yes` 时从地址栏覆盖的参数（v10 `listCacheData()` 的 `if(!empty($param[...]))` 段）。 */
    private const PAGING_PARAMS = ['level', 'ids', 'area', 'lang', 'tag', 'class', 'state', 'letter', 'version', 'actor', 'director', 'wd', 'name', 'by', 'order', 'sex', 'starsign', 'blood'];

    /**
     * ：照各自 v10 `listCacheData()` 取数的内容类型。值：`paging` = `paging=yes` 时地址栏覆盖的参数（不含 `page`，`tid` 单列），
     * `tid` = 是否读地址栏 `tid`，`wd` = `wd` 匹配的 v11 列（art/manga 另加 `search.match_*` 勾的列），`in` = 逗号 IN 的属性，`eq` = 等值属性，
     * `rel` = 是否认 `rel`，`popedom` = 是否按会员组隐藏分类，`text` = 认 name/tag/class 中哪些（`search_only_wd` 判断用），
     * `start0` = `start>0` 就减一（v10 Vod，其余 `>1`），`notOverrides` = `typenot` 覆盖 `type`（否则取差集），`nameIn` = `name` 精确 IN（否则 LIKE 任一）。
     *
     * @var array<string, array{paging: list<string>, tid: bool, wd: list<string>, in: list<string>, eq: list<string>, rel: bool, popedom: bool, text: list<string>, start0: bool, notOverrides: bool, nameIn: bool}>
     */
    private const V10_STRICT = [
        'vod'     => ['paging' => ['level', 'ids', 'year', 'area', 'lang', 'tag', 'class', 'state', 'letter', 'version', 'actor', 'director', 'wd', 'name', 'by', 'order'], 'tid' => true, 'wd' => ['name'], 'in' => ['year', 'area', 'lang', 'state', 'version', 'tv'], 'eq' => [], 'rel' => true, 'popedom' => true, 'text' => ['name', 'tag', 'class', 'actor', 'director'], 'start0' => true, 'notOverrides' => false, 'nameIn' => false],
        'art'     => ['paging' => ['ids', 'level', 'letter', 'wd', 'name', 'tag', 'class', 'by', 'order'], 'tid' => true, 'wd' => ['name'], 'in' => [], 'eq' => [], 'rel' => true, 'popedom' => true, 'text' => ['name', 'tag', 'class'], 'start0' => false, 'notOverrides' => true, 'nameIn' => false],
        'manga'   => ['paging' => ['ids', 'level', 'letter', 'wd', 'name', 'tag', 'class', 'by', 'order'], 'tid' => true, 'wd' => ['name'], 'in' => [], 'eq' => [], 'rel' => true, 'popedom' => true, 'text' => ['name', 'tag', 'class'], 'start0' => false, 'notOverrides' => true, 'nameIn' => false],
        'actor'   => ['paging' => ['ids', 'level', 'letter', 'sex', 'area', 'starsign', 'blood', 'wd', 'by', 'order'], 'tid' => false, 'wd' => ['name', 'en'], 'in' => ['area', 'starsign', 'blood'], 'eq' => ['sex'], 'rel' => false, 'popedom' => false, 'text' => ['name'], 'start0' => false, 'notOverrides' => true, 'nameIn' => true],
        'topic'   => ['paging' => ['ids', 'level', 'letter', 'wd', 'tag', 'class', 'by', 'order'], 'tid' => false, 'wd' => ['name', 'en', 'sub'], 'in' => [], 'eq' => [], 'rel' => false, 'popedom' => false, 'text' => ['tag', 'class'], 'start0' => false, 'notOverrides' => true, 'nameIn' => false],
        'website' => ['paging' => ['ids', 'level', 'letter', 'area', 'lang', 'wd', 'name', 'tag', 'class', 'by', 'order'], 'tid' => false, 'wd' => ['name', 'en'], 'in' => ['area', 'lang'], 'eq' => [], 'rel' => false, 'popedom' => false, 'text' => ['name', 'tag', 'class'], 'start0' => false, 'notOverrides' => true, 'nameIn' => true],
        'role'    => ['paging' => ['rid', 'ids', 'level', 'letter', 'wd', 'by', 'order'], 'tid' => false, 'wd' => ['name', 'en'], 'in' => [], 'eq' => [], 'rel' => false, 'popedom' => false, 'text' => ['name', 'actor'], 'start0' => false, 'notOverrides' => true, 'nameIn' => true],
    ];

    /**
     * ：影片（`vod`）标签列表单飞锁的兜底 TTL，正常路径由 `finally` 主动释放。
     */
    private const VOD_LIST_LOCK_TTL_SECONDS = 10;

    /** v10 `Extend::*Data()` 字典标签 => `config.app.vod_extend_*` 键（`type_extend` 同名键）。 */
    private const EXTEND = ['area' => 'area', 'lang' => 'lang', 'year' => 'year', 'class' => 'class', 'version' => 'version', 'state' => 'state', 'letter' => 'letter'];

    public function __construct(
        private readonly LegacyContentRows $rows,
        private readonly LegacyApiSupport $support,
        private readonly OptionsService $options,
        private readonly V10UrlBuilder $urls,
        private readonly ConfigService $configService,
        private readonly CacheKey $cacheKey,
        private readonly DataCache $dataCache,
        private readonly SingleFlight $singleFlight,
        private readonly PopedomFilterService $popedomFilter,
        private readonly MeiliSearchGateway $meili,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
    }

    /**
     * @param array<string, mixed> $lp            标签属性（已求值）
     * @param array<string, mixed> $param         页面的 `$param`（地址栏参数，v10 `mac_param_url()`）
     * @param int                  $currentTypeId 当前页面分类（v10 `$GLOBALS['type_id']`，`type="current"` 用）
     * @param string|null          $lang          页面的内容语言（`{maccms:type}` 译文覆盖用，v10 `ContentLang::getCurrent()`）
     *
     * @return array<string, mixed> v10 `listCacheData()` 返回形状（`list`、`total`、`page`、`pagecount`、`limit`），另加 `paging`（分页参数，`paging=yes` 时）
     */
    public function list(string $kind, array $lp, array $param, int $currentTypeId, ?string $lang = null): array
    {
        $lp = array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $lp);

        return match (true) {
            isset(self::CONTENT[$kind]) => $this->contentCached($kind, $lp, $param, $currentTypeId, $lang),
            $kind === 'type'            => $this->types($lp, $param, $currentTypeId, $lang),
            $kind === 'comment'         => $this->comments($lp, $param),
            $kind === 'gbook'           => $this->gbooks($lp, $param),
            $kind === 'link'            => $this->links($lp),
            isset(self::EXTEND[$kind])  => $this->extend($kind, $lp, $currentTypeId),
            default                     => self::result([], 0, 1, 20),
        };
    }

    /**
     * ：内容列表照 v10 各模型 `listCacheData()` 走数据缓存（`app.cache_core` / `app.cache_time`，v11 为
     * `page_cache.core_enabled` / `data_ttl_seconds`）。TTL 取标签 `cachetime`，未写取全站数据缓存时长。
     * 影片（`vod`）另有  的**上限** 600 秒（`DataCache::VOD_PUBLIC_MAX_TTL_SECONDS`：采集入库不再
     * `bumpDomain('vod')`，公开数据最多晚 10 分钟；标签 `cachetime` / 全站时长更大也按 600）与未命中单飞。
     * `by=rnd` 不读不写（v10 `$use_rand ? null : Cache::get()`）；key 含影响结果的全部维度——
     * 标签参数、地址栏参数（仅 `paging=yes` 时生效）、当前分类、页面语言、会员组隐藏分类。
     * 缓存域与 `VodService`/`ArtService` 等共用 `<kind>`，后台写内容 `bumpDomain('<kind>')`、改分类
     * `bumpDomain('type')` + 内容域后立即失效。
     *
     * @param array<string, string> $lp
     * @param array<string, mixed>  $param
     *
     * @return array<string, mixed>
     */
    private function contentCached(string $kind, array $lp, array $param, int $currentTypeId, ?string $lang): array
    {
        $paging    = in_array($lp['paging'] ?? '', ['yes', 'no'], true) ? $lp['paging'] : 'no';
        $cacheTime = abs((int) ($lp['cachetime'] ?? 0));

        // 审核 P1：v10 `Vod.php:199-280` 先把地址栏参数覆盖到 `$by`，再在 :547 判定 `$use_rand`；
        // `paging=yes` 时 `?by=rnd` 同样「不读不写缓存」，否则会把一次随机结果缓存 1 小时，
        // 后续同 URL 请求拿到固定次序（v10 每次重新随机）。
        $by = (string) ($lp['by'] ?? '');
        if ($paging === 'yes' && isset($param['by']) && is_scalar($param['by']) && (string) $param['by'] !== '') {
            $by = (string) $param['by'];
        }
        if ($by === 'rnd') {
            return $this->content($kind, $lp, $param, $currentTypeId);
        }

        $keyLp = $lp;
        unset($keyLp['cachetime']);
        ksort($keyLp);
        $keyParam = $paging === 'yes' ? $param : [];
        ksort($keyParam);
        $hidden = $this->popedomFilter->hiddenTypeIds();
        sort($hidden);

        $parts = [
            'lp'     => $keyLp,
            'param'  => $keyParam,
            'type'   => $currentTypeId,
            'lang'   => (string) $lang,
            'hidden' => $hidden,
        ];
        // 结果还取决于 `search.match_vod`、Meili 开关等配置：v10 后台存配置走 `Cache::clear()`（全清），
        // v11 对应 `bumpDomain('config')`，把 `config` 域版本号拼进 key 才能让改配置后立即生效。
        $configVersion = $this->cacheKey->versions(['config'])['config'];
        // 审核 P2：地址栏参数含非法 UTF-8（如 `?wd=%FF`）时 `json_encode()` 返回 false，md5('') 会让
        // 不同查询共用同一个 key；用 JSON_INVALID_UTF8_SUBSTITUTE 保证 key 各维度可区分。
        $key    = $this->cacheKey->make($kind, (string) $lang, 'cfg:v' . $configVersion . ':v10tag:' . md5((string) json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)));
        $cached = $this->dataCache->get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $ttl = $cacheTime > 0 ? $cacheTime : null;

        //  第 1 条：影片标签列表这条查询（含 `wd` 的 LIKE、`type_id OR type_id_1` 及其
        // `think_count`）在线上是「全表扫描 + 并发叠加」，缓存未命中时只让一个请求去查库，其余等它写缓存。
        // `by=rnd` 在上面的早退分支已经走了，不读不写。TTL 用上面 #1871 的 600 秒上限。
        if ($kind !== 'vod' || !$this->dataCache->enabled()) {
            $res = $this->content($kind, $lp, $param, $currentTypeId);
            $this->dataCache->put($key, $res, $ttl);

            return $res;
        }

        // 锁 key 固定字符串 + 缓存 key 摘要（不经域版本号）：单飞的互斥范围是「同一份缓存 key」，
        // 与内容域 bump 无关，跟着域版本号失效会让并发等待者各自算出不同结论。
        $lockKey = 'v10tag:lock:' . md5($key);
        $token   = $this->singleFlight->acquire($lockKey, self::VOD_LIST_LOCK_TTL_SECONDS);
        if ($token === null) {
            // 等待方走 DataCache::getFresh()：与上面的 get() 同一层，缓存关闭时仍是未命中，
            // 并且绕过 L0 备忘，才能看见赢家刚写入的值。
            $waited = $this->singleFlight->await($lockKey, fn (): mixed => $this->dataCache->getFresh($key));
            if (is_array($waited)) {
                return $waited;
            }
            // 锁已释放但仍无缓存（赢家抛异常等）或等待超时：自己查一次，不把请求卡在这里。
        }

        try {
            $res = $this->content($kind, $lp, $param, $currentTypeId);
            $this->dataCache->put($key, $res, min(DataCache::VOD_PUBLIC_MAX_TTL_SECONDS, $ttl ?? $this->dataCache->ttl()));

            return $res;
        } finally {
            // `false`（Valkey 不可用）没有持有锁，不需要释放。
            if (is_string($token)) {
                $this->singleFlight->release($lockKey, $token);
            }
        }
    }

    /**
     * ：可拆成「子分类段 + 父分类段」的排序键（v11 列名）；不适用的 `by` 返回 null。
     */
    private static function splitSortColumn(string $kind, string $by): ?string
    {
        if ($kind !== 'vod') {
            return null;
        }

        return match ($by) {
            'hits'       => 'hits',
            'hits_month' => 'hits_month',
            'hits_week'  => 'hits_week',
            'time'       => 'updated_at',
            default      => null,
        };
    }

    /**
     * v10「本分类或它的一级分类」：`type_id = ? OR type_id_1 = ?`。
     */
    private function typeOrCondition(Query $query, int $tid): void
    {
        $query->where(static function (Query $q) use ($tid): void {
            $q->where('type_id', $tid)->whereOr('type_id_1', $tid);
        });
    }

    /**
     * @param array<string, string> $lp
     * @param array<string, mixed>  $param
     *
     * @return array<string, mixed>
     */
    private function content(string $kind, array $lp, array $param, int $currentTypeId): array
    {
        $num    = abs((int) ($lp['num'] ?? 0));
        $start  = abs((int) ($lp['start'] ?? 0));
        $half   = abs((int) ($lp['half'] ?? 0));
        $paging = in_array($lp['paging'] ?? '', ['yes', 'no'], true) ? $lp['paging'] : 'no';
        $page   = 1;
        $tid    = 0;
        $strict = self::V10_STRICT[$kind] ?? null;
        if ($num === 0) {
            $num = 20;
        }
        // v10 Vod 是 `$start>0`；其余各类是 `$start>1`（start=1 实际偏移 1）
        if ($strict !== null && !$strict['start0'] ? $start > 1 : $start > 0) {
            $start--;
        }

        $pageUrl = '';
        if ($paging === 'yes') {
            $param = $this->searchLenCheck($param);
        }
        if ($paging === 'yes' && $strict !== null) {
            // topic 地址栏 `id` 转成 ids（v10 `Topic.php:104-106`），随后的 `ids` 再覆盖
            if ($kind === 'topic' && !empty($param['id'])) {
                $lp['ids'] = (string) (int) $param['id'];
            }
            foreach ($strict['paging'] as $k) {
                if (!empty($param[$k])) {
                    $lp[$k] = $k === 'year' ? self::yearParam((string) $param[$k]) : (string) $param[$k];
                }
            }
            if ($strict['tid'] && !empty($param['tid'])) {
                $tid = (int) $param['tid'];
            }
            if (!empty($param['page'])) {
                $page = max(1, (int) $param['page']);
            }
            if ($kind === 'vod' && isset($param['isend']) && is_scalar($param['isend'])) {
                $lp['isend'] = (string) (int) $param['isend'];
            }
            $pageUrl = $this->pageUrl($kind, (string) ($lp['pageurl'] ?? ''), $param, $currentTypeId);
        } elseif ($paging === 'yes') {
            foreach (self::PAGING_PARAMS as $k) {
                if (!empty($param[$k])) {
                    $lp[$k] = (string) $param[$k];
                }
            }
            if (!empty($param['tid'])) {
                $tid = (int) $param['tid'];
            }
            if (!empty($param['year'])) {
                $lp['year'] = self::yearParam((string) $param['year']);
            }
            if (!empty($param['page'])) {
                $page = max(1, (int) $param['page']);
            }
            if (isset($param['isend']) && is_scalar($param['isend'])) {
                $lp['isend'] = (string) (int) $param['isend'];
            }
            $pageUrl = $this->pageUrl($kind, (string) ($lp['pageurl'] ?? ''), $param, $currentTypeId);
        }

        /** @var Query $query */
        $query = Db::name($kind)->where('status', 1)->whereNull('recycled_at');
        // ：禁用分类（含父分类禁用的子分类）下的内容不出现在列表标签里（同 #1700）。
        $this->typeVisibility->excludeDisabledFor($kind, $query);
        $col = static fn (string $suffix): ?string => LegacyContentRows::column($kind, $kind . '_' . $suffix);

        $idsIn       = null;
        $excludeIds  = [];
        $idCond      = null;
        $splitTypeId = 0;
        if ($strict !== null) {
            // v10 ids/not/数字 rel 写同一个 `where[<kind>_id]`，后写覆盖先写；非数字 rel 是另一个条件（vod/art/manga）
            if (($lp['ids'] ?? '') !== '' && $lp['ids'] !== 'all') {
                $idCond = ['in', self::intList($lp['ids'])];
            }
            if (($lp['not'] ?? '') !== '') {
                $idCond = ['not in', self::intList($lp['not'])];
            }
            if ($strict['rel'] && ($lp['rel'] ?? '') !== '') {
                $rel = explode(',', $lp['rel']);
                if (array_filter($rel, static fn (string $v): bool => !is_numeric($v)) === []) {
                    $idCond = ['in', array_map('intval', $rel)];
                } else {
                    $this->relTextFilter($query, $kind, $lp['rel']);
                }
            }
            if ($idCond !== null && $idCond[0] === 'in') {
                $idsIn = $idCond[1];
            } elseif ($idCond !== null) {
                $idsIn      = [];
                $excludeIds = $idCond[1];
            }

            // ：`vod` 的四种排序拆成「子分类段 + 父分类段」，各走自己的复合索引；
            // `ids`（IN 收窄）或其它情形保持下面原来的 `type_id = ? OR type_id_1 = ?`。
            $splitTypeId = ($tid > 0 && self::splitSortColumn($kind, (string) ($lp['by'] ?? '')) !== null
                                     && ($idCond === null || $idCond[0] === 'not in')) ? $tid : 0;

            if ($idCond !== null && $idCond[0] === 'in') {
                $query->whereIn('id', $idsIn === [] ? [0] : $idsIn);
            } elseif ($idCond !== null && $splitTypeId === 0) {
                // 拆分路径下 `not` 的 id 不进带 `ORDER BY … LIMIT` 的语句（issue 第 4 条），改由多取后在 PHP 里丢弃。
                $query->whereNotIn('id', $excludeIds);
            }
        } else {
            if (($lp['ids'] ?? '') !== '' && $lp['ids'] !== 'all') {
                $idsIn = self::intList($lp['ids']);
            }
            if (($lp['rel'] ?? '') !== '') {
                $rel = explode(',', $lp['rel']);
                if (array_filter($rel, static fn (string $v): bool => !is_numeric($v)) === []) {
                    $idsIn = array_map('intval', $rel);
                }
            }
            if ($idsIn !== null) {
                $query->whereIn('id', $idsIn === [] ? [0] : $idsIn);
            }
            if (($lp['not'] ?? '') !== '') {
                $query->whereNotIn('id', self::intList($lp['not']));
            }
        }
        if (($lp['level'] ?? '') !== '') {
            $level = $lp['level'] === 'all' ? '1,2,3,4,5,6,7,8,9' : $lp['level'];
            $query->whereIn('level', explode(',', $level));
        }
        foreach (self::IN_FILTERS as $name => $suffix) {
            if ($name === 'level' || ($lp[$name] ?? '') === '' || ($strict !== null && !in_array($name, $strict['in'], true))) {
                continue;
            }
            $column = $col($suffix);
            if ($column !== null) {
                $query->whereIn($column, explode(',', $lp[$name]));
            }
        }
        foreach ($strict['eq'] ?? [] as $name) {
            if (($lp[$name] ?? '') !== '' && ($c = $col($name)) !== null) {
                $query->where($c, $lp[$name]);
            }
        }
        if (($lp['weekday'] ?? '') !== '' && ($c = $col('weekday')) !== null) {
            self::likeAny($query, $c, $lp['weekday']);
        }
        foreach (['timeadd' => 'time_add', 'timehits' => 'time_hits', 'time' => 'time'] as $name => $suffix) {
            if (($lp[$name] ?? '') !== '' && ($c = $col($suffix)) !== null) {
                $query->where($c, '>', date('Y-m-d H:i:s', (int) strtotime($lp[$name])));
            }
        }
        if (($lp['letter'] ?? '') !== '') {
            $letter = $lp['letter'];
            if (str_starts_with($letter, '0') && substr($letter, 2, 1) === '9') {
                $letter = '0,1,2,3,4,5,6,7,8,9';
            }
            $query->whereIn('letter', explode(',', $letter));
        }
        if (in_array($kind, self::TYPED, true)) {
            $this->typeFilter($query, (string) ($lp['type'] ?? ''), (string) ($lp['typenot'] ?? ''), $currentTypeId, $strict['notOverrides'] ?? false);
            // v10 Vod/Art/Manga：前台且 `popedom_filter=1` 时再 AND `type_id NOT IN (隐藏分类)`；集合由 web 中间件按请求算好（关着时为空）
            if (($strict['popedom'] ?? false) && ($hidden = $this->popedomFilter->hiddenTypeIds()) !== []) {
                $query->whereNotIn('type_id', $hidden);
            }
            if ($tid > 0 && $splitTypeId === 0) {
                $this->typeOrCondition($query, $tid);
            }
        }
        foreach (['hitsmonth' => 'hits_month', 'hitsweek' => 'hits_week', 'hitsday' => 'hits_day', 'hits' => 'hits'] as $name => $column) {
            if (($lp[$name] ?? '') !== '') {
                self::hitsFilter($query, $column, $lp[$name]);
            }
        }
        if (in_array($lp['isend'] ?? '', ['0', '1'], true) && ($c = $col('isend')) !== null) {
            $query->where($c, (int) $lp['isend']);
        }
        if (in_array($lp['plot'] ?? '', ['0', '1'], true) && $kind === 'vod') {
            $query->where('has_plot', (int) $lp['plot']);
        }
        $recalled = null;
        if ($strict !== null) {
            $recalled = $this->strictTextFilters($query, $kind, $strict, $lp);
        } else {
            if (($lp['wd'] ?? '') !== '') {
                $query->whereLike('name', '%' . $lp['wd'] . '%');
            }
            if (($lp['name'] ?? '') !== '') {
                self::likeAny($query, 'name', $lp['name']);
            }
            if (($lp['tag'] ?? '') !== '') {
                $this->relationFilter($query, $kind, 'content_tag', 'tag', 'tag_id', $lp['tag']);
            }
            if (($lp['class'] ?? '') !== '') {
                $this->relationFilter($query, $kind, 'content_class', 'class', 'class_id', $lp['class']);
            }
        }
        if ($kind === 'vod') {
            foreach (['actor' => 1, 'director' => 2] as $name => $role) {
                if (($lp[$name] ?? '') !== '') {
                    $this->personFilter($query, $role, $lp[$name]);
                }
            }
        }
        if ($kind === 'role') {
            if ((int) ($lp['rid'] ?? 0) > 0) {
                $query->where('vod_id', (int) $lp['rid']);
            }
            if (($lp['actor'] ?? '') !== '') {
                // v10 `Role.php:232`：`role_actor in (逗号列表)`，精确；v11 列是 `actor_name`
                $query->whereIn('actor_name', explode(',', $lp['actor']));
            }
        }
        $by        = (string) ($lp['by'] ?? '');
        $order     = in_array($lp['order'] ?? '', ['asc', 'desc'], true) ? $lp['order'] : 'desc';
        $splitUsed = false;
        if ($by === 'rnd') {
            // ：照 v10 `Vod.php:545-580` 的随机窗口，不对全表 RAND；带 `ids` 时不收窄（v10 `!isset($where['vod_id'])`）。
            if ($idsIn === null) {
                ContentListRandom::narrow($query, $num, ContentListRandom::windowSize($this->configService));
            }
            $query->orderRaw('RAND()');
        } elseif ($recalled !== null && $recalled !== []) {
            // ：Meili 召回顺序是 `FIELD(id, …)`，两段归并接不住；把分类 OR 与排除 id 补回基查询走原路径。
            if ($splitTypeId > 0) {
                $this->typeOrCondition($query, $splitTypeId);
                if ($excludeIds !== []) {
                    $query->whereNotIn('id', $excludeIds);
                }
                $splitTypeId = 0;
            }
            // v10 `MeilisearchListBridge::applyFor*()`：`FIELD(<kind>_id, 召回顺序)`，相关度优先
            $query->orderRaw('FIELD(id, ' . implode(',', $recalled) . ')');
        } elseif ($by === 'in' && ($lp['name'] ?? '') !== '') {
            // v10 `find_in_set(<kind>_name, '<name>')`：按 name 参数里的顺序排。
            $query->orderRaw('FIND_IN_SET(name, ?)', [$lp['name']]);
        } else {
            if (!in_array($by, self::CONTENT[$kind], true) || $by === 'in') {
                $by = 'time';
            }
            $column = $by === 'id' ? 'id' : ($col($by) ?? 'updated_at');
            if ($splitTypeId > 0) {
                $split = VodTypeListQuery::page(
                    $query,
                    $splitTypeId,
                    $column,
                    $order,
                    $order,
                    $num * ($page - 1) + $start,
                    $num,
                    $excludeIds,
                    $paging === 'yes',
                );
                $total     = $split['total'];
                $rows      = $split['rows'];
                $splitUsed = true;
            } else {
                $query->order($column, $order)->order('id', $order);
            }
        }

        if (!$splitUsed) {
            $total = $paging === 'yes' ? (clone $query)->count() : 0;
            $rows  = $query->limit($num * ($page - 1) + $start, $num)->select()->toArray();
        }
        $list = $this->rows->rows($kind, $rows, ['*']);
        if (in_array($kind, self::TYPED, true)) {
            $list = $this->decorate($list);
        }
        if ($kind === 'role') {
            $list = $this->roleData($list);
        }

        $res            = self::result($list, $total, $page, $num);
        $res['pageurl'] = $pageUrl;
        $res['half']    = $half;
        if ($paging === 'yes') {
            $res['paging'] = V10Functions::pageParam($total, $num, $page, $pageUrl, $half);
        }

        return $res;
    }

    /**
     * v10 `type` 参数：`current` = 当前分类；`all` 不限；否则逗号列表，命中自身或父分类即算（含子分类）。`typenot` 再排除。
     * `$notOverrides`：照 v10 `typenot` 直接覆盖 `where['type_id']`，`type` 条件丢弃。
     */
    private function typeFilter(Query $query, string $type, string $typenot, int $currentTypeId, bool $notOverrides = false): void
    {
        if ($notOverrides && $typenot !== '') {
            $query->whereNotIn('type_id', self::intList($typenot));

            return;
        }
        $typeIds = null;
        if ($type !== '') {
            if ($type === 'current') {
                $type = (string) $currentTypeId;
            }
            if ($type !== 'all') {
                $wanted  = explode(',', $type);
                $typeIds = [];
                foreach ($this->support->rawTypes() as $row) {
                    if (in_array((string) $row['type_id'], $wanted, true) || in_array((string) $row['type_pid'], $wanted, true)) {
                        $typeIds[] = (int) $row['type_id'];
                    }
                }
                $typeIds = array_values(array_unique($typeIds));
            }
        }
        if ($typenot !== '') {
            $not = self::intList($typenot);
            if ($typeIds !== null) {
                $typeIds = array_values(array_diff($typeIds, $not));
                $query->whereIn('type_id', $typeIds === [] ? [-1] : $typeIds);

                return;
            }
            $query->whereNotIn('type_id', $not);

            return;
        }
        if ($typeIds !== null) {
            $query->whereIn('type_id', $typeIds === [] ? [-1] : $typeIds);
        }
    }

    /**
     * ：art/manga/actor/topic 的 wd/name/tag/class 照各自 v10。`wd` 先试 Meilisearch 召回（返回召回 id，调用方按其顺序排），
     * 不走 Meili 时 LIKE 任一列。
     *
     * @param array{paging: list<string>, tid: bool, wd: list<string>, in: list<string>, eq: list<string>, rel: bool, popedom: bool, text: list<string>, start0: bool, notOverrides: bool, nameIn: bool} $strict
     * @param array<string, string>                                                                                                                       $lp
     *
     * @return array<int, int>|null 召回的 id（Meili 成功且有命中时），否则 null
     */
    private function strictTextFilters(Query $query, string $kind, array $strict, array $lp): ?array
    {
        $recalled = null;
        $wd       = (string) ($lp['wd'] ?? '');
        if ($wd !== '') {
            $hasText = array_filter($strict['text'], static fn (string $k): bool => ($lp[$k] ?? '') !== '') !== [];
            $ids     = ($lp['by'] ?? '') === 'rnd' ? null : $this->meili->recall(LegacyContentRows::MID[$kind], $wd, [], $hasText);
            if ($ids !== null) {
                $query->whereIn('id', $ids === [] ? [0] : $ids);
                $recalled = $ids;
            } else {
                $columns = $this->wdColumns($kind, $strict['wd']);
                $extra   = $kind === 'vod' ? $this->vodWdRelations() : [];
                $query->where(static function (Query $q) use ($columns, $extra, $wd): void {
                    foreach ($columns as $column) {
                        $q->whereOr($column, 'like', '%' . $wd . '%');
                    }
                    foreach ($extra as $sql) {
                        $q->whereOrRaw($sql, ['%' . $wd . '%']);
                    }
                });
            }
        }
        if (in_array('name', $strict['text'], true) && ($lp['name'] ?? '') !== '') {
            if ($strict['nameIn']) {
                // v10 `Actor.php:294`/`Website.php:379`：`<kind>_name in (逗号列表)`，精确
                $query->whereIn('name', explode(',', $lp['name']));
            } else {
                self::likeAny($query, 'name', $lp['name']);
            }
        }
        if (in_array('tag', $strict['text'], true) && ($lp['tag'] ?? '') !== '') {
            $this->relationFilter($query, $kind, 'content_tag', 'tag', 'tag_id', $lp['tag']);
        }
        if (in_array('class', $strict['text'], true) && ($lp['class'] ?? '') !== '') {
            if ($kind === 'topic') {
                // v10 `Topic.php:228-229`：`topic_type` LIKE 任一；v11 迁到 `mid_scope`
                self::likeAny($query, 'mid_scope', $lp['class']);
            } else {
                $this->relationFilter($query, $kind, 'content_class', 'class', 'class_id', $lp['class']);
            }
        }

        return $recalled;
    }

    /**
     * `wd` 匹配的列：v10 固定列，vod/art/manga 另加 `search.match_*` 勾的 en/sub（v10 `search_*_rule`，同 `ArtPublicService::wdColumns()`）。
     *
     * @param list<string> $base
     *
     * @return list<string>
     */
    private function wdColumns(string $kind, array $base): array
    {
        if ($kind === 'vod' || $kind === 'art' || $kind === 'manga') {
            foreach ((array) ($this->configService->get('search')['match_' . $kind] ?? []) as $column) {
                if (in_array($column, ['en', 'sub'], true)) {
                    $base[] = $column;
                }
            }
        }

        return array_values(array_unique($base));
    }

    /**
     * v10 vod `wd` 的 `search_vod_rule` 里 `vod_tag`/`vod_actor`/`vod_director`：v11 是关联表，按 `search.match_vod` 勾选拼 EXISTS
     * （同 `SearchService::buildUnion()`），各含一个 `?`（`wd`）。
     *
     * @return list<string>
     */
    private function vodWdRelations(): array
    {
        $match = (array) ($this->configService->get('search')['match_vod'] ?? []);
        $vod   = Db::name('vod')->getTable();
        $sql   = [];
        if (in_array('tag', $match, true)) {
            $sql[] = 'EXISTS (SELECT 1 FROM `' . Db::name('content_tag')->getTable() . '` ct JOIN `' . Db::name('tag')->getTable()
                . "` t ON t.id = ct.tag_id WHERE ct.mid = 1 AND ct.rid = `{$vod}`.id AND t.name LIKE ?)";
        }
        $roles = array_keys(array_intersect(['1' => 'actor', '2' => 'director'], $match));
        if ($roles !== []) {
            $sql[] = 'EXISTS (SELECT 1 FROM `' . Db::name('vod_person')->getTable() . "` vp WHERE vp.vod_id = `{$vod}`.id AND vp.role IN ("
                . implode(',', array_map('intval', $roles)) . ') AND vp.name LIKE ?)';
        }

        return $sql;
    }

    /**
     * v10 `hits*`：单值为 `> N`；两段式 `[$tmp[0], $tmp[1]]` 原样交给查询表达式。这里运算符走白名单映射、值一律转整数，
     * 白名单外的运算符（或 between 缺端点）忽略该条件，不拼进 SQL。
     */
    private static function hitsFilter(Query $query, string $column, string $value): void
    {
        $tmp = explode(' ', $value, 2);
        if (count($tmp) === 1) {
            $query->where($column, '>', (int) $tmp[0]);

            return;
        }
        $op      = strtolower($tmp[0]);
        $compare = ['gt' => '>', 'egt' => '>=', 'lt' => '<', 'elt' => '<=', 'eq' => '=', 'neq' => '<>', '>' => '>', '>=' => '>=', '<' => '<', '<=' => '<=', '=' => '=', '<>' => '<>'];
        if (isset($compare[$op])) {
            $query->where($column, $compare[$op], (int) $tmp[1]);
        } elseif ($op === 'between' || $op === 'notbetween') {
            $range = self::intList($tmp[1]);
            if (count($range) >= 2) {
                if ($op === 'between') {
                    $query->whereBetween($column, [$range[0], $range[1]]);
                } else {
                    $query->whereNotBetween($column, [$range[0], $range[1]]);
                }
            }
        } elseif ($op === 'in' || $op === 'notin') {
            $list = self::intList($tmp[1]);
            if ($op === 'in') {
                $query->whereIn($column, $list === [] ? [-1] : $list);
            } elseif ($list !== []) {
                $query->whereNotIn($column, $list);
            }
        }
    }

    /**
     * v10 `mac_search_len_check()`：`paging=yes` 时地址栏这些参数超过 `search_len` 个字符就截断。
     *
     * @param array<string, mixed> $param
     *
     * @return array<string, mixed>
     */
    private function searchLenCheck(array $param): array
    {
        $len = (int) ($this->configService->get('search')['search_len'] ?? 50);
        foreach (['wd', 'tag', 'class', 'letter', 'name', 'state', 'level', 'area', 'lang', 'version', 'actor', 'director', 'starsign', 'blood'] as $k) {
            if (isset($param[$k]) && is_scalar($param[$k]) && mb_strlen((string) $param[$k]) > $len) {
                $param[$k] = mb_substr((string) $param[$k], 0, $len);
            }
        }

        return $param;
    }

    /**
     * v10 art/manga 非数字 `rel`：`<kind>_rel_<kind>` LIKE 任一（`Art.php:276-281`）。v11 该列是同模块的 `content_relation`，
     * 按 v10 的形状拼回（`dst_id` 或 `dst_name`，按 sort）后 LIKE。
     */
    private function relTextFilter(Query $query, string $kind, string $values): void
    {
        $mid   = LegacyContentRows::MID[$kind];
        $likes = [];
        $binds = [$mid, $mid];
        foreach (explode(',', $values) as $v) {
            $likes[] = 'joined LIKE ?';
            $binds[] = '%' . $v . '%';
        }
        $table = Db::name('content_relation')->getTable();
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $rows       = $connection->query(
            "SELECT src_id FROM (SELECT src_id, GROUP_CONCAT(IF(dst_id > 0, dst_id, dst_name) ORDER BY sort, id SEPARATOR ',') AS joined FROM `{$table}` "
            . 'WHERE src_mid = ? AND dst_mid = ? GROUP BY src_id) t WHERE ' . implode(' OR ', $likes),
            $binds,
        );
        $ids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['src_id'], $rows)));
        $query->whereIn('id', $ids === [] ? [0] : $ids);
    }

    /**
     * v10 `*_tag like %a% OR like %b%`：v11 标签/扩展分类是关联表，按名称子串匹配后取内容 id。
     */
    private function relationFilter(Query $query, string $kind, string $relTable, string $dictTable, string $dictColumn, string $values): void
    {
        $mid     = LegacyContentRows::MID[$kind] ?? 0;
        $dictIds = Db::name($dictTable)->where(static function (Query $q) use ($values): void {
            foreach (explode(',', $values) as $v) {
                $q->whereOr('name', 'like', '%' . $v . '%');
            }
        })->column('id');
        $ids = $dictIds === [] ? [] : Db::name($relTable)->where('mid', $mid)->whereIn($dictColumn, $dictIds)->column('rid');
        $query->whereIn('id', $ids === [] ? [0] : array_values(array_unique(array_map('intval', $ids))));
    }

    private function personFilter(Query $query, int $role, string $values): void
    {
        $ids = Db::name('vod_person')->where('role', $role)->where(static function (Query $q) use ($values): void {
            foreach (explode(',', $values) as $v) {
                $q->whereOr('name', 'like', '%' . $v . '%');
            }
        })->column('vod_id');
        $query->whereIn('id', $ids === [] ? [0] : array_values(array_unique(array_map('intval', $ids))));
    }

    /**
     * v10 `Comment::listData()`（`:44-101`）：每行加 `user_portrait`、正文还原、`sub`（已审回复，同一排序，各自带头像并还原）、
     * `data`（所属内容的 v10 行，按 mid 查 7 类，不存在为 `[]`）。
     *
     * @param array<int, array<string, mixed>> $list
     *
     * @return array<int, array<string, mixed>>
     */
    private function commentExtras(array $list, string $orderColumn, string $order): array
    {
        if ($list === []) {
            return $list;
        }
        $ids     = array_map(static fn (array $r): int => (int) $r['comment_id'], $list);
        $subs    = [];
        $subRows = Db::name('comment')->where('status', 1)->whereIn('pid', $ids)->order($orderColumn, $order)->order('id', $order)->select()->toArray();
        foreach ($this->rows->rows('comment', $subRows, ['*']) as $sub) {
            $subs[(int) $sub['comment_pid']][] = $sub;
        }
        $userIds = array_map(static fn (array $r): int => (int) ($r['user_id'] ?? 0), $list);
        foreach ($subs as $group) {
            foreach ($group as $sub) {
                $userIds[] = (int) ($sub['user_id'] ?? 0);
            }
        }
        $portraits = LegacyUserPortrait::forUserIds($userIds);
        $portrait  = static fn (array $r): string => $portraits[(int) ($r['user_id'] ?? 0)] ?? LegacyUserPortrait::of(null);

        $kinds = array_flip(LegacyContentRows::MID);
        $want  = [];
        foreach ($list as $row) {
            $kind = $kinds[(int) $row['comment_mid']] ?? null;
            if ($kind !== null) {
                $want[$kind][] = (int) $row['comment_rid'];
            }
        }
        $data = [];
        foreach ($want as $kind => $rids) {
            $data[$kind] = $this->contentRowsById($kind, $rids);
        }

        foreach ($list as $i => $row) {
            $list[$i]['user_portrait']   = $portrait($row);
            $list[$i]['comment_content'] = self::restoreText((string) ($row['comment_content'] ?? ''));
            $list[$i]['sub']             = [];
            foreach ($subs[(int) $row['comment_id']] ?? [] as $sub) {
                $sub['user_portrait']   = $portrait($sub);
                $sub['comment_content'] = self::restoreText((string) ($sub['comment_content'] ?? ''));
                $list[$i]['sub'][]      = $sub;
            }
            $kind             = $kinds[(int) $row['comment_mid']] ?? null;
            $list[$i]['data'] = $kind !== null ? ($data[$kind][(int) $row['comment_rid']] ?? []) : [];
        }

        return $list;
    }

    /**
     * v10 `Role::listData(addition=1)`（`:55-73`）：每行加 `data` = 所属影片的 v10 行（`Vod::listData()`，带 type 等；不存在为 null）。
     *
     * @param array<int, array<string, mixed>> $list
     *
     * @return array<int, array<string, mixed>>
     */
    private function roleData(array $list): array
    {
        $vods = $this->contentRowsById('vod', array_map(static fn (array $r): int => (int) $r['role_rid'], $list));
        foreach ($list as $i => $row) {
            $list[$i]['data'] = $vods[(int) $row['role_rid']] ?? null;
        }

        return $list;
    }

    /**
     * 按 id 取 v10 形状的内容行（v10 `infoData()`/`listData()` 只按 id 查，不看状态），带分类的补 type 等。
     *
     * @param array<int, int> $ids
     *
     * @return array<int, array<string, mixed>> id => 行
     */
    private function contentRowsById(string $kind, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $rows = $this->rows->rows($kind, Db::name($kind)->whereIn('id', $ids)->select()->toArray(), ['*']);
        if (in_array($kind, self::TYPED, true)) {
            $rows = $this->decorate($rows);
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row[$kind . '_id']] = $row;
        }

        return $out;
    }

    /**
     * v10 `mac_restore_htmlfilter()`（{@see GbookText::restore()}）。转换后的模板对 `*_content` 原样输出；
     * 「结果里若还有原始 `<` 再转义一次」这一步原先只在这里做， 收进 `GbookText::restore()`，所有读出点共用。
     */
    private static function restoreText(string $text): string
    {
        return GbookText::restore($text);
    }

    /**
     * v10 `Type::langOverlayTypeList()`（`Type.php:405-437`）：非默认语言时用译文覆盖 type_name/title/key/des/extend（只用非空译文），
     * 子分类里的父分类副本 `type_1` 同样覆盖。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function typeLangOverlay(array $rows, ?string $lang): array
    {
        if ($lang === null || $lang === '' || $lang === (string) $this->configService->get('lang')['default'] || $rows === []) {
            return $rows;
        }
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['type_id'];
            if (is_array($row['type_1'] ?? null)) {
                $ids[] = (int) $row['type_1']['type_id'];
            }
        }
        $map = TypeI18n::forTypesInLang(array_values(array_unique($ids)), $lang);
        if ($map === []) {
            return $rows;
        }
        $apply = static function (array $row) use ($map): array {
            $tr = $map[(int) $row['type_id']] ?? null;
            if ($tr === null) {
                return $row;
            }
            foreach (['type_name' => 'name', 'type_title' => 'seo_title', 'type_key' => 'seo_key', 'type_des' => 'seo_des', 'type_extend' => 'extend'] as $field => $column) {
                $value = $tr[$column] ?? null;
                if ($value !== null && $value !== '' && $value !== []) {
                    $row[$field] = $value;
                }
            }

            return $row;
        };
        foreach ($rows as $k => $row) {
            $row = $apply($row);
            if (is_array($row['type_1'] ?? null)) {
                $row['type_1'] = $apply($row['type_1']);
            }
            $rows[$k] = $row;
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $list
     *
     * @return array<int, array<string, mixed>>
     */
    private function decorate(array $list): array
    {
        $types = $this->support->typeList();
        foreach ($list as $i => $row) {
            $typeId                            = (int) ($row['type_id'] ?? 0);
            $list[$i]['type_is_vip_exclusive'] = $this->support->isVipExclusive($typeId);
            if ($typeId !== 0) {
                $list[$i]['type']   = $types[$typeId]                                    ?? null;
                $list[$i]['type_1'] = $types[(int) ($list[$i]['type']['type_pid'] ?? 0)] ?? null;
            }
            if ((int) ($row['group_id'] ?? 0) !== 0) {
                $list[$i]['group'] = $this->support->groupRow((int) $row['group_id']);
            }
        }

        return $list;
    }

    /**
     * v10 `Type::listCacheData()`。
     *
     * @param array<string, string> $lp
     * @param array<string, mixed>  $param
     *
     * @return array<string, mixed>
     */
    private function types(array $lp, array $param, int $currentTypeId, ?string $lang): array
    {
        $num   = abs((int) ($lp['num'] ?? 0)) ?: 20;
        $start = abs((int) ($lp['start'] ?? 0));
        if ($start > 1) {
            $start--;
        }
        $order  = in_array($lp['order'] ?? '', ['asc', 'desc'], true) ? $lp['order'] : 'desc';
        $by     = in_array($lp['by'] ?? '', ['id', 'sort'], true) ? $lp['by'] : 'id';
        $format = in_array($lp['format'] ?? '', ['def', 'tree'], true) ? $lp['format'] : 'def';
        $types  = $this->support->typeList();
        $pageId = (int) ($param['id'] ?? $currentTypeId);

        $rows = array_filter($types, static fn (array $t): bool => (int) $t['type_status'] === 1);
        $mid  = (string) ($lp['mid'] ?? '');
        if (in_array($mid, ['1', '2', '8', '11', '12'], true)) {
            $rows = array_filter($rows, static fn (array $t): bool => (string) $t['type_mid'] === $mid);
        }
        $flag = (string) ($lp['flag'] ?? '');
        if ($flag === 'vod' || $flag === 'art') {
            $rows = array_filter($rows, static fn (array $t): bool => (int) $t['type_mid'] === ($flag === 'vod' ? 1 : 2));
        }
        $ids = (string) ($lp['ids'] ?? '');
        // v10 id 列表与 `current` 写 `where['type_id']`，`not` 后写覆盖；`parent`/`child` 写 `type_pid`，与 `not` 叠加
        if (($lp['not'] ?? '') !== '' && $ids !== 'parent' && $ids !== 'child') {
            $ids = '';
        }
        if ($ids !== '') {
            if ($ids === 'parent') {
                $rows = array_filter($rows, static fn (array $t): bool => (int) $t['type_pid'] === 0);
            } elseif ($ids === 'child') {
                $rows = array_filter($rows, static fn (array $t): bool => (int) $t['type_pid'] > 0);
            } elseif ($ids === 'current') {
                $pid    = (int) (($types[$pageId] ?? [])['type_pid'] ?? 0);
                $doId   = $pid > 0 ? $pid : $pageId;
                $childs = explode(',', (string) ($types[$doId]['childids'] ?? ''));
                $rows   = array_filter($rows, static fn (array $t): bool => in_array((string) $t['type_id'], $childs, true));
            } else {
                $wanted = explode(',', $ids);
                $rows   = array_filter($rows, static fn (array $t): bool => in_array((string) $t['type_id'], $wanted, true));
            }
        }
        $parent = (string) ($lp['parent'] ?? '');
        if ($parent !== '') {
            if ($parent === 'current') {
                $parent = (string) (int) (($types[$pageId] ?? [])['type_id'] ?? 0);
            }
            $wanted = explode(',', $parent);
            $rows   = array_filter($rows, static fn (array $t): bool => in_array((string) $t['type_pid'], $wanted, true));
        }
        if (($lp['not'] ?? '') !== '') {
            $not  = explode(',', $lp['not']);
            $rows = array_filter($rows, static fn (array $t): bool => !in_array((string) $t['type_id'], $not, true));
        }
        if (($lp['names'] ?? '') !== '') {
            $names = array_filter(array_map('trim', explode(',', $lp['names'])));
            $rows  = array_filter($rows, static fn (array $t): bool => in_array((string) $t['type_name'], $names, true));
        }
        // v10 `Type.php:188-198`：前台且 `popedom_filter=1` 时排除会员组隐藏分类（集合由 web 中间件按请求算好，关着时为空）
        if (($hidden = $this->popedomFilter->hiddenTypeIds()) !== []) {
            $rows = array_filter($rows, static fn (array $t): bool => !in_array((int) $t['type_id'], $hidden, true));
        }

        $sortKey = 'type_' . $by;
        usort($rows, static function (array $a, array $b) use ($sortKey, $order): int {
            $c = (int) $a['type_pid'] <=> (int) $b['type_pid'];
            if ($c !== 0) {
                return $c;
            }
            $c = (int) $a[$sortKey] <=> (int) $b[$sortKey];

            return $order === 'asc' ? $c : -$c;
        });
        $rows = $this->typeLangOverlay(array_slice($rows, $start, $num), $lang);
        if ($format === 'tree') {
            $rows = V10Functions::listToTree($rows, 'type_id', 'type_pid');
        }

        return self::result(array_values($rows), count($rows), 1, $num);
    }

    /**
     * v10 `Comment::listCacheData()`：只取顶层评论（`comment_pid=0`，传了 `pid` 则取它的回复）。
     *
     * @param array<string, string> $lp
     * @param array<string, mixed>  $param
     *
     * @return array<string, mixed>
     */
    private function comments(array $lp, array $param): array
    {
        [$num, $start, $page, $paging, $by, $order, $lp] = $this->simplePaging($lp, $param, ['mid', 'rid', 'pid'], ['id', 'time', 'up', 'down']);
        /** @var Query $query */
        $query = Db::name('comment')->where('status', 1)->where('pid', (int) ($lp['pid'] ?? 0));
        foreach (['rid' => 'rid', 'uid' => 'user_id', 'mid' => 'mid'] as $k => $column) {
            if ((int) ($lp[$k] ?? 0) !== 0) {
                $query->where($column, abs((int) $lp[$k]));
            }
        }
        $orderColumn = (string) LegacyContentRows::column('comment', 'comment_' . $by);
        $res         = $this->simpleResult('comment', $query, $orderColumn, $order, $num, $start, $page, $paging, $lp, $param, 'comment/index');
        $res['list'] = $this->commentExtras($res['list'], $orderColumn !== '' ? $orderColumn : 'id', $order);

        return $res;
    }

    /**
     * @param array<string, string> $lp
     * @param array<string, mixed>  $param
     *
     * @return array<string, mixed>
     */
    private function gbooks(array $lp, array $param): array
    {
        [$num, $start, $page, $paging, $by, $order, $lp] = $this->simplePaging($lp, $param, ['rid'], ['id', 'time', 'reply_time']);
        /** @var Query $query */
        $query = Db::name('gbook')->where('status', 1);
        if ((int) ($lp['rid'] ?? 0) !== 0) {
            $query->where('rid', abs((int) $lp['rid']));
        }
        if ((int) ($lp['uid'] ?? 0) !== 0) {
            $query->where('user_id', abs((int) $lp['uid']));
        }
        $res = $this->simpleResult('gbook', $query, (string) LegacyContentRows::column('gbook', 'gbook_' . $by), $order, $num, $start, $page, $paging, $lp, $param, 'gbook/index');
        // v10 `Gbook::listData()`：每行加 `user_portrait`，content/reply 过 `mac_restore_htmlfilter()`
        $portraits = LegacyUserPortrait::forUserIds(array_map(static fn (array $r): int => (int) ($r['user_id'] ?? 0), $res['list']));
        foreach ($res['list'] as $i => $row) {
            $res['list'][$i]['user_portrait'] = $portraits[(int) ($row['user_id'] ?? 0)] ?? LegacyUserPortrait::of(null);
            foreach (['gbook_content', 'gbook_reply'] as $field) {
                $res['list'][$i][$field] = self::restoreText((string) ($row[$field] ?? ''));
            }
        }

        return $res;
    }

    /**
     * @param array<string, string> $lp
     * @param array<string, mixed>  $param
     * @param list<string>          $override
     * @param list<string>          $byList
     *
     * @return array{0: int, 1: int, 2: int, 3: string, 4: string, 5: string, 6: array<string, string>}
     */
    private function simplePaging(array $lp, array $param, array $override, array $byList): array
    {
        $num    = abs((int) ($lp['num'] ?? 0)) ?: 20;
        $start  = abs((int) ($lp['start'] ?? 0));
        $page   = 1;
        $paging = in_array($lp['paging'] ?? '', ['yes', 'no'], true) ? $lp['paging'] : 'no';
        if ($start > 1) {
            $start--;
        }
        if ($paging === 'yes') {
            foreach (array_merge($override, ['by', 'order']) as $k) {
                if (!empty($param[$k]) && is_scalar($param[$k])) {
                    $lp[$k] = (string) $param[$k];
                }
            }
            if (!empty($param['page'])) {
                $page = max(1, (int) $param['page']);
            }
        }
        $by    = in_array($lp['by'] ?? '', $byList, true) ? $lp['by'] : 'time';
        $order = in_array($lp['order'] ?? '', ['asc', 'desc'], true) ? $lp['order'] : 'desc';

        return [$num, $start, $page, $paging, $by, $order, $lp];
    }

    /**
     * @param array<string, string> $lp
     * @param array<string, mixed>  $param
     *
     * @return array<string, mixed>
     */
    private function simpleResult(string $kind, Query $query, string $orderColumn, string $order, int $num, int $start, int $page, string $paging, array $lp, array $param, string $defaultPageUrl): array
    {
        $total = (clone $query)->count();
        $rows  = $query->order($orderColumn !== '' ? $orderColumn : 'id', $order)->order('id', $order)->limit($num * ($page - 1) + $start, $num)->select()->toArray();
        $res   = self::result($this->rows->rows($kind, $rows, ['*']), $total, $page, $num);
        if ($paging === 'yes') {
            $p = array_filter($param, static fn (mixed $v): bool => !empty($v));
            unset($p['page']);
            $p['page']      = 'PAGELINK';
            $pageurl        = $this->urls->model(($lp['pageurl'] ?? '') !== '' ? $lp['pageurl'] : $defaultPageUrl, $p);
            $res['pageurl'] = $pageurl;
            $res['paging']  = V10Functions::pageParam($total, $num, $page, $pageurl, abs((int) ($lp['half'] ?? 0)));
        }

        return $res;
    }

    /**
     * @param array<string, string> $lp
     *
     * @return array<string, mixed>
     */
    private function links(array $lp): array
    {
        // ：照 v10 `Link::listCacheData()` 走数据缓存（全站开关 `page_cache.core_enabled`），TTL 取标签的 `cachetime`，
        // 没写取全站数据缓存时长；`link` 缓存域与 `LinkService` 共用，后台写友链 `bumpDomain('link')` 后立即失效。
        $key    = $this->cacheKey->make('link', '', 'v10tag:' . md5((string) json_encode([$lp['num'] ?? '', $lp['start'] ?? '', $lp['order'] ?? '', $lp['by'] ?? '', $lp['type'] ?? '', $lp['not'] ?? ''])));
        $cached = $this->dataCache->get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $res = $this->queryLinks($lp);
        $ttl = abs((int) ($lp['cachetime'] ?? 0));
        $this->dataCache->put($key, $res, $ttl > 0 ? $ttl : null);

        return $res;
    }

    /**
     * @param array<string, string> $lp
     *
     * @return array<string, mixed>
     */
    private function queryLinks(array $lp): array
    {
        $num   = abs((int) ($lp['num'] ?? 0)) ?: 20;
        $start = abs((int) ($lp['start'] ?? 0));
        if ($start > 1) {
            $start--;
        }
        $order = in_array($lp['order'] ?? '', ['asc', 'desc'], true) ? $lp['order'] : 'asc';
        $by    = in_array($lp['by'] ?? '', ['id', 'sort'], true) ? $lp['by'] : 'id';
        $query = Db::name('link');
        if (in_array($lp['type'] ?? '', ['font', 'pic'], true)) {
            $query->where('type', $lp['type'] === 'font' ? 0 : 1);
        }
        if (($lp['not'] ?? '') !== '') {
            $query->whereNotIn('id', self::intList($lp['not']));
        }
        $total = (clone $query)->count();
        $rows  = $query->order($by, $order)->limit($start, $num)->select()->toArray();

        return self::result($this->rows->rows('link', $rows, ['*']), $total, 1, $num);
    }

    /**
     * v10 `Extend::areaData()` 等：`config.app.vod_extend_<x>` 逗号串，每项 `['<x>_name' => 值]`；`order=desc` 反序；
     * `start`/`num` 截取（v10 写法是 `$k >= $start && $k < $num`，照抄）。
     *
     * ：
     * - 空串项照 v10 保留（v10 的 `array_filter` 作用在 `['class_name' => '']` 这种非空数组上，`a,,b` 得 3 项）。
     * - `tid`：v10 读的 `Type::getCache('tree_list')` 从未写入，`tid` 实际无效、恒为全局列表。v11 修正为「该分类 `type_extend`
     *   对应项非空就用它，为空回退全局列表」——v10 的本意，且升级后不会变空。
     * - `letter`：v10 `letterData()` 的 `if($tid>0){}` 是空块，恒为 `A..Z,0-9`，忽略 `tid`。
     *
     * @param array<string, string> $lp
     *
     * @return array<string, mixed>
     */
    private function extend(string $kind, array $lp, int $currentTypeId): array
    {
        $num   = abs((int) ($lp['num'] ?? 0)) ?: 20;
        $start = abs((int) ($lp['start'] ?? 0));
        if ($start > 1) {
            $start--;
        }
        $tid  = (int) ($lp['tid'] ?? 0);
        $data = $this->extendString(self::EXTEND[$kind]);
        if ($tid > 0 && $kind !== 'letter') {
            $type = $this->support->typeList()[$tid] ?? null;
            $own  = is_array($type) && is_array($type['type_extend']) ? (string) ($type['type_extend'][self::EXTEND[$kind]] ?? '') : '';
            if ($own !== '') {
                $data = $own;
            }
        }
        $items = explode(',', $data);
        if (($lp['order'] ?? '') === 'desc') {
            $items = array_reverse($items);
        }
        $list = [];
        foreach ($items as $k => $v) {
            if ($k >= $start && $k < $num) {
                $list[] = [$kind . '_name' => $v];
            }
        }

        return self::result($list, count($list), 1, $num);
    }

    private function extendString(string $key): string
    {
        if ($key === 'letter') {
            return 'A,B,C,D,E,F,G,H,I,J,K,L,M,N,O,P,Q,R,S,T,U,V,W,X,Y,Z,0-9';
        }
        return implode(',', $this->options->get('vod_' . $key));
    }

    /**
     * @param array<string, mixed> $param
     */
    private function pageUrl(string $kind, string $pageUrl, array $param, int $currentTypeId): string
    {
        $p = array_filter($param, static fn (mixed $v): bool => !empty($v));
        unset($p['page']);
        $p['page'] = 'PAGELINK';
        if ($pageUrl === '') {
            // v10 topic/role 缺省 `<kind>/index`（`Topic.php:142`、`Role.php:153`），其余 `<kind>/type`
            $pageUrl = $kind === 'topic' || $kind === 'role' ? $kind . '/index' : $kind . '/type';
        }
        if ($pageUrl === $kind . '/type' || $pageUrl === $kind . '/show') {
            $type = $this->support->typeList()[$currentTypeId] ?? null;

            return is_array($type) ? $this->urls->type($type, $p, str_ends_with($pageUrl, 'show') ? 'show' : 'type') : '';
        }

        return $this->urls->model($pageUrl, $p);
    }

    private static function yearParam(string $year): string
    {
        if (strlen($year) === 4) {
            return (string) (int) $year;
        }
        if (strlen($year) === 9) {
            $s1 = (int) substr($year, 0, 4);
            $s2 = (int) substr($year, 5, 4);
            if ($s1 > $s2) {
                [$s1, $s2] = [$s2, $s1];
            }

            return implode(',', range($s1, $s2));
        }

        return '';
    }

    private static function likeAny(Query $query, string $column, string $values): void
    {
        $query->where(static function (Query $q) use ($column, $values): void {
            foreach (explode(',', $values) as $v) {
                $q->whereOr($column, 'like', '%' . $v . '%');
            }
        });
    }

    /**
     * @return list<int>
     */
    private static function intList(string $csv): array
    {
        return array_values(array_map('intval', array_filter(explode(',', $csv), static fn (string $v): bool => trim($v) !== '')));
    }

    /**
     * @param array<int, array<string, mixed>> $list
     *
     * @return array<string, mixed>
     */
    private static function result(array $list, int $total, int $page, int $limit): array
    {
        return ['code' => 1, 'msg' => '', 'page' => $page, 'pagecount' => $limit > 0 ? (int) ceil($total / $limit) : 0, 'limit' => $limit, 'total' => $total, 'list' => array_values($list)];
    }
}
