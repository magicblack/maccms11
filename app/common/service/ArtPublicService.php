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
use app\common\validate\Pagination;
use think\facade\Db;

/**
 * 前台文章查询（阶段 3C「文章漫画前台」计划）：`GET /api/arts`、
 * `GET /api/arts/{id}`、`GET /api/arts/{id}/pages/{page}` 与 web
 * 详情/阅读页共用的数据组装。不修改 `ArtService`（后台读写），本类只读，
 * 且只读可见文章（`status=1 AND recycled_at IS NULL`）——口径与 2D2
 * `VodPublicService` 完全一致（计划「口径原则」）。
 *
 * 受限判定（计划第 1 节； 更正为 v10 `art_read` 口径，见 `isBlocked()`）：会员组阅读权限
 * （popedom 列序 3）与积分，或 `pwd` 非空——任一不放行即 `access_restricted=true`，
 * 受限时详情/列表元数据照常输出，但单页 `content`/`note` 置空。web 详情页只看密码（`webArtPage()`）。
 *
 * art 正文译文（计划第 1 节）：`art_i18n.content` 是整篇译文（不分页）。
 * 当前语言非默认语言且该译文非空时，文章在该语言下视为 1 页；否则使用
 * 默认语言的分页（`title`/`note`/`content` 三列按 `$$$` 拼接），非默认
 * 语言下每页标 `title_fallback=true`/`content_fallback=true`（没有逐页
 * 译文可用）。
 *
 * 密码解锁（阶段 6A「播放/阅读/下载流程」计划新增，阶段 7A 接入真实会员组
 * 判定）：`points`/`points_detail` 合并成单一维度 `view`，经阶段 11「会员
 * 变现」计划任务包 11C 的 `ContentUnlockService` 判定是否已购买解锁；
 * 会员组维度已由 `UserAccessService` 真实判定（此前恒为受限的占位实现在
 * 本次替换）；"密码"这一维度可经 `PasswordUnlockService` 解锁。是否已解锁/
 * 是否属于放行的会员组均取决于请求方身份（`ClientIdentity`），因此
 * `access_restricted` 与 `content`/`note` 置空与否不能只算一次存进缓存——
 * 缓存条目仍按 `(id,lang)` 缓存原始正文与 `_pwd_set`/`_points_locked` 两个
 * 内部标记（不含密码原文/解锁状态/会员组判定结果），`isBlocked()` 在每次
 * 请求时按身份现场判定。
 */
final class ArtPublicService
{
    /** `mid=2`：文章模块。 */
    private const MID = 2;

    /** 列表只缓存前 10 页，超过的页每次直接查库，不读也不写缓存。 */
    private const MAX_CACHED_PAGE = 10;

    /**
     * 阶段 19K「整体缓存结构化数组」收口：`cachedDetail()` 缓存命中分支的
     * 缺键兜底默认值，写法与理由同 `VodPublicService::DETAIL_SAFE_DEFAULTS`
     * ——密码/积分锁字段缺键按"锁住"处理（fail closed），`pages`/
     * `_page_bodies` 缺键按"无页"处理（空数组会让 `pageExists()` 对任何
     * `$page` 返回 false，`pageFromDetail()` 据此提前返回 null / 404，
     * 不会走到更深一层的 `_page_bodies[$index]` 下标读取）。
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
        '_points_price' => 0,
        'pages'         => [],
        '_page_bodies'  => [],
    ];

    /** @var array<int, string> */
    //  新增 `ids`, `tid`, `name`（v10 `listCacheData()` 的分页参数）。
    public const ALLOWED_QUERY_KEYS = ['type_id', 'letter', 'class', 'tag', 'author', 'level', 'order', 'page', 'per_page', 'lang', 'wd', 'sort', 'ids', 'tid', 'name'];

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
        // ：web `/search?module=art` 不经 ArtPublicListValidate，超大页码让 offset 溢出成 float
        Pagination::assertPageWithinMax($page);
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

