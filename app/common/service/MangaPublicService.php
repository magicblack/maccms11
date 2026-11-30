<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\PlayListCodec;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSearchGateway;
use app\common\service\trade\ContentUnlockService;
use app\common\util\CacheKey;
use app\common\util\ClientIdentity;
use app\common\util\ContentI18nOverlay;
use app\common\util\ContentListFilters;
use app\common\util\ContentListOrder;
use think\facade\Db;

/**
 * 前台漫画查询（阶段 3C「文章漫画前台」计划）：`GET /api/mangas`、
 * `GET /api/mangas/{id}`、`GET /api/mangas/{id}/chapters/{sid}/{nid}` 与
 * web 详情/阅读页共用的数据组装。不修改 `MangaService`（后台读写），本类
 * 只读，且只读可见漫画（`status=1 AND recycled_at IS NULL`）——口径与 2D2
 * `VodPublicService`/`ArtPublicService` 一致。
 *
 * 受限判定（计划第 1 节；阶段 7A 更正会员组维度）：会员组
 * （`UserAccessService::isAllowed(...,'detail')`），或 `pwd` 非空，或
 * `points>0`/`points_detail>0`——满足任一条件即 `access_restricted=true`，
 * 受限时详情/目录元数据照常输出（章节名不受影响），但单章 `pages`/`url`
 * 置空。
 *
 * 密码解锁（阶段 6A「播放/阅读/下载流程」计划新增，阶段 7A 接入真实会员组
 * 判定）：与 `ArtPublicService` 同一套模型——`points`/`points_detail` 合并
 * 成单一维度 `view`，经阶段 11「会员变现」计划任务包 11C 的
 * `ContentUnlockService` 判定是否已购买解锁，会员组维度已由
 * `UserAccessService` 真实判定（此前恒为受限的占位实现在本次替换）；
 * `pwd` 可经 `PasswordUnlockService` 按请求方
 * 身份（`ClientIdentity`）解锁；缓存条目内部保留 `_pwd_set`/
 * `_points_locked` 两个标记（不含密码原文/解锁状态/会员组判定结果），
 * `isBlocked()` 现场判定。
 */
final class MangaPublicService
{
    /** `mid=12`：漫画模块。 */
    private const MID = 12;

    /** 列表只缓存前 10 页，超过的页每次直接查库，不读也不写缓存。 */
    private const MAX_CACHED_PAGE = 10;

    /**
     * 阶段 19K「整体缓存结构化数组」收口：`cachedDetail()` 缓存命中分支的
     * 缺键兜底默认值，写法与理由同 `VodPublicService::DETAIL_SAFE_DEFAULTS`
     * ——密码/积分锁字段缺键按"锁住"处理（fail closed），`_chapter_sources_
     * full` 缺键按"无章节来源"处理（空数组会让 `chapterFromDetail()` 的
     * `foreach` 找不到任何 `sid`，提前返回 null / 404）。
     *
     * @var array<string, mixed>
     */
    private const DETAIL_SAFE_DEFAULTS = [
        'id'             => 0,
        'type_id'        => 0,
        '_pwd_set'       => true,
        '_points_locked' => true,
        // 阶段 19N：`purchase` 响应字段用的原始价格，缺键兜底 0，理由同
        // `VodPublicService::DETAIL_SAFE_DEFAULTS` 该字段注释。
        '_points_price'         => 0,
        '_chapter_sources_full' => [],
    ];

