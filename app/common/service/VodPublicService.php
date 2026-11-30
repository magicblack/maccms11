<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\plugin\HookDispatcher;
use app\common\plugin\PluginRegistry;
use app\common\service\collect\PlayListCodec;
use app\common\service\plugin\kanjutheme\KanjuThemeConfig;
use app\common\service\plugin\mpt\MptRuleService;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSearchGateway;
use app\common\service\trade\ContentUnlockService;
use app\common\util\CacheKey;
use app\common\util\ClientIdentity;
use app\common\util\ContentI18nOverlay;
use app\common\util\ContentListFilters;
use app\common\util\ContentListOrder;
use app\common\util\DeferredPage;
use app\common\util\DisplayText;
use app\common\validate\Pagination;
use think\facade\Db;

/**
 * 前台影片查询（阶段 2D「前台接口与计数」计划 2D2 节；阶段 6A「播放/阅读/
 * 下载流程」计划补全密码解锁）：`GET /api/vods`、`GET /api/vods/{id}` 与
 * web 详情/播放/下载页共用的数据组装。不修改 `VodService`（后台读写），
 * 本类只读，且只读可见影片（`status=1 AND recycled_at IS NULL`）。
 *
 * 受限判定（2D2 计划「公共可见性与字段」，阶段 7A 更正会员组维度）：
 * 会员组（`UserAccessService::isAllowed(...,'play'/'down')`，见该类文档），
 * 或 `pwd`/`pwd_play`/`pwd_down` 任一非空，或 `points`/`points_play`/
 * `points_down` 任一大于 0——命中任一条件即该维度受限，播放/下载地址
 * 各自独立置空；`access_restricted` = 播放或下载任一受限。版权片
 * （`copyright=1`）是另一个独立维度，按 `site.copyright_status` 置空地址（见 `copyrightLocks()`），但不叠加进
 * `access_restricted`。试看（`trysee_minutes`，阶段 7A 新增）不是"受限"
 * 的一种——组不直接放行 `play` 但放行 `trysee` 时，播放地址仍然可见，只是
 * 附带一个建议截断分钟数，播放器侧如何截断属前端/主题（v11 取舍 3）。
 *
 * 密码解锁（阶段 6A 新增，阶段 7A 接入真实会员组判定）：`points*` 维度
 * （`points`=查看详情、`points_play`=播放、`points_down`=下载，三者各自
 * 独立）经阶段 11「会员变现」计划任务包 11C 落地——`ContentUnlockService`
 * 判定该维度是否已被购买解锁，购买入口 `POST /api/trade/content/unlock`；
 * 会员组维度已由 `UserAccessService` 真实判定
 * （阶段 7A，此前恒为受限的占位实现在本次替换）；"密码"这一维度可经
 * `PasswordUnlockService` 解锁——播放/下载各自独立判定，`pwd`（详情密码）
 * 与对应的 `pwd_play`/`pwd_down` 都非空时须两者都通过校验（与 v10 "先过
 * 详情密码墙、播放器/下载器各自另有一道密码"的双重校验模型一致）。播放/
 * 下载地址不写入缓存前就置空的旧做法在需要"解锁后按身份展示"时无法回滚，
 * 因此这里改为：缓存内部字段 `_play_sources_raw`/`_down_sources_raw` 始终
 * 保存真实地址，对外的 `play_sources`/`down_sources` 由 `present()` 按
 * 当前请求身份现场决定是否置空——密码、会员组判定结果均不写入缓存，
 * 缓存条目对所有身份通用。
 */
final class VodPublicService
{
    /**
     * 列表只缓存前 10 页整份结果，超过的页每次重新取行，不读也不写整页缓存。
     *
     *  起，深页仍会命中「普通分类的 total 缓存」（`VodListTotalCache`）——
     * total 与页码、排序无关，单独缓存；但列表 `SELECT` 仍回源，不能声称整个深页不回源。
     */
    private const MAX_CACHED_PAGE = 10;

    /**
     * 阶段 19K「整体缓存结构化数组」收口：`cachedDetail()` 缓存命中分支的
     * 缺键兜底默认值。`buildDetail()` 返回的详情条目字段集合将来增加新键
     * 时，发布窗口内仍可能读到旧形状的缓存值（`bumpDomain('vod')` 是
     * 主防线，本表是"忘了 bump"时的第二道防线，同 `ConfigService::
     * reconcileWithDefinition()`/19A-2 的既定分工）——用 `$cached +
     * self::DETAIL_SAFE_DEFAULTS` 数组联合运算只给缺失的键补默认值，命中
     * 的键一律保留缓存原值，不覆盖。
     *
     * 默认值全部按"缺键时更保守"（fail closed）取值，不是随便挑的占位符：
     * - 密码/积分锁类字段（`_pwd_*_set`/`_points_*_locked`/`_copyright`）
     *   缺键按"锁住"处理，不能让旧缓存意外放行本该受限的播放/下载/详情；
     * - `_play_sources_raw`/`_down_sources_raw` 缺键按"无可播放地址"处理
     *   （空数组），不能让代码在缺失真实地址时误用未初始化的默认值；
     * - `try_see` 缺键按 0（无试看）处理；
     * - `id`/`type_id` 缺键按 0 处理——这两个是自 v11 上线起就存在的基础
     *   字段，理论上不会真的缺失，这里的 0 只是防御性兜底，不代表"0 是
     *   一个合理的影片/分类 ID"，`0` 在 `UserAccessService::isAllowed()`/
     *   `MptRuleService::isVodUnlocked()` 语境下等价于"未知分类"，与既有
     *   规则表不会有正向匹配，同样落在 fail closed 一侧。
     *
     * @var array<string, mixed>
     */
    private const DETAIL_SAFE_DEFAULTS = [
        'id'                  => 0,
        'type_id'             => 0,
        '_pwd_set'            => true,
        '_pwd_play_set'       => true,
        '_pwd_down_set'       => true,
        '_points_locked'      => true,
        '_points_play_locked' => true,
        '_points_down_locked' => true,
        // 阶段 19N「积分购买单条内容」新增：`purchase` 响应字段用的原始
        // 价格数字（与 `_points*_locked` 同源，见 `buildDetail()`）。缺键
        // 兜底为 0——配合上面三个 `_locked` 默认 true（锁住），短暂出现
        // "锁住但标价 0" 的展示比"锁住却显示了一个瞎猜的价格数字"更安全，
        // 且只会在忘了 `bumpDomain('vod')` 的极窄过渡窗口内出现。
        '_points_price'      => 0,
        '_points_play_price' => 0,
        '_points_down_price' => 0,
        '_copyright'         => true,
        '_play_sources_raw'  => [],
        '_down_sources_raw'  => [],
        'try_see'            => 0,
        // ：新增展示字段，上线前写入的详情缓存没有它，缺键按「没有简介」处理（模板回退正文截取）。
        'blurb'          => '',
        'blurb_fallback' => false,
    ];

    /**
     * `GET /api/vods` 允许的顶层查询键：筛选参数 + 分页 + 排序 + 界面语言
     * `lang`（由 `LangResolver` 消费，这里只是不把它当"未知参数"拒绝）。
     * 出现集合之外的键一律 422（2D2 计划「严格校验：未知参数 422」）。
     *
     * @var array<int, string>
     */
    public const ALLOWED_QUERY_KEYS = [
        'type_id', 'area', 'vod_lang', 'year', 'state', 'version', 'letter',
        'class', 'tag', 'level', 'order', 'page', 'per_page', 'lang', 'plot', 'wd',
        'actor', 'director', 'sort',
        // 
        'ids', 'tid', 'isend', 'name',
    ];

    /**
     * `actor`/`director`=> `vod_person.role`。
     *
     * @var array<string, int>
     */
    private const PERSON_FILTER_ROLES = ['actor' => 1, 'director' => 2];

    /** `actor`/`director` 逗号分隔的姓名最多取前几个（防御：v10 不设上限，这里不让一条请求拼出上百个 LIKE）。 */
    private const PERSON_FILTER_MAX_TERMS = 10;

    /** 演员详情页相关作品上限。 */
    public const ACTOR_WORKS_LIMIT = 100;