        $key = $this->cacheKey->make('art', $lang, 'list:' . $this->filterCacheRest($filters, $page, $perPage));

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
     * `GET /api/arts/{id}/pages/{page}`：`$page` 从 1 起。返回 `null` 表示
     * 文章不可见或页号越界（404，两种情况不区分）。
     *
     * @return array<string, mixed>|null
     */
    public function page(int $id, int $page, string $lang, string $identity): ?array
    {
        $detail = $this->cachedDetail($id, $lang);
        if ($detail === null) {
            return null;
        }

        return $this->pageFromDetail($detail, $page, $identity);
    }

    /**
     * 详情密码（`art.pwd`）状态，口径同
     * {@see VodPublicService::detailPassword()}。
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
        $row = Db::name('art')->where('id', $id)->field('pwd,pwd_url')->find();
        $url = (string) ($row['pwd_url'] ?? '');

        return [
            'pending' => $this->isPasswordLocked($cached, $identity),
            'url'     => $url,
            'text'    => $url === '' ? (string) ($row['pwd'] ?? '') : '',
        ];
    }

    /**
     * web 文章详情页数据；`null` 表示不可见（404）。
     *
     * @return array{art: array<string, mixed>, type: array<string, mixed>}|null
     */
    public function webArtPage(int $id, string $lang, string $identity): ?array
    {
        $art = $this->cachedDetail($id, $lang);
        if ($art === null) {
            return null;
        }

        $presented = $this->present($art, $identity);
        // ：v10 详情页（`Art::detail()` 传 `view=2`）不查会员组与积分，只看密码；web 详情页的
        // `access_restricted` 据此只反映密码，简介照常显示。阅读权限在阅读页（`webArtReadPage()`）逐页判定。
        $presented['access_restricted'] = $this->isPasswordLocked($art, $identity);

        return ['art' => $presented, 'type' => $this->resolveTypeRef((int) $art['type_id'], $lang)];
    }

    /**
     * 同分类的上一篇 / 下一篇：同 `type_id`、可见，`id` 小于当前的取最大一篇、
     * 大于当前的取最小一篇；没有时为 null。名称按当前语言取译文（没有译文用原文）。
     *
     * @return array{prev: array{id: int, name: string}|null, next: array{id: int, name: string}|null}
     */
    public function prevNext(int $id, int $typeId, string $lang): array
    {
        if ($id < 1 || $typeId < 1) {
            return ['prev' => null, 'next' => null];
        }
        /** @var array<string, mixed>|null $prev */
        $prev = $this->visibleQuery()->where('type_id', $typeId)->where('id', '<', $id)->order('id', 'desc')->field('id,name')->find();
        /** @var array<string, mixed>|null $next */
        $next = $this->visibleQuery()->where('type_id', $typeId)->where('id', '>', $id)->order('id', 'asc')->field('id,name')->find();

        $useDefault = $lang === $this->defaultLang();
        $ids        = array_values(array_filter([(int) ($prev['id'] ?? 0), (int) ($next['id'] ?? 0)]));
        $tr         = $useDefault || $ids === [] ? [] : $this->i18nForIds($ids, $lang);
        $one        = function (?array $row) use ($useDefault, $tr): ?array {
            if ($row === null) {
                return null;
            }
            $rid = (int) $row['id'];

            return ['id' => $rid, 'name' => $this->pick($useDefault, (string) $row['name'], isset($tr[$rid]['name']) ? (string) $tr[$rid]['name'] : null)[0]];
        };

        return ['prev' => $one($prev), 'next' => $one($next)];
    }

    /**
     * 文章分页数；不可见时 0。页结构与身份无关（见 {@see pageExists()}）。
     */
    public function pageCount(int $id, string $lang): int
    {
        $art = $this->cachedDetail($id, $lang);

        return $art === null ? 0 : count((array) $art['pages']);
    }