    /** @var array<int, string> */
    //  新增 `ids`, `tid`, `name`（v10 `listCacheData()` 的分页参数）。
    public const ALLOWED_QUERY_KEYS = ['type_id', 'letter', 'class', 'tag', 'author', 'is_vip', 'age_rating', 'level', 'order', 'page', 'per_page', 'lang', 'wd', 'sort', 'ids', 'tid', 'name'];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly DataCache $dataCache,
        private readonly ConfigService $configService,
        private readonly PasswordUnlockService $passwordUnlock,
        private readonly UserAccessService $userAccess,
        private readonly ContentUnlockService $contentUnlock,
        private readonly PopedomFilterService $popedomFilter,
        private readonly MeiliSearchGateway $meiliGateway,
        private readonly ContentVoteService $contentVote,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query, string $lang, string $identity): array
    {
        $this->assertNoUnknownKeys($query);

        $page    = $this->queryInt($query, 'page', 1);
        $perPage = $this->queryInt($query, 'per_page', 20);
        $filters = $this->normalizeFilters($query);

        // ：web 请求按会员组隐藏分类（v10 `popedom_filter`）；进入 `$filters`，因此也进入列表缓存键。
        $hiddenTypeIds = $this->popedomFilter->hiddenTypeIds();
        if ($hiddenTypeIds !== []) {
            $filters['exclude_type_ids'] = $hiddenTypeIds;
        }

        // 阶段 7A：与 VodPublicService::list() 同一口径，只有明确带
        // `type_id` 筛选才做整页级拒绝。
        if (!empty($filters['type_id']) && !$this->userAccess->isAllowed(ClientIdentity::parseUserId($identity), $filters['type_id'], 'list')) {
            throw new ApiException(ErrorCode::Forbidden);
        }

        // ：随机次序不读不写列表缓存（v10 `$use_rand ? null : Cache::get()`）。
        if ($page > self::MAX_CACHED_PAGE || $filters['order'] === ContentListOrder::RANDOM) {
            return $this->buildList($filters, $page, $perPage, $lang);
        }

        $key = $this->cacheKey->make('manga', $lang, 'list:' . $this->filterCacheRest($filters, $page, $perPage));

        /** @var array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}|null $cached */
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $result = $this->buildList($filters, $page, $perPage, $lang);
        $this->dataCache->put($key, $result);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id, string $lang, string $identity): array
    {
        $result = $this->cachedDetail($id, $lang);

        if ($result === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->present($result, $identity);
    }

    /**
     * `GET /api/mangas/{id}/chapters/{sid}/{nid}`：`null` 表示漫画不可见，
     * 或该 sid/nid 组合不存在（404，两种情况不区分）。
     *
     * @return array<string, mixed>|null
     */
    public function chapter(int $id, int $sid, int $nid, string $lang, string $identity): ?array
    {
        $detail = $this->cachedDetail($id, $lang);
        if ($detail === null) {
            return null;
        }

        return $this->chapterFromDetail($detail, $sid, $nid, $identity);
    }

    /**
     * web 漫画详情页数据；`null` 表示不可见（404）。
     *
     * @return array{manga: array<string, mixed>, type: array<string, mixed>}|null
     */
    public function webMangaPage(int $id, string $lang, string $identity): ?array
    {
        $manga = $this->cachedDetail($id, $lang);
        if ($manga === null) {
            return null;
        }

        return ['manga' => $this->present($manga, $identity), 'type' => $this->resolveTypeRef((int) $manga['type_id'], $lang)];
    }

    /**
     * 详情密码（`manga.pwd`）状态：`null` 表示没设密码或漫画不可见；否则 `pending` = 当前身份尚未解锁，
     * `url`/`text` 照 v10 `detail_pwd`——有获取密码的地址给地址，没有时直接给密码。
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
        $row = Db::name('manga')->where('id', $id)->field('pwd,pwd_url')->find();
        $url = (string) ($row['pwd_url'] ?? '');

        return [
            'pending' => !$this->passwordUnlock->isUnlocked('manga', 'view', $id, $identity),
            'url'     => $url,
            'text'    => $url === '' ? (string) ($row['pwd'] ?? '') : '',
        ];
    }

    /**
     * web 漫画阅读页数据；`null` 表示不可见或 sid/nid 不存在（404）。
     *
     * @return array{manga: array<string, mixed>, type: array<string, mixed>, chapter: array<string, mixed>}|null
     */
    public function webMangaChapterPage(int $id, int $sid, int $nid, string $lang, string $identity): ?array
    {
        $manga = $this->cachedDetail($id, $lang);
        if ($manga === null) {
            return null;
        }

        $chapter = $this->chapterFromDetail($manga, $sid, $nid, $identity);
        if ($chapter === null) {
            return null;
        }

        return ['manga' => $this->present($manga, $identity), 'type' => $this->resolveTypeRef((int) $manga['type_id'], $lang), 'chapter' => $chapter];
    }

    /**
     * 该漫画在已启用语言集合中，哪些语言存在非空 `name` 译文（web 页
     * hreflang alternates 用；默认语言恒视为"存在"）。
     *
     * @return array<int, string>
     */
    public function translatedLangs(int $mangaId): array
    {
        $default = $this->defaultLang();
        $langs   = [$default];

        $rows = Db::name('manga_i18n')->where('manga_id', $mangaId)->select()->toArray();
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
     * @param array<string, mixed> $detail 由 buildDetail()/cachedDetail() 产出
     *
     * @return array<string, mixed>|null
     */
    private function chapterFromDetail(array $detail, int $sid, int $nid, string $identity): ?array
    {
        /** @var array<int, array{sid: int, name: string, chapters: array<int, array{nid: int, name: string, url: string, pages: array<int, string>}>}> $sources */
        $sources = $detail['_chapter_sources_full'];

        $source = null;
        foreach ($sources as $candidate) {
            if ($candidate['sid'] === $sid) {
                $source = $candidate;

                break;
            }
        }
        if ($source === null) {
            return null;
        }

        $chapters     = $source['chapters'];
        $chapterIndex = null;
        foreach ($chapters as $index => $chapterRow) {
            if ($chapterRow['nid'] === $nid) {
                $chapterIndex = $index;

                break;
            }
        }
        if ($chapterIndex === null) {
            return null;
        }

        $restricted = $this->isBlocked($detail, $identity, $sid, $nid);
        $chapter    = $chapters[$chapterIndex];

        $prev = $chapterIndex > 0 ? ['nid' => $chapters[$chapterIndex - 1]['nid'], 'name' => $chapters[$chapterIndex - 1]['name']] : null;
        $next = isset($chapters[$chapterIndex + 1]) ? ['nid' => $chapters[$chapterIndex + 1]['nid'], 'name' => $chapters[$chapterIndex + 1]['name']] : null;

        return [
            'sid'         => $sid,
            'nid'         => $nid,
            'source_name' => $source['name'],
            'name'        => $chapter['name'],
            'url'         => $restricted ? '' : $chapter['url'],
            'pages'       => $restricted ? [] : $chapter['pages'],
            'restricted'  => $restricted,
            'prev'        => $prev,
            'next'        => $next,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cachedDetail(int $id, string $lang): ?array
    {
        $key = $this->cacheKey->make('manga', $lang, 'detail:' . $id);

        /** @var array<string, mixed>|false|null $cached */
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            return $cached === false ? null : $cached + self::DETAIL_SAFE_DEFAULTS;
        }

        $result = $this->buildDetail($id, $lang);

        $this->dataCache->put($key, $result ?? false);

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
            // 阶段 7A 独立审核 P3：与 VodPublicService::normalizeFilters()
            // 同一口径——显式传 0/负数一律 422，不当"未筛选"悄悄放过。
            $typeId = (int) $query['type_id'];
            if ($typeId <= 0) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $filters['type_id'] = $typeId;
        }

        $filters['class']  = $this->stringFilterValue($query, 'class');
        $filters['tag']    = $this->stringFilterValue($query, 'tag');
        $filters['author'] = $this->stringFilterValue($query, 'author');

        // （v10 `listCacheData()` 的 `wd`：`manga_name` + `search_manga_rule`）：名称 + `search.match_manga`
        // 里勾选的 `en`/`sub`。列清单放进 `$filters`，于是也进入列表缓存键——站长改了匹配列不会命中旧结果。
        $wd = $this->stringFilterValue($query, 'wd');
        if ($wd !== null && trim($wd) !== '') {
            $filters['wd']         = trim($wd);
            $filters['wd_columns'] = $this->wdColumns();
        }

        if (array_key_exists('is_vip', $query)) {
            $filters['is_vip'] = (int) $query['is_vip'];
        }
        if (array_key_exists('age_rating', $query)) {
            $filters['age_rating'] = (int) $query['age_rating'];
        }

        // （v10 `Manga.php::listCacheData()`：`ids`、`tid`；`name` v10 读了但不用于任何条件，照 v10 忽略）。
        // ：v10 `letter`（逗号 IN、`0-9`）、`level`（逗号 IN、`all`）；`'0'` 照 v10 `!empty` 视为没传。
        $filters += ContentListFilters::common($query);
        $filters += ContentListFilters::parse($query, ['ids', 'tid'], [], []);

        $filters['order'] = ContentListOrder::order($this->stringFilterValue($query, 'order'));
        $filters['sort']  = ContentListOrder::sort($this->stringFilterValue($query, 'sort'));

        return $filters;
    }

    /**
     * `wd` 匹配的列：`name` 恒在，另加 `search.match_manga` 里勾选的 `en`/`sub`（与 `SearchService` 默认档同一口径）。
     *
     * @return array<int, string>
     */
    private function wdColumns(): array
    {
        $columns = ['name'];
        foreach ((array) ($this->configService->get('search')['match_manga'] ?? []) as $column) {
            if (in_array($column, ['en', 'sub'], true)) {
                $columns[] = $column;
            }
        }

        return array_values(array_unique($columns));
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

        if (array_key_exists('type_id', $filters)) {
            $typeId = $filters['type_id'];
            $query->where(function ($q) use ($typeId): void {
                $q->where('type_id', $typeId)->whereOr('type_id_1', $typeId);
            });
        }

        if ($filters['author'] !== null) {
            $query->where('author', $filters['author']);
        }

        if (array_key_exists('is_vip', $filters)) {
            $query->where('is_vip', $filters['is_vip']);
        }
        if (array_key_exists('age_rating', $filters)) {
            $query->where('age_rating', $filters['age_rating']);
        }

        if (array_key_exists('wd', $filters)) {
            // 繁简变体、`%`/`_` 字面量，同 `VodPublicService`；：Meili 开启时先用 Meili 召回（文本筛选 name/tag/class）。
            $this->meiliGateway->applyListKeyword($query, MeiliMid::MANGA, (string) $filters['wd'], $filters['wd_columns'], [
                'tags'    => $filters['tag']   !== null ? [$filters['tag']] : [],
                'classes' => $filters['class'] !== null ? [$filters['class']] : [],
            ], $filters['tag'] !== null || $filters['class'] !== null || isset($filters['like:name']) || isset($filters['in:name']));
        }

        if ($filters['tag'] !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM content_tag INNER JOIN tag ON tag.id = content_tag.tag_id WHERE content_tag.mid = ? AND content_tag.rid = manga.id AND tag.name = ?)',
                [self::MID, $filters['tag']],
            );
        }

        if ($filters['class'] !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM content_class INNER JOIN class ON class.id = content_class.class_id WHERE content_class.mid = ? AND content_class.rid = manga.id AND class.name = ?)',
                [self::MID, $filters['class']],
            );
        }

        ContentListFilters::apply($query, $filters);
        ContentListOrder::apply($query, $filters['order'], $filters['sort'], $perPage, $this->configService, array_key_exists('ids', $filters));

        $total = (clone $query)->count();

        /** @var \think\db\Query $query */
        $rows = $query->field([
            'id', 'type_id', 'type_id_1', 'name', 'sub', 'en', 'letter', 'author',
            'pic', 'pic_thumb', 'remarks', 'serial', 'total', 'is_vip', 'age_rating',
            'orientation', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month',
            'last_chapter_at', 'updated_at',
        ])->page($page, $perPage)->select()->toArray();

        $ids = array_values(array_map(static fn (array $row): int => (int) $row['id'], $rows));

        $chapterCounts = self::chapterCountsByMangaIds($ids);

        $defaultLang  = $this->defaultLang();
        $translations = $ids === [] || $lang === $defaultLang ? [] : $this->i18nForIds($ids, $lang);

        $items = array_map(
            fn (array $row): array => $this->formatListItem(
                $row,
                $lang,
                $defaultLang,
                $translations[(int) $row['id']]  ?? null,
                $chapterCounts[(int) $row['id']] ?? 0,
            ),
            $rows,
        );

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    private function visibleQuery(): \think\db\Query
    {
        /** @var \think\db\Query $query */
        $query = Db::name('manga');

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
        $rows = Db::name('manga_i18n')->whereIn('manga_id', $ids)->where('lang', $lang)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['manga_id']] = $row;
        }

        return $result;
    }

    /**
     * @param array<string, mixed>      $row
     * @param array<string, mixed>|null $tr
     *
     * @return array<string, mixed>
     */
    private function formatListItem(array $row, string $lang, string $defaultLang, ?array $tr, int $chapterCount): array
    {
        $useDefault = $lang === $defaultLang;

        [$name, $nameFallback]       = $this->pick($useDefault, (string) $row['name'], $tr['name'] ?? null);
        [$sub, $subFallback]         = $this->pick($useDefault, (string) $row['sub'], $tr['sub'] ?? null);
        [$remarks, $remarksFallback] = $this->pick($useDefault, (string) $row['remarks'], $tr['remarks'] ?? null);
        $remarks                     = self::remarksAlignedWithChapterCount($remarks, $chapterCount);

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
            'author'           => (string) $row['author'],
            'pic'              => (string) $row['pic'],
            'pic_thumb'        => (string) $row['pic_thumb'],
            'remarks'          => $remarks,
            'remarks_fallback' => $remarksFallback,
            'serial'           => (string) $row['serial'],
            'total'            => (int) $row['total'],
            'is_vip'           => (int) $row['is_vip'],
            'age_rating'       => (int) $row['age_rating'],
            'orientation'      => (int) $row['orientation'],
            'score'            => (float) $row['score'],
            'hits'             => (int) $row['hits'],
            'hits_day'         => (int) $row['hits_day'],
            'hits_week'        => (int) $row['hits_week'],
            'hits_month'       => (int) $row['hits_month'],
            'chapter_count'    => $chapterCount,
            'last_chapter_at'  => $row['last_chapter_at'],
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
        $tr          = $lang === $defaultLang ? null : Db::name('manga_i18n')->where('manga_id', $id)->where('lang', $lang)->find();

        $pwdSet = (string) $row['pwd'] !== '';

        // 阶段 19N：价格经 `ContentUnlockService::resolvePrice()` 统一算
        // （consults `manga_points_type`），口径同 `ArtPublicService`。
        $pointsPrice  = $this->contentUnlock->resolvePrice('manga', ContentUnlockService::DIMENSION_VIEW, $row);
        $pointsLocked = $pointsPrice > 0;
        // 会员组维度需要请求方身份，缓存构建阶段算不出来，由
        // `present()`/`isBlocked()` 按身份现场补上（阶段 7A，同
        // `ArtPublicService::buildDetail()` 的注释）。
        $restricted = $pwdSet || $pointsLocked;

        [$content, $contentFallback] = $this->pick($lang === $defaultLang, (string) $row['content'], $tr['content'] ?? null);
        [$blurb, $blurbFallback]     = $this->pick($lang === $defaultLang, (string) $row['blurb'], $tr['blurb'] ?? null);

        /** @var array<int, array<string, mixed>> $chapterRows */
        $chapterRows = Db::name('manga_chapter')->where('manga_id', $id)
            ->order('sid', 'asc')->order('nid', 'asc')->select()->toArray();

        $fullSources  = $this->buildChapterSources((string) $row['chapter_from'], $chapterRows);
        $chapterCount = 0;
        foreach ($fullSources as $source) {
            $chapterCount = max($chapterCount, count($source['chapters']));
        }

        $listItemFields = $this->formatListItem($row, $lang, $defaultLang, $tr, $chapterCount);

        return array_merge($listItemFields, [
            'content'           => $content,
            'content_fallback'  => $contentFallback,
            'blurb'             => $blurb,
            'blurb_fallback'    => $blurbFallback,
            'pic_slide'         => (string) $row['pic_slide'],
            'pic_screenshot'    => PlayListCodec::screenshotItems($row['pic_screenshot']),
            'copyright_info'    => (string) $row['copyright_info'],
            'jump_url'          => (string) $row['jump_url'],
            'tags'              => ContentI18nOverlay::names($tr, 'tag', $this->namesFor($id, 'content_tag', 'tag', 'tag_id')),
            'classes'           => ContentI18nOverlay::names($tr, 'class', $this->namesFor($id, 'content_class', 'class', 'class_id')),
            'access_restricted' => $restricted,
            // 阶段 6C：详情补充 up/down/score_num；`present()` 再叠加
            // `ContentVoteService::displayedDigg()` 的缓冲增量（同 Vod）。
            'up'              => (int) $row['up'],
            'down'            => (int) $row['down'],
            'score_num'       => (int) $row['score_num'],
            'chapter_sources' => array_map(static fn (array $source): array => [
                'sid'      => $source['sid'],
                'name'     => $source['name'],
                'chapters' => array_map(static fn (array $c): array => ['nid' => $c['nid'], 'name' => $c['name']], $source['chapters']),
            ], $fullSources),
            '_chapter_sources_full' => $fullSources,
            '_pwd_set'              => $pwdSet,
            '_points_locked'        => $pointsLocked,
            '_points_price'         => $pointsPrice,
        ]);
    }

    /**
     * 按 `chapter_from`（`$$$` 拼接的来源名，按 sid 位置对应）与
     * `manga_chapter` 行重建 `chapter_sources`，逻辑与
     * `MangaService::buildChapterSources()` 一致（sid 位置只是空段时视为
     * "不存在的空档"，不输出）。
     *
     * @param array<int, array<string, mixed>> $chapterRows
     *
     * @return array<int, array{sid: int, name: string, chapters: array<int, array{nid: int, name: string, url: string, pages: array<int, string>}>}>
     */
    private function buildChapterSources(string $chapterFrom, array $chapterRows): array
    {
        $segments = $chapterFrom === '' ? [] : explode('$$$', $chapterFrom);

        $bySid = [];
        foreach ($chapterRows as $row) {
            $bySid[(int) $row['sid']][] = $row;
        }

        $namedSids = [];
        foreach ($segments as $index => $seg) {
            if ($seg !== '') {
                $namedSids[$index + 1] = $seg;
            }
        }

        $allSids = array_values(array_unique(array_merge(array_keys($namedSids), array_keys($bySid))));
        sort($allSids);

        $sources = [];
        foreach ($allSids as $sid) {
            $rows = $bySid[$sid] ?? [];
            usort($rows, static fn (array $a, array $b): int => ((int) $a['nid']) <=> ((int) $b['nid']));

            $sources[] = [
                'sid'      => $sid,
                'name'     => $namedSids[$sid] ?? '',
                'chapters' => array_map(static function (array $r): array {
                    $pages = $r['pages'] === null ? [] : array_values((array) json_decode((string) $r['pages'], true));

                    return [
                        'nid'   => (int) $r['nid'],
                        'name'  => (string) $r['name'],
                        'url'   => (string) $r['url'],
                        'pages' => array_map('strval', $pages),
                    ];
                }, $rows),
            ];
        }

        return $sources;
    }

    /**
     * @return array<int, string>
     */
    private function namesFor(int $mangaId, string $relationTable, string $dictTable, string $dictIdColumn): array
    {
        $ids = Db::name($relationTable)->where('mid', self::MID)->where('rid', $mangaId)->order('sort', 'asc')->column($dictIdColumn);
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
     * 按请求方身份重算 `access_restricted`（阶段 6A 密码解锁、阶段 7A 会员组
     * 判定）并去掉只供内部使用的 `_chapter_sources_full`（含 url/pages，
     * 不在契约 `PublicManga` schema 里）/`_pwd_set`/`_points_locked` 键。
     *
     * @param array<string, mixed> $detail
     *
     * @return array<string, mixed>
     */
    private function present(array $detail, string $identity): array
    {
        $userId = ClientIdentity::parseUserId($identity);

        $detail['access_restricted'] = $this->isBlocked($detail, $identity);
        // ：按话计价（`manga_points_type=false`，出厂默认）且收费时，积分锁是逐话的（`isBlocked()` 不带坐标时
        // 不看积分），详情级 `access_restricted` 在「还有任何一话没买」时为 true；豁免会员不受影响。
        if ($detail['_points_locked'] && $this->contentUnlock->requiresCoordinates('manga', ContentUnlockService::DIMENSION_VIEW) && !$this->userAccess->isPointsExempt($userId)) {
            /** @var array<int, array{chapters: array<int, mixed>}> $fullSources */
            $fullSources                 = $detail['_chapter_sources_full'];
            $totalChapters               = array_sum(array_map(static fn (array $source): int => count($source['chapters']), $fullSources));
            $unlocked                    = count($this->contentUnlock->unlockedCoordinates($userId, 'manga', ContentUnlockService::DIMENSION_VIEW, (int) $detail['id']));
            $detail['access_restricted'] = $detail['access_restricted'] || $unlocked < $totalChapters;
        }
        // 阶段 19N 要求 4：同 `ArtPublicService::present()`；`isPointsExempt()`
        // 与 `isBlocked()` 用的是同一个判定（返工新增）。
        $detail['purchase'] = $this->contentUnlock->purchaseState(
            $userId,
            'manga',
            ContentUnlockService::DIMENSION_VIEW,
            (int) $detail['id'],
            (bool) $detail['_points_locked'],
            (int) $detail['_points_price'],
            $this->userAccess->isPointsExempt($userId),
        );
        unset($detail['_chapter_sources_full'], $detail['_pwd_set'], $detail['_points_locked'], $detail['_points_price']);

        $digg           = $this->contentVote->displayedDigg('manga', (int) $detail['id']);
        $detail['up']   = $digg['up'];
        $detail['down'] = $digg['down'];

        return $detail;
    }

    /**
     * 是否仍被拦：与 `ArtPublicService::isBlocked()` 同一套判定（阶段 7A
     * 接入真实会员组判定，动作 `detail`；阶段 11 任务包 11C 接入
     * `ContentUnlockService` 判定 `points`/`points_detail` 合并维度
     * `view`；阶段 19N 返工新增 `UserAccessService::isPointsExempt()`
     * 前置判断，豁免会员跳过积分检查）。
     *
     * ：`$sid`/`$nid` 仅在按话计价时参与积分判定（同 `ArtPublicService::isBlocked()` 的页码）。
     *
     * @param array<string, mixed> $detail
     */
    private function isBlocked(array $detail, string $identity, ?int $sid = null, ?int $nid = null): bool
    {
        $userId = ClientIdentity::parseUserId($identity);

        if (!$this->userAccess->isPointsExempt($userId) && $detail['_points_locked']) {
            if ($this->contentUnlock->requiresCoordinates('manga', 'view')) {
                if ($sid !== null && $nid !== null && !$this->contentUnlock->isUnlocked($userId, 'manga', 'view', (int) $detail['id'], $sid, $nid)) {
                    return true;
                }
            } elseif (!$this->contentUnlock->isUnlocked($userId, 'manga', 'view', (int) $detail['id'])) {
                return true;
            }
        }

        $typeId = (int) $detail['type_id'];
        if (!$this->userAccess->isAllowed($userId, $typeId, 'detail')) {
            return true;
        }

        if (!$detail['_pwd_set']) {
            return false;
        }

        return !$this->passwordUnlock->isUnlocked('manga', 'view', (int) $detail['id'], $identity);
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
     * 列表/详情展示：「共/更新至/连载至 N话」形态的备注把 N 换成 `manga_chapter` 实数，前缀保持不变
     * （「更新至」不能改成「共」，否则连载中的作品读起来像全本）；无章节或备注不是该形态时原样返回（= v10）。
     * PB `macManga` 列表（{@see \app\common\twig\PageBuilderMacBridge}）共用这一份。
     */
    public static function remarksAlignedWithChapterCount(string $remarks, int $chapterCount): string
    {
        if ($chapterCount <= 0) {
            return $remarks;
        }

        if (preg_match('/^(共|更新至|连载至)\d+话$/u', trim($remarks), $m) === 1) {
            return $m[1] . $chapterCount . '话';
        }

        return $remarks;
    }

    /**
     * 多线路漫画各 sid 存完整章节集；话数取各线路章节数的最大值。
     *
     * @param array<int> $ids
     *
     * @return array<int, int>
     */
    public static function chapterCountsByMangaIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var \think\db\Query $chapterQuery */
        $chapterQuery = Db::name('manga_chapter');
        $countRows    = $chapterQuery->whereIn('manga_id', $ids)
            ->fieldRaw('manga_id, sid, COUNT(*) AS sid_count')
            ->group('manga_id, sid')
            ->select()
            ->toArray();

        $chapterCounts = [];
        foreach ($countRows as $c) {
            $mangaId = (int) $c['manga_id'];
            $cnt     = (int) $c['sid_count'];
            if ($cnt > ($chapterCounts[$mangaId] ?? 0)) {
                $chapterCounts[$mangaId] = $cnt;
            }
        }

        return $chapterCounts;
    }
}
