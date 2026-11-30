<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\content\ContentTaxonomyReader;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSearchGateway;
use app\common\util\CacheKey;
use app\common\util\ContentI18nOverlay;
use app\common\util\ContentListFilters;
use app\common\util\ContentListOrder;
use think\facade\Db;

/**
 * 前台演员查询（阶段 4D「前台与计数」计划）：`GET /api/actors`、
 * `GET /api/actors/{id}` 与 web 详情页共用的数据组装。骨架照抄阶段 3C
 * `ArtPublicService`，不修改 `ActorService`（后台读写），本类只读，且只读
 * 可见演员：`status=1 AND recycled_at IS NULL`，不看所属分类是否隐藏——照 v10
 * （列表 `model/Actor.php:186`、详情 `common.php:3715` 都只判 `actor_status`；
 * ：4D 曾多加一条 `type.status=1`，隐藏分类下的演员详情因此 404）。
 *
 * `actor` 40 列没有 `points`/`points_detail`/`group_id`，4D 计划正文已确认
 * 本阶段不做「受限置空」。
 */
final class ActorPublicService
{
    /** `mid=8`：演员模块（`type`/`content_tag`/`content_class` 共用），同 `ActorService::MID`。 */
    private const MID = 8;

    private const MAX_CACHED_PAGE = 10;

    /** @var array<int, string> */
    //  新增 `ids`, `area`, `blood`, `starsign`（v10 `listCacheData()` 的分页参数）。
    /**
     * 列表页认的查询键（不含界面语言 `lang`）：web 控制器的页面缓存键、canonical 与筛选页判定都用这一份——与实际接受的参数同源，
     * 否则漏掉的筛选参数会让不同筛选命中同一缓存条目。
     *
     * @var array<int, string>
     */
    public const PAGE_QUERY_KEYS = ['type_id', 'letter', 'class', 'tag', 'level', 'order', 'page', 'per_page', 'wd', 'sex', 'sort', 'ids', 'area', 'blood', 'starsign'];

    public const ALLOWED_QUERY_KEYS = [...self::PAGE_QUERY_KEYS, 'lang'];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly DataCache $dataCache,
        private readonly ConfigService $configService,
        private readonly ContentTaxonomyReader $taxonomyReader,
        private readonly MeiliSearchGateway $meiliGateway,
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

        // ：随机次序不读不写列表缓存（v10 `$use_rand ? null : Cache::get()`）。
        if ($page > self::MAX_CACHED_PAGE || $filters['order'] === ContentListOrder::RANDOM) {
            return $this->buildList($filters, $page, $perPage, $lang);
        }