    /**
     * web 文章阅读页数据；`null` 表示不可见或页号越界（404）。
     *
     * @return array{art: array<string, mixed>, type: array<string, mixed>, page: array<string, mixed>}|null
     */
    public function webArtReadPage(int $id, int $page, string $lang, string $identity): ?array
    {
        $art = $this->cachedDetail($id, $lang);
        if ($art === null) {
            return null;
        }

        $pageData = $this->pageFromDetail($art, $page, $identity);
        if ($pageData === null) {
            return null;
        }

        return ['art' => $this->present($art, $identity), 'type' => $this->resolveTypeRef((int) $art['type_id'], $lang), 'page' => $pageData];
    }

    /**
     * 该文章在已启用语言集合中，哪些语言存在非空 `name` 译文（web 页
     * hreflang alternates 用；默认语言恒视为"存在"）。
     *
     * @return array<int, string>
     */
    public function translatedLangs(int $artId): array
    {
        $default = $this->defaultLang();
        $langs   = [$default];

        $rows = Db::name('art_i18n')->where('art_id', $artId)->select()->toArray();
        foreach ($rows as $row) {
            if ((string) $row['lang'] !== $default && (string) $row['name'] !== '') {
                $langs[] = (string) $row['lang'];
            }
        }

        return $langs;
    }

    /**
     * 某语言下该文章的页号是否存在（web 阅读页 alternates 用：只列出该语言
     * 下页号仍存在的语言，计划第 3 节）。
     */
    public function pageExistsInLang(int $artId, int $page, string $lang): bool
    {
        $detail = $this->cachedDetail($artId, $lang);
        if ($detail === null) {
            return false;
        }

        return self::pageExists($detail, $page);
    }

    public function defaultLang(): string
    {
        return (string) $this->configService->get('lang')['default'];
    }

    /**
     * 页号是否存在——与"是否受限"完全无关（受限只影响该页 `content`/
     * `note` 是否置空，不影响页结构本身），因此不依赖身份，
     * `pageExistsInLang()` 据此可以不接收 identity 参数。
     *
     * @param array<string, mixed> $detail
     */
    private static function pageExists(array $detail, int $page): bool
    {
        /** @var array<int, array{page: int, title: string, title_fallback: bool}> $pages */
        $pages = $detail['pages'];
        $index = $page - 1;

        return $page >= 1 && array_key_exists($index, $pages);
    }

