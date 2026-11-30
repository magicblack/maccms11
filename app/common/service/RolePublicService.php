<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSearchGateway;
use app\common\util\CacheKey;
use app\common\util\ContentListFilters;
use app\common\util\ContentListOrder;
use think\facade\Db;

/**
 * 前台角色查询（阶段 4D「前台与计数」计划）：`GET /api/roles`、
 * `GET /api/roles/{id}` 与 web 详情页共用的数据组装。骨架照抄
 * `ActorPublicService`，不修改 `RoleService`（后台读写），本类只读，且只读
 * 可见角色：`status=1 AND recycled_at IS NULL`。
 *
 * `role` 没有 `type_id`，不做分类启用检查（4D 计划正文「可见性统一」一节
 * 只对 actor/website 提出这一条）；也没有 `content_tag`/`content_class`
 * 关联，不支持 tag/class 筛选。
 *
 * `role.actor_id` 是 `integer unsigned NOT NULL DEFAULT 0`，「0=仅有姓名」
 * ——无扮演者用 0 表示，不是 NULL（4A 已就同一问题裁定过，4D 计划正文重申）。
 * `actor_id` 为 0 时 `actor_name` 照旧原样返回，不做任何特殊处理。
 */
final class RolePublicService
{
    private const MAX_CACHED_PAGE = 10;

    /**
     * 列表页认的查询键（不含界面语言 `lang`）：web 控制器的页面缓存键、canonical 与筛选页判定都用这一份。
     * `letter`/`by`/`order`/`rid` 是 v10 `Role::listCacheData()` 的名字：`by` 排序字段、`order` 升降序、`rid` 所属影片（= `vod_id`）。
     *
     * @var array<int, string>
     */
    public const PAGE_QUERY_KEYS = ['vod_id', 'rid', 'level', 'letter', 'by', 'order', 'page', 'per_page', 'wd'];

    /** @var array<int, string> */
    private const ALLOWED_QUERY_KEYS = [...self::PAGE_QUERY_KEYS, 'lang'];

    /** v10 `by` 里 `ContentListOrder::COLUMNS` 之外的那个：按角色在影片内的展示序号（`role_sort`）。 */
    private const BY_SORT = 'sort';

    /** 影片角色页上限（v10 `mac_label_vod_role()` `listData(..., 1, 999)`）。 */
    public const VOD_ROLE_LIMIT = 999;

    /** 演员详情页参演角色上限。 */
    public const ACTOR_ROLE_LIMIT = 120;