    /** 逗号 IN 的筛选参数：键 => `vod` 表对应列名。 */
    private const STRING_FILTER_COLUMNS = [
        'area'     => 'area',
        'vod_lang' => 'lang',
        'state'    => 'state',
        'version'  => 'version',
    ];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly DataCache $dataCache,
        private readonly ConfigService $configService,
        private readonly PasswordUnlockService $passwordUnlock,
        private readonly UserAccessService $userAccess,
        private readonly ContentUnlockService $contentUnlock,
        private readonly MptRuleService $mptRuleService,
        private readonly HookDispatcher $hookDispatcher,
        private readonly ContentVoteService $contentVote,
        private readonly PopedomFilterService $popedomFilter,
        private readonly MeiliSearchGateway $meiliGateway,
        private readonly KanjuThemeConfig $kanjuThemeConfig,
        private readonly TypeVisibilityService $typeVisibility,
        private readonly VodListTotalCache $listTotalCache,
    ) {
    }

    /**
     * ：当前身份对分类有没有「列表」权限——与 {@see list()} 带 `type_id` 时的整页门禁同一判定。按分类逐个取内容的
     * 区块（排行榜、`/vod/last`、看剧主题 feed）先用它跳过无权限的分类，不出那一栏、不取它的条目与总数，不让一个分类拖垮整页。
     */
    public function canListType(int $typeId, string $identity): bool
    {
        return $this->userAccess->isAllowed(ClientIdentity::parseUserId($identity), $typeId, 'list');
    }

    /**
     * ：给列表条目补卡片角标字段。
     *
     * `/vod/last` 经 {@see list()} 取数后，条目已经过 {@see formatListItem()}
     * 裁剪，不包含积分价格；模板重建 `vo` 时因而无法复用
     * `_shared/vod_paytag.twig`。`GET /api/vods` 的条目同样从这里补齐，
     * 供 kanju 主题封面角标使用。这里只读补上 v10 卡片字段名，不把
     * 登录态/已购状态带进页面缓存。
     *
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    public function appendCardPaytagFields(array $items): array
    {
        if ($items === []) {
            return $items;
        }

        $ids = array_values(array_unique(array_filter(
            array_map(static fn (array $item): int => (int) ($item['id'] ?? 0), $items),
            static fn (int $id): bool => $id > 0,
        )));
        if ($ids === []) {
            return $items;
        }

        $rows = Db::name('vod')
            ->whereIn('id', $ids)
            ->field('id,points,points_play')
            ->select()
            ->toArray();
        /** @var array<int, array<string, mixed>> $prices */
        $prices = array_column($rows, null, 'id');

        $typeIds = array_values(array_unique(array_filter(
            array_map(static fn (array $item): int => (int) ($item['type_id'] ?? 0), $items),
            static fn (int $typeId): bool => $typeId > 0,
        )));
        $vipTypeIds = array_fill_keys($this->userAccess->vipExclusiveTypeIds($typeIds), true);

        foreach ($items as $i => $item) {
            $id                                 = (int) ($item['id'] ?? 0);
            $type                               = (int) ($item['type_id'] ?? 0);
            $items[$i]['vod_points']            = (int) ($prices[$id]['points'] ?? 0);
            $items[$i]['vod_points_play']       = (int) ($prices[$id]['points_play'] ?? 0);
            $items[$i]['type_is_vip_exclusive'] = isset($vipTypeIds[$type]) ? 1 : 0;
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $query           原始查询参数（含 `page`/`per_page`/`lang`）
     * @param bool                 $includeMidnight 只给已过午夜门闸（`MidnightAccess`）的 kanjutheme 午夜侧调用：不排除午夜剧场分类
     * @param bool                 $typeGate        带 `type_id` 时按分类浏览权限整页拒绝（403）。页面里的列表标签取数（首页焦点文字区等，
     *                                              v10 `{maccms:vod type="…"}` → `model/Vod.php:140` `listCacheData()`）传 false：v10 标签
     *                                              不做分类权限判定，分类不存在或无权时只是没有数据
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query, string $lang, string $identity, bool $includeMidnight = false, bool $typeGate = true): array
    {
        $this->assertNoUnknownKeys($query);

        $page    = $this->queryInt($query, 'page', 1);
        $perPage = $this->queryInt($query, 'per_page', 20);
        // ：web `/map`、`/plot` 不经 VodPublicListValidate，超大页码让 offset 溢出成 float
        Pagination::assertPageWithinMax($page);
        $filters = $this->normalizeFilters($query);

        // ：web 请求按会员组隐藏分类（v10 `popedom_filter`）；进入 `$filters`，因此也进入列表缓存键。
        // ：叠加 kanjutheme 午夜剧场分类（含子分类），未过门闸的公开列表不漏出。
        // 只有已过 MidnightAccess 的午夜侧调用方显式传 `$includeMidnight` 才放行——不看请求里的 type_id，
        // 否则 `GET /api/vods?type_id=<午夜分类>` 不过门闸就能取片。
        $excludeTypeIds = array_values(array_unique(array_merge(
            $this->popedomFilter->hiddenTypeIds(),
            $includeMidnight ? [] : $this->kanjuThemeConfig->publicExcludedTypeIds(),
        )));
        if ($excludeTypeIds !== []) {
            $filters['exclude_type_ids'] = $excludeTypeIds;
        }

        // 阶段 7「用户与账号」计划任务包 7A：按 v10 `label_type()` 行为
        // （`application/common/controller/All.php:430`）对照——只有明确带
        // `type_id` 筛选（浏览某一具体分类）才做整页级拒绝；不带 `type_id`
        // 的跨分类列表没有可判定的分类级权限，不查权限（同 v10 注释原话）。
        // 这是"整页拒绝"，不是"逐条过滤"：命中即 403，不返回该分类下任何
        // 条目的信息（含总数），避免通过总数侧信道推断分类是否存在内容。
        if ($typeGate && !empty($filters['type_id']) && !$this->userAccess->isAllowed(ClientIdentity::parseUserId($identity), $filters['type_id'], 'list')) {
            throw new ApiException(ErrorCode::Forbidden);
        }

        // ：随机次序不读不写列表缓存（v10 `$use_rand ? null : Cache::get()`）。
        if ($page > self::MAX_CACHED_PAGE || $filters['order'] === ContentListOrder::RANDOM) {
            $result          = $this->buildList($filters, $page, $perPage, $lang);
            $result['items'] = $this->appendCardPaytagFields($result['items']);

            return $result;
        }

        $key = $this->cacheKey->make('vod', $lang, 'list:' . $this->filterCacheRest($filters, $page, $perPage));

        /** @var array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}|null $cached */
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $result          = $this->buildList($filters, $page, $perPage, $lang);
        $result['items'] = $this->appendCardPaytagFields($result['items']);
        // ：采集入库不再整域作废影片缓存，公开数据最多晚 10 分钟，所以寿命硬上限 600 秒
        // （`page_cache.data_ttl_seconds` 更大也按 600，见 `DataCache::VOD_PUBLIC_MAX_TTL_SECONDS`）。
        $this->dataCache->put($key, $result, min(DataCache::VOD_PUBLIC_MAX_TTL_SECONDS, $this->dataCache->ttl()));

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id, string $lang, string $identity): array
    {
        $cached = $this->cachedDetail($id, $lang);

        if ($cached === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->present($cached, $identity);
    }

    /**
     * 详情密码（`vod.pwd`）状态：没设密码或影片不可见时 `null`；
     * 否则 `pending` = 当前身份尚未验证，`url`/`text` 照 v10 `detail_pwd.html`——有获取密码的地址给地址，没有时直接给密码。
     *
     * @return array{pending: bool, url: string, text: string}|null
     */
    public function detailPassword(int $id, string $lang, string $identity): ?array
    {
        $cached = $this->cachedDetail($id, $lang);
        if ($cached === null || !$cached['_pwd_set']) {
            return null;
        }

        /** @var array{pwd: string, pwd_url: string}|null $row */
        $row = Db::name('vod')->where('id', $id)->field('pwd,pwd_url')->find();
        $url = (string) ($row['pwd_url'] ?? '');

        return [
            'pending' => !$this->passwordUnlock->isUnlocked('vod', 'view', $id, $identity),
            'url'     => $url,
            'text'    => $url === '' ? (string) ($row['pwd'] ?? '') : '',
        ];
    }

    /**
     * 影片所属分类 id，只读详情缓存（不查库、不组装展示数据）；`null` 表示影片不可见。供 web 详情页在读页面缓存之前
     * 判定会员组权限——缓存命中时不能为此多跑 `webVodPage()` 那一串查询。
     */
    public function webTypeId(int $id, string $lang): ?int
    {
        $cached = $this->cachedDetail($id, $lang);

        return $cached === null ? null : (int) $cached['type_id'];
    }

    /**
     * web 影片详情页数据；`null` 表示影片不可见（404）。
     *
     * @return array{vod: array<string, mixed>, type: array<string, mixed>}|null
     */
    public function webVodPage(int $id, string $lang, string $identity): ?array
    {
        $cached = $this->cachedDetail($id, $lang);
        if ($cached === null) {
            return null;
        }

        return [
            'vod'  => $this->present($cached, $identity),
            'type' => $this->resolveTypeRef((int) $cached['type_id'], $lang),
        ];
    }

    /**
     * web 播放页数据；`null` 表示影片不可见（404）；sid/nid 不存在时照 v10 出空线路。形状与 `episodePage()` 一致（含 `player_js`），
     * 另带 `gate`（{@see playPageGate()}）：受限时照 v10 `label_vod_play()` 照常渲染，地址已由 `present()`
     * 清空，页面按 `gate` 显示购买/升级引导或 iframe。phpstan 无法从 `episodePage()` 的通用签名精确推导出字面量键集合的
     * shape array，故此处按其真实返回类型标注。
     *
     * @return array<string, mixed>|null
     */
    public function webPlayPage(int $id, int $sid, int $nid, string $lang, string $identity): ?array
    {
        $cached = $this->cachedDetail($id, $lang);
        if ($cached === null) {
            return null;
        }

        $vod  = $this->present($cached, $identity);
        $page = $this->episodePage($vod, $vod['play_sources'], $sid, $nid, true);

        /** @var array<string, mixed> $episode */
        $episode      = $page['episode'];
        $page['gate'] = $this->playPageGate($cached, $identity, (bool) ($episode['locked'] ?? false));

        return $page;
    }

    /**
     * web 下载页数据（阶段 6A 新增，与 `webPlayPage()` 同构）；`null` 表示影片不可见（404），sid/nid 不存在同 `webPlayPage()`。
     * 另带 `gate`（{@see downPageGate()}），受限时照常渲染。同上，按 `episodePage()` 的真实返回类型标注
     * （不含 `player_js`）。
     *
     * @return array<string, mixed>|null
     */
    public function webDownPage(int $id, int $sid, int $nid, string $lang, string $identity): ?array
    {
        $cached = $this->cachedDetail($id, $lang);
        if ($cached === null) {
            return null;
        }

        $vod  = $this->present($cached, $identity);
        $page = $this->episodePage($vod, $vod['down_sources'], $sid, $nid, false);

        $page['gate'] = $this->downPageGate($cached, $identity);

        return $page;
    }

    /** 播放页/下载页的页面状态：可正常播放/下载。 */
    public const PAGE_OK = 'ok';

    /** 受限：照常渲染，地址清空，显示购买/升级引导（v10 `$popedom.code>1`）。 */
    public const PAGE_LOCKED = 'locked';

    /** 播放器区/下载区是指向独立播放器页/下载器页的 iframe（v10 `All.php:900-908`：试看、内容/播放/下载密码、`copyright_status=4`）。 */
    public const PAGE_EMBED = 'embed';

    /** 版权片：资源已关闭（v10 `copyright_status=1` 的提示）。 */
    public const PAGE_CLOSED = 'closed';

    /**
     * 播放页状态（v10 `label_vod_play('play')` + `check_user_popedom($type_id, 3, …, 'play', $info, $trysee)`）：
     *
     * - 版权片（`copyrightLocks()`）：`copyright_status=4` 时 `embed`（独立播放器页出版权提示），1 时 `closed`；
     * - 除内容页密码与播放密码外仍被拦（积分、mpt、会员组）或当前集按集计价未购：`locked`，`code` 照 v10——会员组不放行为
     *   3001（`no_popedom`），积分未购为 3003（带 `points`）；
     * - 内容页密码或播放密码未验证、试看态：`embed`（独立播放器页出密码表单 / 试看计时）；
     * - 否则 `ok`。
     *
     * @param array<string, mixed> $cached
     *
     * @return array{state: string, reason: string, code: int, points: int, trysee: int}
     */
    private function playPageGate(array $cached, string $identity, bool $episodeLocked): array
    {
        $id = (int) $cached['id'];
        if ($this->copyrightLocks($cached, 'play')) {
            $embed = (int) $this->configService->get('site')['copyright_status'] === CopyrightNoticeService::PHASE_PLAYER;

            return self::pageGate($embed ? self::PAGE_EMBED : self::PAGE_CLOSED, 'copyright');
        }

        [$playAllowedByGroup, $playTrysee] = $this->playGroupState($cached, $identity);
        if ($this->isPlayBlocked($cached, $identity, $playAllowedByGroup, $playTrysee, true, true)) {
            return $this->lockedGate($cached, $identity, $playAllowedByGroup || $playTrysee, 'play');
        }
        if ($episodeLocked) {
            return self::pageGate(self::PAGE_LOCKED, 'points', 3003, (int) $cached['_points_play_price']);
        }

        if ($cached['_pwd_set'] && !$this->passwordUnlock->isUnlocked('vod', 'view', $id, $identity)) {
            return self::pageGate(self::PAGE_EMBED, 'detail_password');
        }
        if ($cached['_pwd_play_set'] && !$this->passwordUnlock->isUnlocked('vod', 'play', $id, $identity)) {
            return self::pageGate(self::PAGE_EMBED, 'play_password');
        }
        if ($playTrysee) {
            return self::pageGate(self::PAGE_EMBED, 'trysee', 3002, 0, $this->userAccess->tryseeMinutes((int) $cached['try_see']));
        }

        return self::pageGate(self::PAGE_OK, '', 1);
    }

    /**
     * 下载页状态（v10 `label_vod_play('down')`，`down.html:55-100`）：版权片（`copyright_status=1`）`closed`；除下载密码外仍被拦 `locked`
     * （会员组不放行 1001，积分未购 3003）；下载密码未验证 `embed`（下载器页出密码表单）；否则 `ok`。
     *
     * @param array<string, mixed> $cached
     *
     * @return array{state: string, reason: string, code: int, points: int, trysee: int}
     */
    private function downPageGate(array $cached, string $identity): array
    {
        if ($this->copyrightLocks($cached, 'down')) {
            return self::pageGate(self::PAGE_CLOSED, 'copyright');
        }

        if ($this->isDownBlocked($cached, $identity, true)) {
            $groupAllows = $this->userAccess->isAllowed(ClientIdentity::parseUserId($identity), (int) $cached['type_id'], 'down');

            return $this->lockedGate($cached, $identity, $groupAllows, 'down');
        }

        if ($cached['_pwd_down_set'] && !$this->passwordUnlock->isUnlocked('vod', 'down', (int) $cached['id'], $identity)) {
            return self::pageGate(self::PAGE_EMBED, 'down_password');
        }

        return self::pageGate(self::PAGE_OK, '', 1);
    }

    /**
     * 被拦下时的原因与 v10 码：会员组不放行（播放 3001，下载 1001），否则积分未购（3003，价格取该维度，整片未购详情价时取详情价），
     * 再否则 mpt 规则或详情密码（3001/1001，不带价格）。播放维度不判详情密码：#1669 起 `isPlayBlocked()`
     * 忽略内容密码、只差它时由 `playPageGate()` 给 `embed`，走到这里的播放维度拦截原因只可能是 mpt；下载维度不忽略，照旧。
     *
     * @param array<string, mixed> $cached
     * @param 'play'|'down'        $dimension
     *
     * @return array{state: string, reason: string, code: int, points: int, trysee: int}
     */
    private function lockedGate(array $cached, string $identity, bool $groupAllows, string $dimension): array
    {
        $noPopedom = $dimension === 'play' ? 3001 : 1001;
        if (!$groupAllows) {
            return self::pageGate(self::PAGE_LOCKED, 'group', $noPopedom);
        }

        $userId = ClientIdentity::parseUserId($identity);
        $id     = (int) $cached['id'];
        if (!$this->userAccess->isPointsExempt($userId)) {
            if ($cached['_points_locked'] && !$this->contentUnlock->isUnlocked($userId, 'vod', 'view', $id)) {
                if (!$this->vodViewPointsBypassedByPlayUnlock($cached, $userId)) {
                    return self::pageGate(self::PAGE_LOCKED, 'points', 3003, (int) $cached['_points_price']);
                }
            }
            if ($cached['_points_' . $dimension . '_locked'] && !$this->contentUnlock->requiresCoordinates('vod', $dimension) && !$this->contentUnlock->isUnlocked($userId, 'vod', $dimension, $id)) {
                return self::pageGate(self::PAGE_LOCKED, 'points', 3003, (int) $cached['_points_' . $dimension . '_price']);
            }
        }

        $detailPassword = $dimension === 'down' && $cached['_pwd_set'] && !$this->passwordUnlock->isUnlocked('vod', 'view', $id, $identity);

        return self::pageGate(self::PAGE_LOCKED, $detailPassword ? 'detail_password' : 'mpt', $noPopedom);
    }

    /**
     * v11 详情 `view` 与播放 `play` 分维度记解锁；v10 播放页购片（`ajax_buy_popedom` type=4）只写 play。
     * 整片 play 已购时，播放页不应再被 view 积分锁拦住。
     *
     * @param array<string, mixed> $cached
     */
    private function vodViewPointsBypassedByPlayUnlock(array $cached, int $userId): bool
    {
        if (!$cached['_points_play_locked']) {
            return false;
        }
        if ($this->contentUnlock->requiresCoordinates('vod', ContentUnlockService::DIMENSION_PLAY)) {
            return false;
        }

        return $this->contentUnlock->isUnlocked($userId, 'vod', ContentUnlockService::DIMENSION_PLAY, (int) $cached['id']);
    }

    /**
     * 版权片在当前 `site.copyright_status` 下是否锁住该维度的地址：播放只在 1（播放页「资源已关闭」，
     * `vod/play.html` 判 `eq 1`）与 4（播放器页出提示，`Vod::player()`）时锁；下载只在 1 时锁（`vod/down.html:55`）。
     * 0、2（只有详情页出提示）照常；3 由播放页控制器出提示页（`Play::show()`），地址本身不锁，同 v10。
     *
     * @param array<string, mixed> $cached
     * @param 'play'|'down'        $dimension
     */
    private function copyrightLocks(array $cached, string $dimension): bool
    {
        if (!(bool) $cached['_copyright']) {
            return false;
        }
        $status = (int) $this->configService->get('site')['copyright_status'];

        return $status === 1 || ($dimension === 'play' && $status === CopyrightNoticeService::PHASE_PLAYER);
    }

    /**
     * @return array{state: string, reason: string, code: int, points: int, trysee: int}
     */
    private static function pageGate(string $state, string $reason, int $code = 1, int $points = 0, int $trysee = 0): array
    {
        return ['state' => $state, 'reason' => $reason, 'code' => $code, 'points' => $points, 'trysee' => $trysee];
    }

    /**
     * 播放页 / 下载页能否进页面缓存：影片设了详情密码或本维度（播放/下载）密码时不能——游客的密码解锁状态按 IP 区分
     * （`PasswordUnlockService`），缓存会把一个已解锁游客看到的页面发给其它游客。其余维度（积分、会员组、mpt）对同一类游客结果恒定。
     * 影片不存在/不可见时返回 true（渲染即 404，`PageCacheGate` 不写非 200 响应）。
     *
     * @param 'play'|'down' $dimension
     */
    public function episodePageCacheable(int $id, string $dimension, string $lang): bool
    {
        $cached = $this->cachedDetail($id, $lang);
        if ($cached === null) {
            return true;
        }

        return !$cached['_pwd_set'] && !$cached[$dimension === 'play' ? '_pwd_play_set' : '_pwd_down_set'];
    }

    /**
     * 影片全部播放（下载）线路的集坐标 `[sid, nid]`。
     * 取未按访客过滤的原始线路——过滤与锁由页面自身判定，渲染出 404 的集计入失败。
     *
     * @param 'play'|'down' $dimension
     *
     * @return array<int, array{int, int}>
     */
    public function episodeCoordinates(int $id, string $dimension, string $lang): array
    {
        $cached = $this->cachedDetail($id, $lang);
        if ($cached === null) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $sources */
        $sources     = $cached[$dimension === 'play' ? '_play_sources_raw' : '_down_sources_raw'];
        $coordinates = [];
        foreach ($sources as $source) {
            /** @var array<int, array<string, mixed>> $urls */
            $urls = $source['urls'] ?? [];
            foreach ($urls as $url) {
                $coordinates[] = [(int) $source['sid'], (int) $url['nid']];
            }
        }

        return $coordinates;
    }

    public const GATE_OK       = 'ok';
    public const GATE_PASSWORD = 'password';
    public const GATE_BLOCKED  = 'blocked';

    /**
     * 独立播放器页 / 下载器页的门禁。v10 先做权限判定（不通过走错误页），再看本维度
     * 密码（没通过渲染 `player_pwd`/`downer_pwd`）。这里同样先判除内容页密码与本维度密码之外的全部维度（积分、mpt、会员组，
     * 与 `webPlayPage()`/`webDownPage()` 同一套判定），被拦下 `blocked`；只差内容页密码或本维度密码 `password`（带
     * `vod` 展示数据、`password_url` 与验证类型 `type`）；否则 `ok`。影片不可见同样 `blocked`。版权片不在这里判
     * （由调用方按 `copyright_status` 决定是否渲染提示页）。
     *
     * @param 'play'|'down' $dimension
     *
     * @return array{
     *     state: string,
     *     vod: array<string, mixed>|null,
     *     password_url: string,
     *     password: string,
     *     type: int,
     *     dimension: 'view'|'play'|'down'
     * }
     */
    public function playerGate(int $id, string $dimension, string $lang, string $identity): array
    {
        $blocked = [
            'state'        => self::GATE_BLOCKED,
            'vod'          => null,
            'password_url' => '',
            'password'     => '',
            'type'         => 0,
            'dimension'    => $dimension,
        ];
        $cached = $this->cachedDetail($id, $lang);
        if ($cached === null) {
            return $blocked;
        }

        if ($dimension === 'play') {
            [$playAllowedByGroup, $playTrysee] = $this->playGroupState($cached, $identity);
            if ($this->isPlayBlocked($cached, $identity, $playAllowedByGroup, $playTrysee, true, true)) {
                return $blocked;
            }
            if ($cached['_pwd_set'] && !$this->passwordUnlock->isUnlocked('vod', 'view', $id, $identity)) {
                $passwordType      = 1;
                $passwordDimension = 'view';
            } elseif ($cached['_pwd_play_set'] && !$this->passwordUnlock->isUnlocked('vod', 'play', $id, $identity)) {
                $passwordType      = 4;
                $passwordDimension = 'play';
            } else {
                return ['state' => self::GATE_OK, 'vod' => null, 'password_url' => '', 'password' => '', 'type' => 0, 'dimension' => $dimension];
            }
        } else {
            if ($this->isDownBlocked($cached, $identity, true)) {
                return $blocked;
            }
            if (!$cached['_pwd_down_set'] || $this->passwordUnlock->isUnlocked('vod', 'down', $id, $identity)) {
                return ['state' => self::GATE_OK, 'vod' => null, 'password_url' => '', 'password' => '', 'type' => 0, 'dimension' => $dimension];
            }
            $passwordType      = 5;
            $passwordDimension = 'down';
        }

        /** @var array{pwd: string, pwd_url: string, pwd_play: string, pwd_play_url: string, pwd_down: string, pwd_down_url: string}|null $row */
        $row   = Db::name('vod')->where('id', $id)->field('pwd,pwd_url,pwd_play,pwd_play_url,pwd_down,pwd_down_url')->find();
        $field = $passwordDimension === 'view' ? 'pwd' : 'pwd_' . $passwordDimension;

        return [
            'state'        => self::GATE_PASSWORD,
            'vod'          => $this->present($cached, $identity),
            'password_url' => (string) ($row[$field . '_url'] ?? ''),
            'password'     => (string) ($row[$field] ?? ''),
            'type'         => $passwordType,
            'dimension'    => $passwordDimension,
        ];
    }

    /**
     * 播放/下载两个维度对 `$identity` 是否仍锁定（阶段 19L「v10 旧入口兼容」
     * 计划批次五验收返工新增，供 `api.php/vod/get_play_info`/`get_down_info`
     * 复用）：判定与 `present()` 给 `play_sources`/`down_sources` 置空地址时
     * 完全同一口径——`isPlayBlocked()`/`isDownBlocked()`（积分、mpt、会员组、
     * 访问密码）或版权片即为锁定。`null` 表示影片不可见（未审核/回收站/
     * 不存在）。
     *
     * ：按集计价（`vod_points_type=false`）且该维度收费、会员非积分豁免时，积分锁是逐集的，
     * `isPlayBlocked()`/`isDownBlocked()` 不再整体判定它。此时 `play_episodes`/`down_episodes` 是已购坐标集合
     * （键 `"sid:nid"`，值 `true`），调用方据此逐集置空；传了 `$sid`/`$nid`（`get_play_info`/`get_down_info`）
     * 时，`play`/`down` 在该集未购时也为 `true`。其余情形两个集合恒为 `null`（整片粒度，只看布尔）。
     *
     * @return array{play: bool, down: bool, play_episodes: array<string, true>|null, down_episodes: array<string, true>|null}|null
     */
    public function mediaLockState(int $id, string $identity, ?int $sid = null, ?int $nid = null): ?array
    {
        $cached = $this->cachedDetail($id, $this->defaultLang());
        if ($cached === null) {
            return null;
        }

        [$playAllowedByGroup, $playTrysee] = $this->playGroupState($cached, $identity);

        $userId = ClientIdentity::parseUserId($identity);
        $exempt = $this->userAccess->isPointsExempt($userId);

        $state = [
            'play'          => $this->copyrightLocks($cached, 'play') || $this->isPlayBlocked($cached, $identity, $playAllowedByGroup, $playTrysee),
            'down'          => $this->copyrightLocks($cached, 'down') || $this->isDownBlocked($cached, $identity),
            'play_episodes' => null,
            'down_episodes' => null,
        ];

        foreach (['play' => ['_points_play_locked', ContentUnlockService::DIMENSION_PLAY], 'down' => ['_points_down_locked', ContentUnlockService::DIMENSION_DOWN]] as $flag => [$lockedKey, $dimension]) {
            if (!$cached[$lockedKey] || $exempt || !$this->contentUnlock->requiresCoordinates('vod', $dimension)) {
                continue;
            }

            $set = [];
            foreach ($this->contentUnlock->unlockedCoordinates($userId, 'vod', $dimension, $id) as $coordinate) {
                $set[$coordinate['sid'] . ':' . $coordinate['nid']] = true;
            }
            $state[$flag . '_episodes'] = $set;

            if ($sid !== null && $nid !== null && !isset($set[$sid . ':' . $nid])) {
                $state[$flag] = true;
            }
        }

        return $state;
    }

    /**
     * `webPlayPage()`/`webDownPage()` 共用的"定位线路 + 定位集数 + 取
     * 前后集"逻辑，两者字段集合只差 `player_js`（下载线路没有播放器 JS）。
     *
     * ：线路不存在（`sid` 越界，或线路因播放器/下载器停用、不存在被过滤掉）、集数不存在时照 v10 `label_vod_play()`
     * 照常出页（`All.php:839-889`：取不到线路与集时地址、`from`、`server`、`note` 都是空串，`link_pre` 照 `nid>1` 给上一集，
     * `link_next` 为空），这里给空线路、空集，`missing=true`；不再返回 `null`（404）。影片本身不可见仍由调用方 404。
     *
     * @param array<string, mixed>        $vod
     * @param array<int, array<string, mixed>> $sources
     *
     * @return array<string, mixed>
     */
    private function episodePage(array $vod, array $sources, int $sid, int $nid, bool $withPlayerJs): array
    {
        $source = null;
        /** @var array<string, mixed> $candidate */
        foreach ($sources as $candidate) {
            if ((int) $candidate['sid'] === $sid) {
                $source = $candidate;

                break;
            }
        }

        /** @var array<int, array<string, mixed>> $urls */
        $urls         = $source === null ? [] : $source['urls'];
        $episodeIndex = null;
        foreach ($urls as $index => $url) {
            if ((int) $url['nid'] === $nid) {
                $episodeIndex = $index;

                break;
            }
        }
        if ($source === null || $episodeIndex === null) {
            $result = [
                'vod'     => $vod,
                'source'  => ['sid' => $sid, 'flag' => '', 'server' => '', 'note' => '', 'urls' => $urls],
                'episode' => ['nid' => $nid, 'name' => '', 'url' => ''],
                'prev'    => $nid > 1 ? ['nid' => $nid - 1, 'name' => ''] : null,
                'next'    => null,
                'missing' => true,
            ];
            if ($withPlayerJs) {
                $result['player_js'] = '';
            }

            return $result;
        }

        $prev = $episodeIndex > 0 ? ['nid' => $urls[$episodeIndex - 1]['nid'], 'name' => $urls[$episodeIndex - 1]['name']] : null;
        $next = isset($urls[$episodeIndex + 1]) ? ['nid' => $urls[$episodeIndex + 1]['nid'], 'name' => $urls[$episodeIndex + 1]['name']] : null;

        $result = [
            'vod'     => $vod,
            'source'  => $source,
            'episode' => $urls[$episodeIndex],
            'prev'    => $prev,
            'next'    => $next,
            'missing' => false,
        ];

        if ($withPlayerJs) {
            $result['player_js'] = '/player/' . $source['flag'] . '.js';
        }

        return $result;
    }

    /**
     * 该影片在已启用语言集合中，哪些语言存在非空 `name` 译文（web 页 hreflang
     * alternates 用；默认语言恒视为"存在"）。
     *
     * @return array<int, string>
     */
    public function translatedLangs(int $vodId): array
    {
        $default = $this->defaultLang();
        $langs   = [$default];

        $rows = Db::name('vod_i18n')->where('vod_id', $vodId)->select()->toArray();
        foreach ($rows as $row) {
            if ((string) $row['lang'] !== $default && (string) $row['name'] !== '') {
                $langs[] = (string) $row['lang'];
            }
        }

        return $langs;
    }

    public function defaultLang(): string
    {
        return (string) $this->configService->get('lang')['default'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cachedDetail(int $id, string $lang): ?array
    {
        $key = $this->cacheKey->make('vod', $lang, 'detail:' . $id);

        /** @var array<string, mixed>|false|null $cached */
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            return $cached === false ? null : $cached + self::DETAIL_SAFE_DEFAULTS;
        }

        $result = $this->buildDetail($id, $lang);

        // ：同列表，详情缓存寿命也硬上限 600 秒（采集入库不再作废影片域）。
        $this->dataCache->put($key, $result ?? false, min(DataCache::VOD_PUBLIC_MAX_TTL_SECONDS, $this->dataCache->ttl()));

        return $result;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function assertNoUnknownKeys(array $query): void
    {
        foreach (array_keys($query) as $key) {
            if (!in_array($key, self::ALLOWED_QUERY_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * @param array<string, mixed> $query
     */
    private function queryInt(array $query, string $key, int $default): int
    {
        return array_key_exists($key, $query) ? (int) $query[$key] : $default;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function normalizeFilters(array $query): array
    {
        $filters = [];

        if (array_key_exists('type_id', $query)) {
            // 阶段 7A 独立审核 P3：显式传 type_id=0（或负数）与其它非法查询
            // 参数同一口径拒绝——0/负数不是任何真实分类 id，此前会被下面
            // `!empty($filters['type_id'])` 的权限判定分支当"未筛选"悄悄
            // 放过，变成返回全部影片而不是报错，容易让调用方误以为分类 0
            // 存在或筛选生效了。
            $typeId = (int) $query['type_id'];
            if ($typeId <= 0) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $filters['type_id'] = $typeId;
        }

        // ：v10 `area`/`lang`/`state`/`version`/`letter`/`level` 逗号 IN，`year` 精确或区间；`'0'` 照 v10 `!empty` 视为没传。
        $filters += ContentListFilters::common($query, true, self::STRING_FILTER_COLUMNS);

        // （v10 `Vod::listData()` 的 `plot`/`wd`）：`plot` 只认 '0'/'1'，其它值照 v10 忽略；
        // `wd` 按片名/别名包含匹配。
        $plot = $this->stringFilterValue($query, 'plot');
        if ($plot === '0' || $plot === '1') {
            $filters['plot'] = (int) $plot;
        }
        $wd = $this->stringFilterValue($query, 'wd');
        if ($wd !== null && trim($wd) !== '') {
            $filters['wd'] = trim($wd);
        }

        $filters['class'] = $this->stringFilterValue($query, 'class');
        $filters['tag']   = $this->stringFilterValue($query, 'tag');

        foreach (array_keys(self::PERSON_FILTER_ROLES) as $param) {
            $terms = $this->personTerms($this->stringFilterValue($query, $param));
            if ($terms !== []) {
                $filters[$param] = $terms;
            }
        }

        // （v10 `Vod.php::listCacheData()`：`ids`、`tid`、`isend`、`name` 任一包含）。
        $filters += ContentListFilters::parse($query, ['ids', 'tid', 'isend'], ['name' => 'name'], []);

        $filters['order'] = ContentListOrder::order($this->stringFilterValue($query, 'order'));
        $filters['sort']  = ContentListOrder::sort($this->stringFilterValue($query, 'sort'));

        return $filters;
    }

    /**
     * v10 `mac_like_arr()`：逗号分隔，任一姓名包含即命中。去掉空项（v10 的空项会变成 `%%` 匹配全部，是缺陷不照搬）、去重。
     *
     * @return array<int, string>
     */
    private function personTerms(?string $value): array
    {
        if ($value === null) {
            return [];
        }

        $terms = array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), static fn (string $t): bool => $t !== '')));

        return array_slice($terms, 0, self::PERSON_FILTER_MAX_TERMS);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function stringFilterValue(array $query, string $key): ?string
    {
        if (!array_key_exists($key, $query)) {
            return null;
        }

        $value = $query[$key];
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function filterCacheRest(array $filters, int $page, int $perPage): string
    {
        $normalized             = $filters;
        $normalized['page']     = $page;
        $normalized['per_page'] = $perPage;
        ksort($normalized);

        return hash('sha256', (string) json_encode($normalized));
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    private function buildList(array $filters, int $page, int $perPage, string $lang): array
    {
        $query = $this->visibleQuery();

        if (array_key_exists('exclude_type_ids', $filters)) {
            $query->whereNotIn('type_id', $filters['exclude_type_ids']);
        }

        // ：分类条件挪到 total 之后再加——普通分类的 total 由
        // `VodListTotalCache` 独立缓存（命中时一条 COUNT 都不发），它需要一份**不带**
        // `type_id = ? OR type_id_1 = ?` 的基查询：拆段计数时 `VodTypeListQuery::page()`
        // 自己按「子分类段 / 父分类段」加互斥条件，原 OR 计数则由它自己在克隆上加。
        $typeId = array_key_exists('type_id', $filters) ? (int) $filters['type_id'] : 0;

        if (array_key_exists('plot', $filters)) {
            $query->where('has_plot', $filters['plot']);
        }

        if (array_key_exists('wd', $filters)) {
            // ：#269 合入后公开列表 wd 也走繁简变体（计划偏离 #6）。：Meili 开启时先用 Meili 召回
            // （v10 `MeilisearchListBridge::applyForVod()`，文本筛选为 name/tag/class/actor/director）。
            $this->meiliGateway->applyListKeyword($query, MeiliMid::VOD, (string) $filters['wd'], ['name', 'en'], [
                'tags'      => $filters['tag']   !== null ? [$filters['tag']] : [],
                'classes'   => $filters['class'] !== null ? [$filters['class']] : [],
                'actors'    => $filters['actor']    ?? [],
                'directors' => $filters['director'] ?? [],
            ], $filters['tag'] !== null || $filters['class'] !== null || isset($filters['actor']) || isset($filters['director']) || isset($filters['like:name']));
        }

        foreach (self::PERSON_FILTER_ROLES as $param => $role) {
            if (!array_key_exists($param, $filters)) {
                continue;
            }
            // `%`、`_` 按字面量匹配（v10 不转义，任何姓名里的 `%` 都会变成通配符）。
            $likes = array_map(static fn (string $t): string => '%' . addcslashes($t, "%_\\") . '%', $filters[$param]);
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM vod_person WHERE vod_person.vod_id = vod.id AND vod_person.role = ' . $role . ' AND ('
                . implode(' OR ', array_fill(0, count($likes), 'vod_person.name LIKE ?')) . '))',
                $likes,
            );
        }

        if ($filters['tag'] !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM content_tag INNER JOIN tag ON tag.id = content_tag.tag_id WHERE content_tag.mid = 1 AND content_tag.rid = vod.id AND tag.name = ?)',
                [$filters['tag']],
            );
        }

        if ($filters['class'] !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM content_class INNER JOIN class ON class.id = content_class.class_id WHERE content_class.mid = 1 AND content_class.rid = vod.id AND class.name = ?)',
                [$filters['class']],
            );
        }

        ContentListFilters::apply($query, $filters);

        // ：普通分类（带 `type_id`、非 `rnd`、无复杂筛选）的 total 单独缓存，跨页、跨纯排序复用；
        // 深页（`page > MAX_CACHED_PAGE`）因此不再每次重复 `think_count`，但分页 `SELECT` 仍回源。
        // 其余情况保持改前口径：先加分类条件与排序（`rnd` 的窗口收窄也在排序里）再计数。
        if ($this->listTotalCache->cacheable($filters)) {
            $total = $this->listTotalCache->total($query, $filters);
            if ($typeId > 0) {
                VodListTotalCache::applyTypeCondition($query, $typeId);
            }
            ContentListOrder::apply($query, $filters['order'], $filters['sort'], $perPage, $this->configService, array_key_exists('ids', $filters));
        } else {
            if ($typeId > 0) {
                VodListTotalCache::applyTypeCondition($query, $typeId);
            }
            ContentListOrder::apply($query, $filters['order'], $filters['sort'], $perPage, $this->configService, array_key_exists('ids', $filters));
            $total = (clone $query)->count();
        }
        // ：先按排序取当前页 id 再取整行，`content` 等宽列不进 filesort（同 #1419 的后台列表）。
        $rows = DeferredPage::rows($query, $page, $perPage, static fn (array $ids): array => Db::name('vod')->whereIn('id', $ids)->select()->toArray());

        $defaultLang  = $this->defaultLang();
        $ids          = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $translations = $ids === [] || $lang === $defaultLang ? [] : $this->i18nForIds($ids, $lang);

        $items = array_map(
            fn (array $row): array => $this->formatListItem($row, $lang, $defaultLang, $translations[(int) $row['id']] ?? null),
            $rows,
        );

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * 演员详情页「相关作品」：
     * 与 `GET /api/vods?actor=<演员名>` 同一查询（`list()`，可见影片、按当前会员组去掉隐藏分类），`updated_at` 倒序。
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForActor(string $actorName, string $lang, string $identity): array
    {
        if (trim($actorName) === '') {
            return [];
        }

        return $this->list(['actor' => $actorName, 'per_page' => self::ACTOR_WORKS_LIMIT], $lang, $identity)['items'];
    }

    /**
     * 角色详情页的所属影片：列表项形状另加 `type_name`。
     * 角色页恒按游客身份缓存，所以按游客组判定 `popedom_filter`；影片不可见或分类被隐藏时返回 `null`。
     *
     * @return array<string, mixed>|null
     */
    public function cardForRole(int $vodId, string $lang): ?array
    {
        if ($vodId <= 0) {
            return null;
        }

        $query  = $this->visibleQuery()->where('id', $vodId);
        $hidden = array_values(array_unique(array_merge(
            $this->popedomFilter->guestHiddenTypeIds(),
            $this->kanjuThemeConfig->publicExcludedTypeIds(),
        )));
        if ($hidden !== []) {
            $query->whereNotIn('type_id', $hidden);
        }
        $row = $query->find();
        if ($row === null) {
            return null;
        }

        $defaultLang = $this->defaultLang();
        $tr          = $lang === $defaultLang ? null : ($this->i18nForIds([$vodId], $lang)[$vodId] ?? null);
        $item        = $this->formatListItem($row, $lang, $defaultLang, $tr);

        $item['type_name'] = (string) Db::name('type')->where('id', $item['type_id'])->value('name');

        return $item;
    }

    /**
     * 可见影片的片名：`$excludeTypeIds` 里分类的影片不返回。
     *
     * @param array<int, int> $ids
     * @param array<int, int> $excludeTypeIds
     *
     * @return array<int, string> id => 片名（非默认语言有译文时用译文）
     */
    public function visibleNames(array $ids, string $lang, array $excludeTypeIds): array
    {
        if ($ids === []) {
            return [];
        }

        // ：与 list/feed 一致，叠加午夜剧场公开排除
        $excludeTypeIds = array_values(array_unique(array_merge(
            $excludeTypeIds,
            $this->kanjuThemeConfig->publicExcludedTypeIds(),
        )));
        $query = $this->visibleQuery()->whereIn('id', $ids);
        if ($excludeTypeIds !== []) {
            $query->whereNotIn('type_id', $excludeTypeIds);
        }
        /** @var array<int, string> $names */
        $names = $query->column('name', 'id');

        if ($names !== [] && $lang !== $this->defaultLang()) {
            foreach ($this->i18nForIds(array_keys($names), $lang) as $id => $tr) {
                if (isset($tr['name']) && (string) $tr['name'] !== '') {
                    $names[$id] = (string) $tr['name'];
                }
            }
        }

        return array_map('strval', $names);
    }

    /**
     * @param array<int, int> $excludeTypeIds 不列出的分类
     *
     * @return array<int, array<string, mixed>>
     */
    public function feed(array $excludeTypeIds = []): array
    {
        $excludeTypeIds = array_values(array_unique(array_merge(
            $excludeTypeIds,
            $this->kanjuThemeConfig->publicExcludedTypeIds(),
        )));
        $query = $this->visibleQuery();
        if ($excludeTypeIds !== []) {
            $query->whereNotIn('type_id', $excludeTypeIds);
        }
        $rows    = $query->field('id,en,name,remarks,content,pic,hits,type_id,updated_at')->order('updated_at', 'desc')->order('id', 'desc')->limit(100)->select()->toArray();
        $typeIds = array_unique(array_column($rows, 'type_id'));
        $types   = $typeIds === [] ? [] : Db::name('type')->whereIn('id', $typeIds)->column('name,en', 'id');
        foreach ($rows as &$row) {
            $row['type_name'] = (string) ($types[$row['type_id']]['name'] ?? '');
            $row['type_en']   = (string) ($types[$row['type_id']]['en'] ?? '');
        }

        return $rows;
    }

    private function visibleQuery(): \think\db\Query
    {
        /** @var \think\db\Query $query */
        $query = Db::name('vod');

        // ：禁用分类（含父分类禁用的子分类）下的内容前台不可见。
        return $this->typeVisibility->excludeDisabled($query->where('status', 1)->whereNull('recycled_at'));
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function i18nForIds(array $ids, string $lang): array
    {
        $rows = Db::name('vod_i18n')->whereIn('vod_id', $ids)->where('lang', $lang)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['vod_id']] = $row;
        }

        return $result;
    }

    /**
     * @param array<string, mixed>      $row
     * @param array<string, mixed>|null $tr
     *
     * @return array<string, mixed>
     */
    private function formatListItem(array $row, string $lang, string $defaultLang, ?array $tr): array
    {
        $useDefault = $lang === $defaultLang;

        [$name, $nameFallback]       = $this->pick($useDefault, (string) $row['name'], $tr['name'] ?? null);
        [$sub, $subFallback]         = $this->pick($useDefault, (string) $row['sub'], $tr['sub'] ?? null);
        [$remarks, $remarksFallback] = $this->pick($useDefault, (string) $row['remarks'], $tr['remarks'] ?? null);
        $sub                         = DisplayText::decodePlainStoredEntities($sub);

        return [
            'id'               => (int) $row['id'],
            'type_id'          => (int) $row['type_id'],
            'type_id_1'        => (int) $row['type_id_1'],
            'name'             => $name,
            'name_fallback'    => $nameFallback,
            'sub'              => $sub,
            'sub_fallback'     => $subFallback,
            'en'               => (string) $row['en'],
            'letter'           => (string) $row['letter'],
            'pic'              => (string) $row['pic'],
            'pic_thumb'        => (string) $row['pic_thumb'],
            'remarks'          => $remarks,
            'remarks_fallback' => $remarksFallback,
            'year'             => (int) $row['year'],
            'area'             => (string) $row['area'],
            'lang'             => (string) $row['lang'],
            'state'            => (string) $row['state'],
            'version'          => (string) $row['version'],
            'score'            => (float) $row['score'],
            'hits'             => (int) $row['hits'],
            'hits_day'         => (int) $row['hits_day'],
            'hits_week'        => (int) $row['hits_week'],
            'hits_month'       => (int) $row['hits_month'],
            'is_end'           => (int) $row['is_end'],
            'updated_at'       => $row['updated_at'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildDetail(int $id, string $lang): ?array
    {
        $row = $this->visibleQuery()->where('id', $id)->find();
        if ($row === null) {
            return null;
        }

        $defaultLang = $this->defaultLang();
        $tr          = $lang === $defaultLang ? null : Db::name('vod_i18n')->where('vod_id', $id)->where('lang', $lang)->find();

        $pwdSet     = (string) $row['pwd']      !== '';
        $pwdPlaySet = (string) $row['pwd_play'] !== '';
        $pwdDownSet = (string) $row['pwd_down'] !== '';

        // 阶段 19N：三个维度的价格统一经 `ContentUnlockService::resolvePrice()`
        // 算（consults `vod_points_type`），不再直接读 `points_play`/
        // `points_down` 列——`unlock()` 购买时用的是同一份口径，见该方法
        // 类文档「价格与锁不一致」的告诫。
        $viewPrice = $this->contentUnlock->resolvePrice('vod', ContentUnlockService::DIMENSION_VIEW, $row);
        $playPrice = $this->contentUnlock->resolvePrice('vod', ContentUnlockService::DIMENSION_PLAY, $row);
        $downPrice = $this->contentUnlock->resolvePrice('vod', ContentUnlockService::DIMENSION_DOWN, $row);

        $pointsLocked     = $viewPrice > 0;
        $pointsPlayLocked = $playPrice > 0;
        $pointsDownLocked = $downPrice > 0;

        // 阶段 6A 之前：单一 `restricted` 标志一算出来就把 url 提前置空、
        // 写进缓存——密码解锁后无法"回滚"，因为真实地址根本没进过缓存。
        // 现在一律以 `blankUrls=false` 取真实地址存进内部字段
        // `_play_sources_raw`/`_down_sources_raw`，是否展示由 `present()`
        // 按请求方身份现场决定（`isPlayBlocked()`/`isDownBlocked()`），
        // 从不把密码或解锁状态本身写入缓存。
        $playSourcesRaw = $this->buildSources($id, 'vod_play_source', 'vod_play_url', 'player', false, $lang, $defaultLang, true);
        $downSourcesRaw = $this->buildSources($id, 'vod_down_source', 'vod_down_url', 'downloader', false, $lang, $defaultLang, false);

        [$content, $contentFallback] = $this->pick($lang === $defaultLang, (string) ($row['content'] ?? ''), $tr['content'] ?? null);
        // ：v10 详情页「简介」与 SEO 描述用 `vod_blurb`；译文口径同 art/manga（`vod_i18n.blurb` 为空回落原文）。
        [$blurb, $blurbFallback] = $this->pick($lang === $defaultLang, (string) ($row['blurb'] ?? ''), $tr['blurb'] ?? null);

        // ：area/lang/state/version 等补充可译字段与 tags/classes 照 v10 只在详情叠加译文（`mac_content_lang_overlay()`），列表仍是原文
        return array_merge($this->formatListItem($row, $lang, $defaultLang, $tr), [
            'content'          => $content,
            'content_fallback' => $contentFallback,
            'blurb'            => $blurb,
            'blurb_fallback'   => $blurbFallback,
            'area'             => ContentI18nOverlay::text($tr, 'area', (string) $row['area']),
            'lang'             => ContentI18nOverlay::text($tr, 'language', (string) $row['lang']),
            'state'            => ContentI18nOverlay::text($tr, 'state', (string) $row['state']),
            'version'          => ContentI18nOverlay::text($tr, 'version', (string) $row['version']),
            'pic_slide'        => (string) $row['pic_slide'],
            'pic_screenshot'   => PlayListCodec::screenshotItems($row['pic_screenshot']),
            'total'            => (int) $row['total'],
            'serial'           => (string) $row['serial'],
            'tv'               => (string) $row['tv'],
            'weekday'          => (string) $row['weekday'],
            'duration'         => (string) $row['duration'],
            'pubdate'          => (string) $row['pubdate'],
            'douban_id'        => (int) $row['douban_id'],
            'douban_score'     => (float) $row['douban_score'],
            'jump_url'         => (string) $row['jump_url'],
            'copyright'        => (int) $row['copyright'],
            'try_see'          => (int) $row['try_see'],
            // 阶段 6C「顶踩与评分」独立审核裁定：详情补充展示字段，`score`
            // 已经存在（上面 formatListItem() 就有），这里只补 up/down/
            // score_num——三者与 score 同源（buffer:flush 落库后的值，
            // 见 ContentDiggFlusher/ContentScoreFlusher），跟 score/hits 一样
            // 存在"异步落库延迟"，不是实时值。
            'up'        => (int) $row['up'],
            'down'      => (int) $row['down'],
            'score_num' => (int) $row['score_num'],
            'persons'   => $this->groupPersons($id),
            'tags'      => ContentI18nOverlay::names($tr, 'tag', $this->namesFor($id, 'content_tag', 'tag', 'tag_id')),
            'classes'   => ContentI18nOverlay::names($tr, 'class', $this->namesFor($id, 'content_class', 'class', 'class_id')),
            'plots'     => $this->plotsFor($id),
            // `present()` 按身份重算并覆盖这两个字段与 `access_restricted`；
            // 这里的空数组/false 只是"缓存条目内部结构完整"的占位，从不会
            // 被任何调用方直接读取（`cachedDetail()` 的返回值只喂给
            // `present()`/`isPlayBlocked()`/`isDownBlocked()`，不再直接对外）。
            'play_sources'        => [],
            'down_sources'        => [],
            'access_restricted'   => false,
            'trysee_minutes'      => 0,
            '_pwd_set'            => $pwdSet,
            '_pwd_play_set'       => $pwdPlaySet,
            '_pwd_down_set'       => $pwdDownSet,
            '_points_locked'      => $pointsLocked,
            '_points_play_locked' => $pointsPlayLocked,
            '_points_down_locked' => $pointsDownLocked,
            '_points_price'       => $viewPrice,
            '_points_play_price'  => $playPrice,
            '_points_down_price'  => $downPrice,
            '_copyright'          => (int) $row['copyright'] === 1,
            '_play_sources_raw'   => $playSourcesRaw,
            '_down_sources_raw'   => $downSourcesRaw,
        ]);
    }

    /**
     * 按请求方身份把缓存条目（内部结构，含 `_*` 字段）转成对外可见形状：
     * `play_sources`/`down_sources` 是否置空、`access_restricted` 是否为
     * true，均现场决定，缓存条目本身对所有身份通用。
     *
     * @param array<string, mixed> $cached
     *
     * @return array<string, mixed>
     */
    private function present(array $cached, string $identity): array
    {
        $userId = ClientIdentity::parseUserId($identity);
        $id     = (int) $cached['id'];

        [$playAllowedByGroup, $playTrysee] = $this->playGroupState($cached, $identity);

        $playBlocked = $this->isPlayBlocked($cached, $identity, $playAllowedByGroup, $playTrysee);
        $downBlocked = $this->isDownBlocked($cached, $identity);

        $out = $cached;

        /** @var array<int, array<string, mixed>> $playRaw */
        $playRaw = $cached['_play_sources_raw'];
        /** @var array<int, array<string, mixed>> $downRaw */
        $downRaw = $cached['_down_sources_raw'];

        $out['play_sources']      = ($playBlocked || $this->copyrightLocks($cached, 'play')) ? self::blankSourceUrls($playRaw) : $playRaw;
        $out['down_sources']      = ($downBlocked || $this->copyrightLocks($cached, 'down')) ? self::blankSourceUrls($downRaw) : $downRaw;
        $out['access_restricted'] = $playBlocked || $downBlocked;

        // （v10 `applyVodDownEpisodeLocks()`）：按集计价（`vod_points_type=false`）且该维度收费时，
        // 积分锁不再是整片粒度——逐集判定，未购集 `url` 置空并带 `locked: true`，已购/豁免的集保留地址。
        // `isPlayBlocked()`/`isDownBlocked()` 在这种模式下已跳过该维度的积分检查（见两者注释）。
        $pointsExempt     = $this->userAccess->isPointsExempt($userId);
        $anyEpisodeLocked = false;
        if ($cached['_points_play_locked'] && $this->contentUnlock->requiresCoordinates('vod', ContentUnlockService::DIMENSION_PLAY)) {
            /** @var array<int, array<string, mixed>> $playSources */
            $playSources         = $out['play_sources'];
            $out['play_sources'] = $this->applyEpisodeLocks($playSources, ContentUnlockService::DIMENSION_PLAY, $userId, $id, $pointsExempt, $anyEpisodeLocked);
        }
        if ($cached['_points_down_locked'] && $this->contentUnlock->requiresCoordinates('vod', ContentUnlockService::DIMENSION_DOWN)) {
            /** @var array<int, array<string, mixed>> $downSources */
            $downSources         = $out['down_sources'];
            $out['down_sources'] = $this->applyEpisodeLocks($downSources, ContentUnlockService::DIMENSION_DOWN, $userId, $id, $pointsExempt, $anyEpisodeLocked);
        }
        $out['access_restricted'] = $out['access_restricted'] || $anyEpisodeLocked;

        // 试看：仅在"未被直接的 play 权限放行、但该组放行 trysee"且最终未
        // 被其它维度（密码/积分/版权）拦下时才非零——分钟数本身只是"播放器
        // 该在第几分钟截断"的提示，v11 侧不做任何截断（v11 取舍 3：截断属
        // 前端/主题）。
        $out['trysee_minutes'] = ($playTrysee && !$playBlocked)
            ? $this->userAccess->tryseeMinutes((int) $cached['try_see'])
            : 0;

        // 阶段 19N「积分购买单条内容」要求 4：三个维度各自的「需购买/价格/
        // 已购」结构化数据，取代此前只能从 `access_restricted` 这一个笼统
        // 布尔猜原因（密码？会员组？积分？）的展示口径。`required`/`points`
        // 与 `isPlayBlocked()`/`isDownBlocked()` 判定同源（`_points*_locked`/
        // `_points*_price`，`buildDetail()` 里由 `ContentUnlockService::
        // resolvePrice()` 统一算出），`unlocked` 现查 `content_unlock`；
        // `$pointsExempt`（返工新增）与 `isPlayBlocked()`/`isDownBlocked()`
        // 用的是同一个判定，豁免会员即便实际没买也展示 `unlocked=true`。
        $out['purchase'] = [
            'view' => $this->contentUnlock->purchaseState($userId, 'vod', ContentUnlockService::DIMENSION_VIEW, $id, (bool) $cached['_points_locked'], (int) $cached['_points_price'], $pointsExempt),
            'play' => $this->contentUnlock->purchaseState($userId, 'vod', ContentUnlockService::DIMENSION_PLAY, $id, (bool) $cached['_points_play_locked'], (int) $cached['_points_play_price'], $pointsExempt),
            'down' => $this->contentUnlock->purchaseState($userId, 'vod', ContentUnlockService::DIMENSION_DOWN, $id, (bool) $cached['_points_down_locked'], (int) $cached['_points_down_price'], $pointsExempt),
        ];

        $digg        = $this->contentVote->displayedDigg('vod', $id);
        $out['up']   = $digg['up'];
        $out['down'] = $digg['down'];

        unset(
            $out['_pwd_set'], $out['_pwd_play_set'], $out['_pwd_down_set'],
            $out['_points_locked'], $out['_points_play_locked'], $out['_points_down_locked'],
            $out['_points_price'], $out['_points_play_price'], $out['_points_down_price'],
            $out['_copyright'],
            $out['_play_sources_raw'], $out['_down_sources_raw'],
        );

        // 钩子点"内容详情数据输出"（阶段 18「插件体系」计划任务包 18A）：
        // 插件只能通过 `ext` 贡献**新增**顶层键（如 18D `mpt` 标注是否
        // 需付费/已解锁），不能覆盖已有键——与 `$out` 键名冲突的贡献会被
        // 丢弃，防止插件覆盖核心字段（`id`/`play_sources` 等）。
        $detailOutputResult = $this->hookDispatcher->filter(PluginRegistry::HOOK_VOD_DETAIL_OUTPUT, [
            'id'       => $out['id'] ?? null,
            'identity' => $identity,
            'ext'      => [],
        ]);
        if (is_array($detailOutputResult) && is_array($detailOutputResult['ext'] ?? null)) {
            foreach ($detailOutputResult['ext'] as $key => $value) {
                if (!array_key_exists($key, $out)) {
                    $out[$key] = $value;
                }
            }
        }

        return $out;
    }

    /**
     * 播放动作的会员组维度状态（阶段 7A）：`[是否直接放行 play, 是否处于
     * 试看态]`。抽成独立方法供 `present()`/`webPlayPage()` 共用同一次
     * 判定，避免两处各自调用 `UserAccessService` 却可能因为身份解析/参数
     * 传递失误而算出不一致的结果。
     *
     * @param array<string, mixed> $cached
     *
     * @return array{0: bool, 1: bool}
     */
    private function playGroupState(array $cached, string $identity): array
    {
        $userId = ClientIdentity::parseUserId($identity);
        $typeId = (int) $cached['type_id'];

        $allowed = $this->userAccess->isAllowed($userId, $typeId, 'play');
        $trysee  = !$allowed && $this->userAccess->isAllowed($userId, $typeId, 'trysee');

        return [$allowed, $trysee];
    }

    /**
     * 播放是否仍被拦：`points`（查看详情）与 `points_play`（播放）各自
     * 独立经 `ContentUnlockService` 判定是否已购买解锁（阶段 11「会员
     * 变现」计划任务包 11C）——两个维度都设了价，必须两者都已解锁才放行
     * （详情本身锁着时，即使单独买了播放也进不到能播放的前提）；会员组
     * 维度改为调用 `UserAccessService`（阶段 7A）——组既不直接放行
     * `play` 也不放行 `trysee` 时才算组维度拦下，处于"试看"状态视为未拦
     * （分钟数在 `present()` 里输出，播放器侧截断，本方法不关心）；最后
     * `pwd`（详情密码）与 `pwd_play`（播放密码）两者非空时须都通过
     * `PasswordUnlockService` 校验，与 v10 双重密码墙模型一致。
     *
     * `$playAllowedByGroup`/`$playTrysee` 由 `present()` 算好传入，避免
     * `present()`/本方法各自重复调用一次 `UserAccessService`
     * （其内部虽有 Redis 缓存，仍应避免同一请求内的重复往返）。
     *
     * 阶段 18「插件体系」计划任务包 18D「mpt（会员付费点播）」新增一道
     * 独立维度：按分类/专题批量定价的规则（`plugin_mpt_rule`，11C 覆盖
     * 不到的粒度——11C 的价格来源是内容表自己的价格列，只能一片一片
     * 定价）。`MptRuleService::isVodUnlocked()` 内部已经处理"`mpt` 插件
     * 未启用/没有命中任何规则时不拦"，与上面几个维度一样是"命中即拦、
     * 放行条件独立判定"，互不替代（同一部影片可以同时被 11C 的
     * `points_play` 与 18D 的分类规则各自拦一次，两边都要解锁才放行）。
     * **`isVodUnlocked()` 同时被 `isDownBlocked()` 对称调用**（独立审核
     * P0 返工：第一版只接入本方法、遗漏下载维度，导致命中 mpt 规则但
     * 11C 三个价格列均为 0 的影片——这正是 mpt 的目标使用场景，站长不
     * 想逐片定价才会用分类/专题批量定价——下载地址完全绕开付费墙）。
     *
     * 阶段 19N 返工：积分维度前置一道 `UserAccessService::isPointsExempt()`
     * 判断（v10 `check_user_popedom()` 的 `max($group_ids) < 3` 落点）——
     * 豁免会员两个 `_points*_locked` 检查整体跳过，不查是否已购买；不影响
     * mpt/会员组/密码三个维度（各自独立生效，见类文档「维度粒度」）。
     *
     * @param array<string, mixed> $cached
     */
    private function isPlayBlocked(
        array $cached,
        string $identity,
        bool $playAllowedByGroup,
        bool $playTrysee,
        bool $ignorePlayPassword = false,
        bool $ignoreDetailPassword = false,
    ): bool {
        $id     = (int) $cached['id'];
        $userId = ClientIdentity::parseUserId($identity);

        if (!$this->userAccess->isPointsExempt($userId)) {
            if ($cached['_points_locked'] && !$this->contentUnlock->isUnlocked($userId, 'vod', 'view', $id)) {
                if (!$this->vodViewPointsBypassedByPlayUnlock($cached, $userId)) {
                    return true;
                }
            }

            // 按集计价时 play 积分锁是逐集的（`present()` 的 `applyEpisodeLocks()`），这里只管整片粒度。
            if ($cached['_points_play_locked'] && !$this->contentUnlock->requiresCoordinates('vod', 'play') && !$this->contentUnlock->isUnlocked($userId, 'vod', 'play', $id)) {
                return true;
            }
        }

        if (!$this->mptRuleService->isVodUnlocked($userId, (int) $cached['type_id'], $id)) {
            return true;
        }

        if (!$playAllowedByGroup && !$playTrysee) {
            return true;
        }

        if (!$ignoreDetailPassword && $cached['_pwd_set'] && !$this->passwordUnlock->isUnlocked('vod', 'view', $id, $identity)) {
            return true;
        }

        // ：独立播放器页先判其余维度，只差播放密码时改渲染密码页（`playerGate()`）。
        return !$ignorePlayPassword && $cached['_pwd_play_set'] && !$this->passwordUnlock->isUnlocked('vod', 'play', $id, $identity);
    }

    /**
     * 同 `isPlayBlocked()`，下载维度；`down` 动作没有试看这一说（v10 同一
     * 口径：`down`/`downer` 调用 `check_user_popedom()` 时从不传 `$trysee`
     * 参数，恒为 0），组维度直接看 `UserAccessService::isAllowed(...,'down')`。
     *
     * 阶段 18「插件体系」计划任务包 18D「mpt（会员付费点播）」：与
     * `isPlayBlocked()` 对称调用 `MptRuleService::isVodUnlocked()`
     * （独立审核 P0 返工）——`plugin_mpt_unlock` 没有 dimension 列，一次
     * 解锁对播放与下载两个维度同时生效，不是"只解锁播放"。第一版只在
     * `isPlayBlocked()` 里接入，本方法完全没有 mpt 检查，命中 mpt 规则、
     * 11C 三个价格列均为 0（mpt 的目标使用场景：站长不想逐片定价）的
     * 影片下载地址会被完整明文返回，等同于播放门禁形同虚设。
     *
     * @param array<string, mixed> $cached
     */
    private function isDownBlocked(array $cached, string $identity, bool $ignoreDownPassword = false): bool
    {
        $id     = (int) $cached['id'];
        $userId = ClientIdentity::parseUserId($identity);

        if (!$this->userAccess->isPointsExempt($userId)) {
            if ($cached['_points_locked'] && !$this->contentUnlock->isUnlocked($userId, 'vod', 'view', $id)) {
                return true;
            }

            if ($cached['_points_down_locked'] && !$this->contentUnlock->requiresCoordinates('vod', 'down') && !$this->contentUnlock->isUnlocked($userId, 'vod', 'down', $id)) {
                return true;
            }
        }

        if (!$this->mptRuleService->isVodUnlocked($userId, (int) $cached['type_id'], $id)) {
            return true;
        }

        $typeId = (int) $cached['type_id'];
        if (!$this->userAccess->isAllowed($userId, $typeId, 'down')) {
            return true;
        }

        if ($cached['_pwd_set'] && !$this->passwordUnlock->isUnlocked('vod', 'view', $id, $identity)) {
            return true;
        }

        return !$ignoreDownPassword && $cached['_pwd_down_set'] && !$this->passwordUnlock->isUnlocked('vod', 'down', $id, $identity);
    }

    /**
     * 按集计价的逐集上锁：每集带 `locked`，未购集 `url` 置空。`$exempt`（会员组积分豁免）时
     * 全部不锁。已购坐标一次查询取出（不逐集查库）。
     *
     * @param array<int, array<string, mixed>> $sources
     *
     * @return array<int, array<string, mixed>>
     */
    private function applyEpisodeLocks(array $sources, string $dimension, int $userId, int $vodId, bool $exempt, bool &$anyLocked): array
    {
        $unlocked = [];
        if (!$exempt) {
            foreach ($this->contentUnlock->unlockedCoordinates($userId, 'vod', $dimension, $vodId) as $coordinate) {
                $unlocked[$coordinate['sid'] . ':' . $coordinate['nid']] = true;
            }
        }

        foreach ($sources as &$source) {
            /** @var array<int, array<string, mixed>> $urls */
            $urls = $source['urls'];
            foreach ($urls as &$url) {
                $locked = !$exempt && !isset($unlocked[(int) $source['sid'] . ':' . (int) $url['nid']]);
                if ($locked) {
                    $url['url'] = '';
                    $anyLocked  = true;
                }
                $url['locked'] = $locked;
            }
            unset($url);
            $source['urls'] = $urls;
        }
        unset($source);

        return $sources;
    }

    /**
     * @param array<int, array<string, mixed>> $sources
     *
     * @return array<int, array<string, mixed>>
     */
    private static function blankSourceUrls(array $sources): array
    {
        foreach ($sources as &$source) {
            /** @var array<int, array<string, mixed>> $urls */
            $urls = $source['urls'];
            foreach ($urls as &$url) {
                $url['url'] = '';
            }
            unset($url);
            $source['urls'] = $urls;
        }
        unset($source);

        return $sources;
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function groupPersons(int $vodId): array
    {
        $roleMap = ['actor' => 1, 'director' => 2, 'writer' => 3, 'behind' => 4];
        $result  = ['actor' => [], 'director' => [], 'writer' => [], 'behind' => []];

        $persons = Db::name('vod_person')->where('vod_id', $vodId)->order('role', 'asc')->order('sort', 'asc')->select()->toArray();
        $byRole  = array_flip($roleMap);
        foreach ($persons as $person) {
            $roleKey = $byRole[(int) $person['role']] ?? null;
            if ($roleKey !== null) {
                $result[$roleKey][] = (string) $person['name'];
            }
        }

        return $result;
    }

    /**
     * @return array<int, array{nid: int, name: string, detail: string}>
     */
    private function plotsFor(int $vodId): array
    {
        $plots = Db::name('vod_plot')->where('vod_id', $vodId)->order('nid', 'asc')->select()->toArray();

        return array_map(static fn (array $p): array => [
            'nid'    => (int) $p['nid'],
            'name'   => (string) $p['name'],
            'detail' => (string) $p['detail'],
        ], $plots);
    }

    /**
     * @return array<int, string>
     */
    private function namesFor(int $vodId, string $relationTable, string $dictTable, string $dictIdColumn): array
    {
        $ids = Db::name($relationTable)->where('mid', 1)->where('rid', $vodId)->order('sort', 'asc')->column($dictIdColumn);
        if ($ids === []) {
            return [];
        }

        /** @var array<int, string> $namesById */
        $namesById = Db::name($dictTable)->whereIn('id', $ids)->column('name', 'id');

        return array_values(array_filter(array_map(
            static fn (int|string $id): ?string => $namesById[(int) $id] ?? null,
            $ids,
        )));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildSources(int $vodId, string $sourceTable, string $urlTable, string $dictTable, bool $blankUrls, string $lang, string $defaultLang, bool $isPlayer): array
    {
        $sources = Db::name($sourceTable)->where('vod_id', $vodId)->order('sid', 'asc')->select()->toArray();
        if ($sources === []) {
            return [];
        }

        $flags    = array_values(array_unique(array_column($sources, 'flag')));
        $dictRows = Db::name($dictTable)->whereIn('code', $flags)->where('status', 1)->select()->toArray();
        /** @var array<string, array<string, mixed>> $dictByCode */
        $dictByCode = array_column($dictRows, null, 'code');

        $sourceIds = array_map(static fn (array $s): int => (int) $s['id'], $sources);
        $urls      = Db::name($urlTable)->whereIn('source_id', $sourceIds)->order('sid', 'asc')->order('nid', 'asc')->select()->toArray();

        $urlsBySource = [];
        foreach ($urls as $url) {
            $urlsBySource[(int) $url['source_id']][] = $url;
        }

        $result    = [];
        $sortBySid = [];
        foreach ($sources as $source) {
            $flag = (string) $source['flag'];
            $dict = $dictByCode[$flag] ?? null;
            if ($dict === null) {
                continue;
            }

            $options = $this->decodeOptions($dict['options'] ?? null);
            /** @var array<string, mixed> $i18n */
            $i18n                          = (array) ($options['i18n'] ?? []);
            $translatedShowName            = $i18n[$lang]['show_name'] ?? null;
            [$showName, $showNameFallback] = $this->pick($lang === $defaultLang, (string) $dict['show_name'], is_string($translatedShowName) ? $translatedShowName : null);

            $urlItems = array_map(static fn (array $u): array => [
                'name' => (string) $u['name'],
                'url'  => $blankUrls ? '' : (string) $u['url'],
                'nid'  => (int) $u['nid'],
            ], $urlsBySource[(int) $source['id']] ?? []);

            // ：线路提示（v10 `player_info.tip`，默认模板播放页显示前 20 字）。播放器取 `tip` 列，
            // 下载器取 `options.tip`；非默认语言有非空译文时用译文（v10 `mac_config_lang_overlay()`）。
            $tip           = $isPlayer ? (string) $dict['tip'] : (string) ($options['tip'] ?? '');
            $translatedTip = $i18n[$lang]['tip'] ?? null;
            if ($lang !== $defaultLang && is_string($translatedTip) && $translatedTip !== '') {
                $tip = $translatedTip;
            }

            $entry = [
                'flag'               => $flag,
                'server'             => (string) $source['server'],
                'show_name'          => $showName,
                'show_name_fallback' => $showNameFallback,
                'tip'                => $tip,
            ];

            if ($isPlayer) {
                $entry['target']    = (int) $dict['target'];
                $entry['is_parse']  = (int) $dict['is_parse'];
                $entry['parse_url'] = (string) $dict['parse_url'];
            }

            $entry['note'] = (string) $source['note'];
            $entry['sid']  = (int) $source['sid'];
            $entry['urls'] = $urlItems;

            $result[(int) $source['sid']]    = $entry;
            $sortBySid[(int) $source['sid']] = (int) $dict['sort'];
        }

        // v10 `player_sort`（出厂开）：按播放器 / 下载器 `sort` 重排线路，并列按 `sid`；开关关闭时保持 `sid`
        // 顺序。数组顺序变、每条的真实 `sid` 值不变。排序后的结果会进详情缓存，所以 `legacy.player_sort`
        // 变更要让 `vod` 域缓存失效（`ConfigService::update()`）。
        if ((bool) $this->configService->get('legacy')['player_sort'] && count($result) > 1) {
            $ordered = [];
            foreach (PlayerSourceOrder::orderedSids($sortBySid) as $sid) {
                $ordered[] = $result[$sid];
            }

            return $ordered;
        }

        return array_values($result);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeOptions(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        $decoded = (array) json_decode((string) $raw, true);

        return $decoded;
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private function pick(bool $useDefault, string $defaultValue, ?string $translated): array
    {
        if ($useDefault || $translated === null || $translated === '') {
            return [$defaultValue, !$useDefault];
        }

        return [$translated, false];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveTypeRef(int $typeId, string $lang): array
    {
        $type = Db::name('type')->where('id', $typeId)->find();
        if ($type === null) {
            return ['id' => $typeId, 'en' => '', 'name' => '', 'name_fallback' => false];
        }

        $defaultLang = $this->defaultLang();
        $tr          = $lang === $defaultLang ? null : Db::name('type_i18n')->where('type_id', $typeId)->where('lang', $lang)->find();

        [$name, $nameFallback] = $this->pick($lang === $defaultLang, (string) $type['name'], $tr['name'] ?? null);

        return [
            'id'            => (int) $type['id'],
            'en'            => (string) $type['en'],
            'name'          => $name,
            'name_fallback' => $nameFallback,
        ];
    }

    /**
     * 详情页相关推荐：同分类热门，排除当前。
     *
     * @return list<array{id: int, name: string, pic: string, pic_thumb: string, type_name: string, url: string, href: string, remarks: string}>
     */
    public function detailRelatedItems(int $vodId, int $typeId, string $lang, string $identity, int $limit = 24): array
    {
        if ($typeId <= 0 || $limit <= 0) {
            return [];
        }

        try {
            $list = $this->list(
                ['type_id' => $typeId, 'per_page' => max($limit + 12, 36), 'order' => 'hits'],
                $lang,
                $identity,
            );
        } catch (\Throwable) {
            return [];
        }

        $out = [];
        foreach ($list['items'] as $it) {
            $rid  = (int) ($it['id'] ?? 0);
            $name = trim((string) ($it['name'] ?? ''));
            if ($rid <= 0 || $rid === $vodId || $name === '') {
                continue;
            }
            $out[] = [
                'id'        => $rid,
                'name'      => $name,
                'pic'       => (string) ($it['pic'] ?? ''),
                'pic_thumb' => (string) ($it['pic_thumb'] ?? ''),
                'type_name' => (string) ($it['type_name'] ?? ''),
                'url'       => '/vod/' . $rid,
                'href'      => '/vod/' . $rid,
                'remarks'   => (string) ($it['remarks'] ?? ''),
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * 同分类相邻视频（按 id）。
     *
     * @return array{id: int, name: string}|null
     */
    public function detailAdjacentVod(int $vodId, int $typeId, string $direction): ?array
    {
        if ($typeId <= 0 || $vodId <= 0 || !in_array($direction, ['prev', 'next'], true)) {
            return null;
        }

        try {
            $query = $this->visibleQuery()
                ->where('type_id', $typeId)
                ->field('id,name');
            if ($direction === 'prev') {
                $row = $query->where('id', '<', $vodId)->order('id', 'desc')->find();
            } else {
                $row = $query->where('id', '>', $vodId)->order('id', 'asc')->find();
            }
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($row)) {
            return null;
        }
        $rid  = (int) ($row['id'] ?? 0);
        $name = trim((string) ($row['name'] ?? ''));
        if ($rid <= 0 || $name === '') {
            return null;
        }

        return ['id' => $rid, 'name' => $name];
    }
}