    /**
     * @param array<string, mixed> $detail 由 buildDetail()/cachedDetail() 产出
     *
     * @return array<string, mixed>|null
     */
    private function pageFromDetail(array $detail, int $page, string $identity): ?array
    {
        if (!self::pageExists($detail, $page)) {
            return null;
        }

        /** @var array<int, array{page: int, title: string, title_fallback: bool}> $pages */
        $pages = $detail['pages'];
        $index = $page - 1;

        /** @var array{content: string, note: string, content_fallback: bool} $body */
        $body = $detail['_page_bodies'][$index];

        $restricted = $this->isBlocked($detail, $identity, $page);

        return [
            'page'             => $page,
            'page_count'       => count($pages),
            'title'            => $pages[$index]['title'],
            'title_fallback'   => $pages[$index]['title_fallback'],
            'note'             => $restricted ? '' : $body['note'],
            'content'          => $restricted ? '' : $body['content'],
            'content_fallback' => $body['content_fallback'],
            'restricted'       => $restricted,
            'prev'             => $page > 1 ? $page - 1 : null,
            'next'             => $page < count($pages) ? $page + 1 : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cachedDetail(int $id, string $lang): ?array
    {
        $key = $this->cacheKey->make('art', $lang, 'detail:' . $id);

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

        // （v10 `listCacheData()` 的 `wd`：`art_name` + `search_art_rule`）：名称 + `search.match_art`
        // 里勾选的 `en`/`sub`。列清单放进 `$filters`，于是也进入列表缓存键——站长改了匹配列不会命中旧结果。
        $wd = $this->stringFilterValue($query, 'wd');
        if ($wd !== null && trim($wd) !== '') {
            $filters['wd']         = trim($wd);
            $filters['wd_columns'] = $this->wdColumns();
        }

        // （v10 `Art.php::listCacheData()`：`ids`、`tid`、`name` 任一包含）。
        // ：v10 `letter`（逗号 IN、`0-9`）、`level`（逗号 IN、`all`）；`'0'` 照 v10 `!empty` 视为没传。
        $filters += ContentListFilters::common($query);
        $filters += ContentListFilters::parse($query, ['ids', 'tid'], ['name' => 'name'], []);

        $filters['order'] = ContentListOrder::order($this->stringFilterValue($query, 'order'));
        $filters['sort']  = ContentListOrder::sort($this->stringFilterValue($query, 'sort'));

        return $filters;
    }

    /**
     * `wd` 匹配的列：`name` 恒在，另加 `search.match_art` 里勾选的 `en`/`sub`（与 `SearchService` 默认档同一口径）。
     *
     * @return array<int, string>
     */
    private function wdColumns(): array
    {
        $columns = ['name'];
        foreach ((array) ($this->configService->get('search')['match_art'] ?? ['en', 'sub']) as $column) {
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

        if (array_key_exists('wd', $filters)) {
            // 繁简变体、`%`/`_` 字面量，同 `VodPublicService`；：Meili 开启时先用 Meili 召回（文本筛选 name/tag/class）。
            $this->meiliGateway->applyListKeyword($query, MeiliMid::ART, (string) $filters['wd'], $filters['wd_columns'], [
                'tags'    => $filters['tag']   !== null ? [$filters['tag']] : [],
                'classes' => $filters['class'] !== null ? [$filters['class']] : [],
            ], $filters['tag'] !== null || $filters['class'] !== null || isset($filters['like:name']) || isset($filters['in:name']));
        }

        if ($filters['tag'] !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM content_tag INNER JOIN tag ON tag.id = content_tag.tag_id WHERE content_tag.mid = ? AND content_tag.rid = art.id AND tag.name = ?)',
                [self::MID, $filters['tag']],
            );
        }

        if ($filters['class'] !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM content_class INNER JOIN class ON class.id = content_class.class_id WHERE content_class.mid = ? AND content_class.rid = art.id AND class.name = ?)',
                [self::MID, $filters['class']],
            );
        }

        ContentListFilters::apply($query, $filters);
        ContentListOrder::apply($query, $filters['order'], $filters['sort'], $perPage, $this->configService, array_key_exists('ids', $filters));

        $total = (clone $query)->count();

        $pageCountExpr = "CASE WHEN content IS NULL OR content = '' THEN 0 ELSE (CHAR_LENGTH(content) - CHAR_LENGTH(REPLACE(content, '\$\$\$', ''))) / 3 + 1 END AS page_count";

        /** @var \think\db\Query $query */
        $rows = $query->field([
            'id', 'type_id', 'type_id_1', 'name', 'sub', 'en', 'letter', 'author',
            'pic', 'pic_thumb', 'remarks', 'blurb', 'score', 'hits', 'hits_day',
            'hits_week', 'hits_month', 'updated_at', 'title',
        ])->fieldRaw($pageCountExpr)->page($page, $perPage)->select()->toArray();

        $defaultLang  = $this->defaultLang();
        $ids          = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $translations = $ids === [] || $lang === $defaultLang ? [] : $this->i18nForIds($ids, $lang);
        // classNamesForIds 额外两段查询：仅 lulu 主题需要；其它主题/裸 API 仍回空数组以满足 PublicArtListItem 契约键
        $classMap = $this->isLuluTemplatePack() ? $this->classNamesForIds($ids) : [];