    /** 角色详情页「角色表」条数。 */
    public const ROLE_PAGE_SIBLING_LIMIT = 6;

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly DataCache $dataCache,
        private readonly ConfigService $configService,
        private readonly MeiliSearchGateway $meiliGateway,
        private readonly VodPublicService $vodPublicService,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query, string $lang): array
    {
        $this->assertNoUnknownKeys($query);

        $page    = $this->queryInt($query, 'page', 1);
        $perPage = $this->queryInt($query, 'per_page', 20);
        $filters = $this->normalizeFilters($query);

        if ($page > self::MAX_CACHED_PAGE || $filters['by'] === ContentListOrder::RANDOM) {
            return $this->buildList($filters, $page, $perPage, $lang);
        }

        $key = $this->cacheKey->make('role', $lang, 'list:' . $this->filterCacheRest($filters, $page, $perPage));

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
     * 影片角色页 `/vod/role/{id}` 的角色：该影片全部可见角色，`sort DESC, id DESC`，最多
     * {@see VOD_ROLE_LIMIT} 个。v10 的 `role_sort` 迁移时原样搬到 `sort`，所以排序方向照 v10 用 desc。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listForVod(int $vodId, string $lang): array
    {
        $key = $this->cacheKey->make('role', $lang, 'vod:' . $vodId);

        /** @var array{items: array<int, array<string, mixed>>, total: int}|null $cached */
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $query = $this->visibleQuery()->where('vod_id', $vodId);
        $total = (clone $query)->count();
        $query->order('sort', 'desc')->order('id', 'desc')->limit(self::VOD_ROLE_LIMIT);

        $result = ['items' => $this->formatRows($query, $lang), 'total' => $total];
        $this->dataCache->put($key, $result);

        return $result;
    }

    /**
     * 演员详情页「参演角色」：可见角色中 `actor_id` 等于该演员、
     * 或 `actor_name` 与演员名完全相同的，`updated_at` 倒序，最多 {@see ACTOR_ROLE_LIMIT} 个。每项另加 `vod_name`：
     * 所属影片可见且分类不在 `$excludeTypeIds` 内时为片名，否则为空串（不泄露不可见影片的片名）。
     *
     * @param array<int, int> $excludeTypeIds
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForActor(int $actorId, string $actorName, string $lang, array $excludeTypeIds): array
    {
        $query = $this->visibleQuery()->where(function ($q) use ($actorId, $actorName): void {
            $q->where('actor_id', $actorId);
            if (trim($actorName) !== '') {
                $q->whereOr('actor_name', $actorName);
            }
        });
        $query->order('updated_at', 'desc')->order('id', 'desc')->limit(self::ACTOR_ROLE_LIMIT);

        $items    = $this->formatRows($query, $lang);
        $vodIds   = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) $r['vod_id'], $items))));
        $vodNames = $this->vodPublicService->visibleNames($vodIds, $lang, $excludeTypeIds);

        foreach ($items as &$item) {
            $item['vod_name'] = $vodNames[(int) $item['vod_id']] ?? '';
        }
        unset($item);

        return $items;
    }

    /**
     * 角色详情页「角色表」：同一影片的可见角色，
     * `updated_at` 倒序，含当前角色（v10 同样不排除）。
     *
     * @return array<int, array<string, mixed>>
     */
    public function latestForVod(int $vodId, string $lang): array
    {
        if ($vodId <= 0) {
            return [];
        }

        $query = $this->visibleQuery()->where('vod_id', $vodId)
            ->order('updated_at', 'desc')->order('id', 'desc')->limit(self::ROLE_PAGE_SIBLING_LIMIT);

        return $this->formatRows($query, $lang);
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id, string $lang): array
    {
        $result = $this->cachedDetail($id, $lang);
        if ($result === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $result;
    }

    /**
     * web 角色详情页数据；`null` 表示不可见（404）。
     *
     * @return array<string, mixed>|null
     */
    public function webDetail(int $id, string $lang): ?array
    {
        return $this->cachedDetail($id, $lang);
    }

    /**
     * @return array<int, string>
     */
    public function translatedLangs(int $roleId): array
    {
        $default = $this->defaultLang();
        $langs   = [$default];

        $rows = Db::name('role_i18n')->where('role_id', $roleId)->select()->toArray();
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
        $key = $this->cacheKey->make('role', $lang, 'detail:' . $id);

        /** @var array<string, mixed>|false|null $cached */
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            return $cached === false ? null : $cached;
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
     * @return array{vod_id: ?int, level: ?int, in: array<string, mixed>, by: ?string, order: string, wd: ?string}
     */
    private function normalizeFilters(array $query): array
    {
        // `rid` 是 v10 的名字（= `vod_id`）；两个都给时以 `vod_id` 为准。
        $vodId = array_key_exists('vod_id', $query) ? (int) $query['vod_id'] : (array_key_exists('rid', $query) && (int) $query['rid'] > 0 ? (int) $query['rid'] : null);
        $by    = isset($query['by']) && is_scalar($query['by']) && (string) $query['by'] !== '' ? (string) $query['by'] : null;
        if ($by !== null && $by !== self::BY_SORT) {
            $by = ContentListOrder::order($by);
        }
        // 只给 `vod_id` 不给 `by`（v11 `GET /api/roles?vod_id=` 既有用法）：同一影片内的展示序号升序；其余缺省照 v10 `by=time`。
        if ($by === null && !array_key_exists('vod_id', $query)) {
            $by = 'time';
        }

        return [
            'vod_id' => $vodId,
            'level'  => array_key_exists('level', $query) ? (int) $query['level'] : null,
            // ：v10 `letter`（逗号 IN、`0-9`），与演员同一份解析。
            'in'    => array_intersect_key(ContentListFilters::common(['letter' => $query['letter'] ?? null]), ['in:letter' => true]),
            'by'    => $by,
            'order' => ContentListOrder::sort(isset($query['order']) && is_scalar($query['order']) ? (string) $query['order'] : null),
            // ：v10 `Role::listCacheData()` 的 `wd`（`role_name|role_en` 包含匹配）。
            'wd' => isset($query['wd']) && is_string($query['wd']) && trim($query['wd']) !== '' ? trim($query['wd']) : null,
        ];
    }

    /**
     * @param array{vod_id: ?int, level: ?int, in: array<string, mixed>, by: ?string, order: string, wd: ?string} $filters
     */
    private function filterCacheRest(array $filters, int $page, int $perPage): string
    {
        $normalized = $filters + ['page' => $page, 'per_page' => $perPage];
        ksort($normalized);

        return hash('sha256', (string) json_encode($normalized));
    }

    /**
     * `by` 为空（只给了 `vod_id`）时按 `sort ASC, id ASC`（同一影片内的展示序号，同 `RoleService::list()` 口径）；其余按 v10 `by`/`order`
     * （`sort` 按展示序号，`rnd` 随机，其余见 `ContentListOrder::COLUMNS`）。
     *
     * @param array{vod_id: ?int, level: ?int, in: array<string, mixed>, by: ?string, order: string, wd: ?string} $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    private function buildList(array $filters, int $page, int $perPage, string $lang): array
    {
        $query = $this->visibleQuery();
        if ($filters['vod_id'] !== null) {
            $query->where('vod_id', $filters['vod_id']);
        }
        if ($filters['level'] !== null) {
            $query->where('level', $filters['level']);
        }
        ContentListFilters::apply($query, $filters['in']);
        if ($filters['wd'] !== null) {
            // 繁简变体；Meili 开启时先用 Meili 召回。
            $this->meiliGateway->applyListKeyword($query, MeiliMid::ROLE, $filters['wd'], ['name', 'en'], [], false);
        }

        if ($filters['by'] === null) {
            $total = (clone $query)->count();
            $query->order('sort', 'asc')->order('id', 'asc');
        } elseif ($filters['by'] === self::BY_SORT) {
            $total = (clone $query)->count();
            $query->order('sort', $filters['order'])->order('id', $filters['order']);
        } else {
            ContentListOrder::apply($query, $filters['by'], $filters['order'], $perPage, $this->configService, false);
            $total = (clone $query)->count();
        }

        $query->page($page, $perPage);

        return ['items' => $this->formatRows($query, $lang), 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function formatRows(\think\db\Query $query, string $lang): array
    {
        /** @var \think\db\Query $query */
        $rows = $query->field([
            'id', 'vod_id', 'actor_id', 'actor_name', 'name', 'en', 'letter', 'color',
            'remarks', 'pic', 'sort', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month', 'updated_at',
        ])->select()->toArray();

        $defaultLang  = $this->defaultLang();
        $ids          = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $translations = $ids === [] || $lang === $defaultLang ? [] : $this->i18nForIds($ids, $lang);

        return array_map(
            fn (array $row): array => $this->formatListItem($row, $lang, $defaultLang, $translations[(int) $row['id']] ?? null),
            $rows,
        );
    }

    private function visibleQuery(): \think\db\Query
    {
        /** @var \think\db\Query $query */
        $query = Db::name('role');

        return $query->where('status', 1)->whereNull('recycled_at');
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function i18nForIds(array $ids, string $lang): array
    {
        $rows = Db::name('role_i18n')->whereIn('role_id', $ids)->where('lang', $lang)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['role_id']] = $row;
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
        [$remarks, $remarksFallback] = $this->pick($useDefault, (string) $row['remarks'], $tr['remarks'] ?? null);

        return [
            'id'               => (int) $row['id'],
            'vod_id'           => (int) $row['vod_id'],
            'actor_id'         => (int) $row['actor_id'],
            'actor_name'       => (string) $row['actor_name'],
            'name'             => $name,
            'name_fallback'    => $nameFallback,
            'en'               => (string) $row['en'],
            'letter'           => (string) $row['letter'],
            'color'            => (string) $row['color'],
            'remarks'          => $remarks,
            'remarks_fallback' => $remarksFallback,
            'pic'              => (string) $row['pic'],
            'sort'             => (int) $row['sort'],
            'score'            => (float) $row['score'],
            'hits'             => (int) $row['hits'],
            'hits_day'         => (int) $row['hits_day'],
            'hits_week'        => (int) $row['hits_week'],
            'hits_month'       => (int) $row['hits_month'],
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
        $tr          = $lang === $defaultLang ? null : Db::name('role_i18n')->where('role_id', $id)->where('lang', $lang)->find();

        $listItemFields = $this->formatListItem($row, $lang, $defaultLang, $tr);

        [$content, $contentFallback] = $this->pick($lang === $defaultLang, (string) $row['content'], $tr['content'] ?? null);

        return array_merge($listItemFields, [
            'jump_url'         => (string) $row['jump_url'],
            'content'          => $content,
            'content_fallback' => $contentFallback,
            // 阶段 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」：详情补充
            // 展示字段，同 vod/art/manga 阶段 6C 既有做法，见
            // ActorPublicService::buildDetail() 同款注释。
            'up'        => (int) $row['up'],
            'down'      => (int) $row['down'],
            'score_num' => (int) $row['score_num'],
        ]);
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
}