        $key = $this->cacheKey->make('actor', $lang, 'list:' . $this->filterCacheRest($filters, $page, $perPage));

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
    public function detail(int $id, string $lang): array
    {
        $result = $this->cachedDetail($id, $lang);
        if ($result === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $result;
    }

    /**
     * web 演员详情页数据；`null` 表示不可见（404）。
     *
     * @return array<string, mixed>|null
     */
    public function webDetail(int $id, string $lang): ?array
    {
        return $this->cachedDetail($id, $lang);
    }

    /**
     * 该演员在已启用语言集合中，哪些语言存在非空 `name` 译文（web 页
     * hreflang alternates 用；默认语言恒视为"存在"）。
     *
     * @return array<int, string>
     */
    public function translatedLangs(int $actorId): array
    {
        $default = $this->defaultLang();
        $langs   = [$default];

        $rows = Db::name('actor_i18n')->where('actor_id', $actorId)->select()->toArray();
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
        $key = $this->cacheKey->make('actor', $lang, 'detail:' . $id);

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
     * @return array<string, mixed>
     */
    private function normalizeFilters(array $query): array
    {
        $filters = [];

        if (array_key_exists('type_id', $query)) {
            $filters['type_id'] = (int) $query['type_id'];
        }

        $filters['class'] = $this->stringFilterValue($query, 'class');
        $filters['tag']   = $this->stringFilterValue($query, 'tag');

        // （v10 `listCacheData()` 的 `wd`：`actor_name|actor_en` 包含匹配）。
        $wd = $this->stringFilterValue($query, 'wd');
        if ($wd !== null && trim($wd) !== '') {
            $filters['wd'] = trim($wd);
        }

        // ：v10 `actor_sex = `。
        $sex = $this->stringFilterValue($query, 'sex');
        if ($sex !== null) {
            $filters['sex'] = $sex;
        }

        // （v10 `Actor.php::listCacheData()`：`ids`，`area`/`blood`/`starsign` 逗号 IN）。
        // ：v10 `letter`（逗号 IN、`0-9`）、`level`（逗号 IN、`all`）；`'0'` 照 v10 `!empty` 视为没传。
        $filters += ContentListFilters::common($query);
        $filters += ContentListFilters::parse($query, ['ids'], [], ['area' => 'area', 'blood' => 'blood', 'starsign' => 'starsign']);

        $filters['order'] = ContentListOrder::order($this->stringFilterValue($query, 'order'));
        $filters['sort']  = ContentListOrder::sort($this->stringFilterValue($query, 'sort'));

        return $filters;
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

        if (array_key_exists('type_id', $filters)) {
            $typeId = $filters['type_id'];
            $query->where(function ($q) use ($typeId): void {
                $q->where('type_id', $typeId)->whereOr('type_id_1', $typeId);
            });
        }

        if (array_key_exists('wd', $filters)) {
            // 繁简变体、`%`/`_` 字面量，同 `VodPublicService`；：Meili 开启时先用 Meili 召回
            // （v10 演员的文本筛选只有 name，v11 演员列表不认 name，所以总是可以走 Meili）。tag/class 照常在 MySQL 筛。
            $this->meiliGateway->applyListKeyword($query, MeiliMid::ACTOR, (string) $filters['wd'], ['name', 'en'], [], false);
        }

        if (array_key_exists('sex', $filters)) {
            $query->where('sex', $filters['sex']);
        }

        if ($filters['tag'] !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM content_tag INNER JOIN tag ON tag.id = content_tag.tag_id WHERE content_tag.mid = ? AND content_tag.rid = actor.id AND tag.name = ?)',
                [self::MID, $filters['tag']],
            );
        }

        if ($filters['class'] !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM content_class INNER JOIN class ON class.id = content_class.class_id WHERE content_class.mid = ? AND content_class.rid = actor.id AND class.name = ?)',
                [self::MID, $filters['class']],
            );
        }

        ContentListFilters::apply($query, $filters);
        ContentListOrder::apply($query, $filters['order'], $filters['sort'], $perPage, $this->configService, array_key_exists('ids', $filters));

        $total = (clone $query)->count();

        /** @var \think\db\Query $query */
        $rows = $query->field([
            'id', 'type_id', 'type_id_1', 'name', 'en', 'alias', 'letter', 'sex', 'color',
            'pic', 'blurb', 'remarks', 'area', 'score', 'hits', 'hits_day', 'hits_week',
            'hits_month', 'updated_at',
        ])->page($page, $perPage)->select()->toArray();

        $defaultLang  = $this->defaultLang();
        $ids          = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $translations = $ids === [] || $lang === $defaultLang ? [] : $this->i18nForIds($ids, $lang);

        $items = array_map(
            fn (array $row): array => $this->formatListItem($row, $lang, $defaultLang, $translations[(int) $row['id']] ?? null),
            $rows,
        );

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    private function visibleQuery(): \think\db\Query
    {
        /** @var \think\db\Query $query */
        $query = Db::name('actor');

        return $query->where('status', 1)->whereNull('recycled_at');
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function i18nForIds(array $ids, string $lang): array
    {
        $rows = Db::name('actor_i18n')->whereIn('actor_id', $ids)->where('lang', $lang)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['actor_id']] = $row;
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

        [$name, $nameFallback]   = $this->pick($useDefault, (string) $row['name'], $tr['name'] ?? null);
        [$alias, $aliasFallback] = $this->pick($useDefault, (string) $row['alias'], $tr['alias'] ?? null);
        [$blurb, $blurbFallback] = $this->pick($useDefault, (string) $row['blurb'], $tr['blurb'] ?? null);

        return [
            'id'             => (int) $row['id'],
            'type_id'        => (int) $row['type_id'],
            'type_id_1'      => (int) $row['type_id_1'],
            'name'           => $name,
            'name_fallback'  => $nameFallback,
            'en'             => (string) $row['en'],
            'alias'          => $alias,
            'alias_fallback' => $aliasFallback,
            'letter'         => (string) $row['letter'],
            'sex'            => (string) $row['sex'],
            'color'          => (string) $row['color'],
            'pic'            => (string) $row['pic'],
            'blurb'          => $blurb,
            'blurb_fallback' => $blurbFallback,
            'remarks'        => (string) $row['remarks'],
            'area'           => (string) $row['area'],
            'score'          => (float) $row['score'],
            'hits'           => (int) $row['hits'],
            'hits_day'       => (int) $row['hits_day'],
            'hits_week'      => (int) $row['hits_week'],
            'hits_month'     => (int) $row['hits_month'],
            'updated_at'     => $row['updated_at'],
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
        $tr          = $lang === $defaultLang ? null : Db::name('actor_i18n')->where('actor_id', $id)->where('lang', $lang)->find();

        $listItemFields = $this->formatListItem($row, $lang, $defaultLang, $tr);

        [$content, $contentFallback] = $this->pick($lang === $defaultLang, (string) $row['content'], $tr['content'] ?? null);

        // ：area/lang/state/version 等补充可译字段与 tags/classes 照 v10 只在详情叠加译文（`mac_content_lang_overlay()`），列表仍是原文
        return array_merge($listItemFields, [
            'height'           => (string) $row['height'],
            'weight'           => (string) $row['weight'],
            'birthday'         => (string) $row['birthday'],
            'area'             => ContentI18nOverlay::text($tr, 'area', (string) $row['area']),
            'remarks'          => ContentI18nOverlay::text($tr, 'remarks', (string) $row['remarks']),
            'birth_area'       => ContentI18nOverlay::text($tr, 'birth_area', (string) $row['birth_area']),
            'blood'            => (string) $row['blood'],
            'starsign'         => ContentI18nOverlay::text($tr, 'starsign', (string) $row['starsign']),
            'school'           => ContentI18nOverlay::text($tr, 'school', (string) $row['school']),
            'works'            => ContentI18nOverlay::text($tr, 'works', (string) $row['works']),
            'jump_url'         => (string) $row['jump_url'],
            'content'          => $content,
            'content_fallback' => $contentFallback,
            'tags'             => ContentI18nOverlay::names($tr, 'tag', $this->taxonomyReader->tagNames(self::MID, $id)),
            'classes'          => ContentI18nOverlay::names($tr, 'class', $this->taxonomyReader->classNames(self::MID, $id)),
            // 阶段 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」：详情补充
            // 展示字段，`score` 已经存在（formatListItem() 里有），这里只补
            // up/down/score_num——三者与 score 同源（buffer:flush 落库后的
            // 值，见 ContentDiggFlusher/ContentScoreFlusher），跟 score/hits
            // 一样存在"异步落库延迟"，不是实时值。同 vod/art/manga 阶段 6C
            // 既有做法。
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