        $items = array_map(
            function (array $row) use ($lang, $defaultLang, $translations, $classMap): array {
                $item                   = $this->formatListItem($row, $lang, $defaultLang, $translations[(int) $row['id']] ?? null);
                $item['latest_chapter'] = self::latestChapterFromTitle((string) ($row['title'] ?? ''));
                $item['classes']        = $classMap[(int) $row['id']] ?? [];

                return $item;
            },
            $rows,
        );

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * @param array<int, int> $excludeTypeIds 不列出的分类
     *
     * @return array<int, array<string, mixed>>
     */
    public function feed(array $excludeTypeIds = []): array
    {
        $query = $this->visibleQuery();
        if ($excludeTypeIds !== []) {
            $query->whereNotIn('type_id', $excludeTypeIds);
        }
        $rows    = $query->field('id,en,name,remarks,content,pic,type_id,updated_at')->order('updated_at', 'desc')->order('id', 'desc')->limit(100)->select()->toArray();
        $typeIds = array_unique(array_column($rows, 'type_id'));
        $types   = $typeIds === [] ? [] : Db::name('type')->whereIn('id', $typeIds)->column('en', 'id');
        foreach ($rows as &$row) {
            $row['type_en'] = (string) ($types[$row['type_id']] ?? '');
        }

        return $rows;
    }

    private function visibleQuery(): \think\db\Query
    {
        /** @var \think\db\Query $query */
        $query = Db::name('art');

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
        $rows = Db::name('art_i18n')->whereIn('art_id', $ids)->where('lang', $lang)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['art_id']] = $row;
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
        [$blurb, $blurbFallback]     = $this->pick($useDefault, (string) $row['blurb'], $tr['blurb'] ?? null);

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
            'blurb'            => $blurb,
            'blurb_fallback'   => $blurbFallback,
            'score'            => (float) $row['score'],
            'hits'             => (int) $row['hits'],
            'hits_day'         => (int) $row['hits_day'],
            'hits_week'        => (int) $row['hits_week'],
            'hits_month'       => (int) $row['hits_month'],
            'page_count'       => (int) $row['page_count'],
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
        $tr          = $lang === $defaultLang ? null : Db::name('art_i18n')->where('art_id', $id)->where('lang', $lang)->find();

        $pwdSet = (string) $row['pwd'] !== '';

        // 阶段 19N：价格经 `ContentUnlockService::resolvePrice()` 统一算
        // （consults `art_points_type`），`purchase.points` 与购买时
        // `unlock()` 扣的分同源，不再在这里各自判断 `points`/`points_detail`
        // 谁优先。
        $pointsPrice  = $this->contentUnlock->resolvePrice('art', ContentUnlockService::DIMENSION_VIEW, $row);
        $pointsLocked = $pointsPrice > 0;
        // `access_restricted` 的会员组维度需要请求方身份，无法在这里
        // （缓存构建，与身份无关）算出，只能算 pwd/points 两个与身份无关
        // 的维度；真正的最终值由 `present()`/`isBlocked()` 按身份现场补上
        // 会员组判定后重算（阶段 7A）。
        $restricted = $pwdSet || $pointsLocked;

        $defaultPages = self::splitPages((string) $row['title'], (string) $row['note'], (string) $row['content']);

        $translatedContent = $tr !== null ? (string) $tr['content'] : '';

        $useTranslatedPages = $lang !== $defaultLang && $translatedContent !== '';

        [$name, $nameFallback]       = $this->pick($lang === $defaultLang, (string) $row['name'], $tr['name'] ?? null);
        [$sub, $subFallback]         = $this->pick($lang === $defaultLang, (string) $row['sub'], $tr['sub'] ?? null);
        [$remarks, $remarksFallback] = $this->pick($lang === $defaultLang, (string) $row['remarks'], $tr['remarks'] ?? null);
        [$blurb, $blurbFallback]     = $this->pick($lang === $defaultLang, (string) $row['blurb'], $tr['blurb'] ?? null);

        if ($useTranslatedPages) {
            // ：照 v10 `common/model/Art.php:492-495` 先逐字段叠加译文（非空才覆盖）、再分页；页数按（译文）正文段数
            // （v10 `mac_art_list()` 遍历 content）。译文 title/note 整列为空时沿用原文的分页标题/备注。
            // 偏离 v10：单页且没有译文分页标题（只传整篇 `content` 的旧写法）时页标题仍是（译文）文章名，同改动前的契约。
            $titleFallback  = (string) ($tr['title'] ?? '') === '';
            $titles         = explode('$$$', ContentI18nOverlay::text($tr, 'title', (string) $row['title']));
            $notes          = explode('$$$', ContentI18nOverlay::text($tr, 'note', (string) $row['note']));
            $contents       = explode('$$$', $translatedContent);
            $singleUntitled = count($contents) === 1 && $titleFallback;
            $pages          = [];
            $pageBodies     = [];
            foreach ($contents as $i => $content) {
                $pages[] = [
                    'page'           => $i + 1,
                    'title'          => $singleUntitled ? $name : ($titles[$i] ?? ''),
                    'title_fallback' => $singleUntitled ? $nameFallback : $titleFallback,
                ];
                $pageBodies[] = ['content' => $content, 'note' => $notes[$i] ?? '', 'content_fallback' => false];
            }
        } else {
            $pages      = [];
            $pageBodies = [];
            foreach ($defaultPages as $i => $defaultPage) {
                $pages[] = [
                    'page'           => $i + 1,
                    'title'          => $defaultPage['title'],
                    'title_fallback' => $lang !== $defaultLang,
                ];
                $pageBodies[] = [
                    'content'          => $defaultPage['content'],
                    'note'             => $defaultPage['note'],
                    'content_fallback' => $lang !== $defaultLang,
                ];
            }
        }

        $listItemFields = $this->formatListItem(array_merge($row, [
            'page_count' => count($defaultPages),
        ]), $lang, $defaultLang, $tr);

        return array_merge($listItemFields, [
            'pic_slide'         => (string) $row['pic_slide'],
            'pic_screenshot'    => PlayListCodec::screenshotItems($row['pic_screenshot']),
            'color'             => (string) $row['color'],
            'source_name'       => (string) $row['source_name'],
            'jump_url'          => (string) $row['jump_url'],
            'tags'              => ContentI18nOverlay::names($tr, 'tag', $this->namesFor($id, 'content_tag', 'tag', 'tag_id')),
            'classes'           => ContentI18nOverlay::names($tr, 'class', $this->namesFor($id, 'content_class', 'class', 'class_id')),
            'access_restricted' => $restricted,
            // 阶段 6C「顶踩与评分」独立审核裁定：详情补充展示字段，`score`
            // 已经存在（formatListItem() 里有），这里只补 up/down/score_num
            // ——三者与 score 同源（buffer:flush 落库后的值），跟 score/hits
            // 一样存在"异步落库延迟"，不是实时值。
            'up'             => (int) $row['up'],
            'down'           => (int) $row['down'],
            'score_num'      => (int) $row['score_num'],
            '_pwd_set'       => $pwdSet,
            '_points_locked' => $pointsLocked,
            '_points_price'  => $pointsPrice,
            'pages'          => array_map(static fn (array $p): array => [
                'page'           => $p['page'],
                'title'          => $p['title'],
                'title_fallback' => $p['title_fallback'],
            ], $pages),
            'page_count'   => count($pages),
            '_page_bodies' => $pageBodies,
        ]);
    }

    /**
     * @return array<int, array{title: string, note: string, content: string}>
     */
    private static function splitPages(string $title, string $note, string $content): array
    {
        $titles   = $title   === '' ? [] : explode('$$$', $title);
        $notes    = $note    === '' ? [] : explode('$$$', $note);
        $contents = $content === '' ? [] : explode('$$$', $content);

        $count = max(count($titles), count($notes), count($contents));

        $pages = [];
        for ($i = 0; $i < $count; $i++) {
            $pages[] = [
                'title'   => $titles[$i]   ?? '',
                'note'    => $notes[$i]    ?? '',
                'content' => $contents[$i] ?? '',
            ];
        }

        return $pages;
    }

    /**
     * 列表卡片「最新章节」：title 列按 $$$ 切段，取最后非空段。
     */
    private static function latestChapterFromTitle(string $title): string
    {
        if ($title === '') {
            return '';
        }

        $parts = explode('$$$', $title);
        for ($i = count($parts) - 1; $i >= 0; $i--) {
            $seg = trim($parts[$i]);
            if ($seg !== '') {
                return $seg;
            }
        }

        return '';
    }

    /** 当前请求是否 lulu 主题包（无请求上下文时视为否）。 */
    private function isLuluTemplatePack(): bool
    {
        try {
            $req  = request();
            $pack = is_string($req->activeTemplatePack ?? null) ? (string) $req->activeTemplatePack : '';

            return $pack === 'lulu';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 批量取文章 class 名（按 content_class.sort）；两段查询避免 join 的 phpstan 噪声。
     *
     * @param array<int, int> $ids
     *
     * @return array<int, list<string>>
     */
    private function classNamesForIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $links = Db::name('content_class')
            ->where('mid', self::MID)
            ->whereIn('rid', $ids)
            ->order('sort', 'asc')
            ->field('rid,class_id')
            ->select()
            ->toArray();
        if ($links === []) {
            return [];
        }

        $classIds = [];
        foreach ($links as $link) {
            $cid = (int) ($link['class_id'] ?? 0);
            if ($cid > 0) {
                $classIds[$cid] = $cid;
            }
        }
        /** @var array<int, string> $namesById */
        $namesById = $classIds === []
            ? []
            : Db::name('class')->whereIn('id', array_values($classIds))->column('name', 'id');

        $out = [];
        foreach ($links as $link) {
            $rid  = (int) ($link['rid'] ?? 0);
            $cid  = (int) ($link['class_id'] ?? 0);
            $name = trim((string) ($namesById[$cid] ?? ''));
            if ($rid <= 0 || $name === '') {
                continue;
            }
            $out[$rid][] = $name;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function namesFor(int $artId, string $relationTable, string $dictTable, string $dictIdColumn): array
    {
        $ids = Db::name($relationTable)->where('mid', self::MID)->where('rid', $artId)->order('sort', 'asc')->column($dictIdColumn);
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
     * 判定）并去掉只供内部使用的 `_page_bodies`/`_pwd_set`/`_points_locked` 键——
     * `detail()`/`webArtPage()`/`webArtReadPage()` 对外暴露的 `art` 对象
     * 不应包含它们（不在契约 `PublicArt` schema 里）。
     *
     * @param array<string, mixed> $detail
     *
     * @return array<string, mixed>
     */
    private function present(array $detail, string $identity): array
    {
        $userId = ClientIdentity::parseUserId($identity);

        $detail['access_restricted'] = $this->isBlocked($detail, $identity);
        // ：按页计价（`art_points_type=false`）且收费时，积分锁是逐页的（`isBlocked()` 不带页码时
        // 不看积分），详情级 `access_restricted` 在「还有任何一页没买」时为 true；豁免会员（`pointsWaived()`）不受影响。
        $waived = $this->pointsWaived($detail, $userId);
        if ($detail['_points_locked'] && $this->contentUnlock->requiresCoordinates('art', ContentUnlockService::DIMENSION_VIEW) && !$waived) {
            $unlockedPages = array_unique(array_map(
                static fn (array $c): int => $c['sid'],
                $this->contentUnlock->unlockedCoordinates($userId, 'art', ContentUnlockService::DIMENSION_VIEW, (int) $detail['id']),
            ));
            $detail['access_restricted'] = $detail['access_restricted'] || count($unlockedPages) < (int) $detail['page_count'];
        }
        // 阶段 19N 要求 4：同 `VodPublicService::present()`，把
        // 「需购买/价格/已购」结构化数据补进响应（此前只有一个笼统的
        // `access_restricted` 布尔）；豁免口径与 `isBlocked()` 一致（`pointsWaived()`，
        // ：只对有阅读权限的组生效），豁免会员 `unlocked` 恒为 true。
        $detail['purchase'] = $this->contentUnlock->purchaseState(
            $userId,
            'art',
            ContentUnlockService::DIMENSION_VIEW,
            (int) $detail['id'],
            (bool) $detail['_points_locked'],
            (int) $detail['_points_price'],
            $waived,
        );
        unset($detail['_page_bodies'], $detail['_pwd_set'], $detail['_points_locked'], $detail['_points_price']);

        $digg           = $this->contentVote->displayedDigg('art', (int) $detail['id']);
        $detail['up']   = $digg['up'];
        $detail['down'] = $digg['down'];

        return $detail;
    }

    /**
     * 是否仍被拦：阅读权限（会员组 + 积分）与密码两个维度，任一不放行即拦。
     *
     * 阅读权限照 v10 `check_user_popedom($type_id, 3, $param, 'art_read', $info)`（`All.php:1076-1136`，
     * ；此前按列 2「详情」判，是错的）：会员组看 popedom 列序 3（`UserAccessService::isAllowed(...,'play')`，
     * 列序 3 在文章上即「阅读」），见 {@see readAllowed()}。`points`/`points_detail` 合并成单一维度 `view`，
     * 经 `ContentUnlockService` 判定是否已购买解锁（阶段 11C）。
     *
     * ：`$page`（页码，从 1 起）仅在按页计价时参与积分判定——按页计价且不带页码（详情级）时不看积分，
     * 由 `present()` 另行汇总；整篇计价时 `$page` 被忽略（`isUnlocked()` 内部按当前配置归一化坐标）。
     *
     * @param array<string, mixed> $detail
     */
    private function isBlocked(array $detail, string $identity, ?int $page = null): bool
    {
        if (!$this->readAllowed($detail, ClientIdentity::parseUserId($identity), $page)) {
            return true;
        }

        return $this->isPasswordLocked($detail, $identity);
    }

    /**
     * v10 `art_read` 分支：
     * - 会员组有阅读权限：非豁免组（v10 `max($group_ids) < 3`，v11 `isPointsExempt()`）且收费且未购买 → 拦；
     * - 会员组无阅读权限：收费时已登录且已购买 → 放行（v10 3003「可购买」），不收费 → 拦（v10 3001）；
     *   这一支 v10 不看豁免组。
     *
     * 会员系统关闭时 `isAllowed()` 与 `isPointsExempt()` 都放行，整体放行（v10 同一空分支），
     * 与旧入口 {@see \app\common\service\legacyapi\LegacyReadPopedom} 同一口径。
     *
     * @param array<string, mixed> $detail
     */
    private function readAllowed(array $detail, int $userId, ?int $page): bool
    {
        $locked = (bool) $detail['_points_locked'];

        if (!$this->userAccess->isAllowed($userId, (int) $detail['type_id'], 'play')) {
            return $locked && $userId > 0 && $this->isPurchased($detail, $userId, $page);
        }

        return !$locked || $this->userAccess->isPointsExempt($userId) || $this->isPurchased($detail, $userId, $page);
    }

    /**
     * 积分豁免只对有阅读权限的会员组生效（v10 无权限那一支只认已购，见 {@see readAllowed()}）。
     *
     * @param array<string, mixed> $detail
     */
    private function pointsWaived(array $detail, int $userId): bool
    {
        return $this->userAccess->isPointsExempt($userId) && $this->userAccess->isAllowed($userId, (int) $detail['type_id'], 'play');
    }

    /**
     * 按页计价且不带页码（详情级）时视为已购，由 `present()` 汇总「还有没有没买的页」。
     *
     * @param array<string, mixed> $detail
     */
    private function isPurchased(array $detail, int $userId, ?int $page): bool
    {
        if ($this->contentUnlock->requiresCoordinates('art', ContentUnlockService::DIMENSION_VIEW)) {
            return $page === null || $this->contentUnlock->isUnlocked($userId, 'art', ContentUnlockService::DIMENSION_VIEW, (int) $detail['id'], $page, 0);
        }

        return $this->contentUnlock->isUnlocked($userId, 'art', ContentUnlockService::DIMENSION_VIEW, (int) $detail['id']);
    }

    /**
     * 是否设了密码且尚未经 `PasswordUnlockService` 解锁（阶段 6A）。
     *
     * @param array<string, mixed> $detail
     */
    private function isPasswordLocked(array $detail, string $identity): bool
    {
        return $detail['_pwd_set'] && !$this->passwordUnlock->isUnlocked('art', 'view', (int) $detail['id'], $identity);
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
}
