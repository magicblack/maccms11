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
use app\common\validate\Pagination;
use think\facade\Db;

/**
 * 前台网址导航查询（阶段 4D「前台与计数」计划）：`GET /api/websites`、
 * `GET /api/websites/{id}` 与 web 详情页共用的数据组装。骨架照抄
 * `ActorPublicService`，不修改 `WebsiteService`（后台读写），本类只读，且
 * 只读可见网址：`status=1 AND recycled_at IS NULL`，不看所属分类是否隐藏——照 v10
 * （列表 `model/Website.php:243`、详情 `common.php:3696` 都只判 `website_status`，）。
 *
 * `pic_screenshot` 落库是 JSON 数组，原样以数组返回；`referer`/
 * `referer_day`/`referer_week`/`referer_month`/`referer_at` 是内部带回
 * 流量计数，不出现在任何响应里（4D 计划正文明确要求）。
 */
final class WebsitePublicService
{
    /** `mid=11`：网址导航模块，同 `WebsiteService::MID`。 */
    private const MID = 11;

    private const MAX_CACHED_PAGE = 10;

    /** @var array<int, string> */
    //  新增 `ids`, `area`, `website_lang`, `name`（v10 `listCacheData()` 的分页参数）。
    public const ALLOWED_QUERY_KEYS = ['type_id', 'letter', 'class', 'tag', 'level', 'order', 'page', 'per_page', 'lang', 'wd', 'sort', 'ids', 'area', 'website_lang', 'name'];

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
        // ：web `/search?module=website` 不经 WebsitePublicListValidate，超大页码让 offset 溢出成 float
        Pagination::assertPageWithinMax($page);
        $filters = $this->normalizeFilters($query);

        // ：随机次序不读不写列表缓存（v10 `$use_rand ? null : Cache::get()`）。
        if ($page > self::MAX_CACHED_PAGE || $filters['order'] === ContentListOrder::RANDOM) {
            return $this->buildList($filters, $page, $perPage, $lang);
        }

        $key = $this->cacheKey->make('website', $lang, 'list:' . $this->filterCacheRest($filters, $page, $perPage));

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
     * web 网址详情页数据；`null` 表示不可见（404）。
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
    public function translatedLangs(int $websiteId): array
    {
        $default = $this->defaultLang();
        $langs   = [$default];

        $rows = Db::name('website_i18n')->where('website_id', $websiteId)->select()->toArray();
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
        $key = $this->cacheKey->make('website', $lang, 'detail:' . $id);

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

        // （v10 `listCacheData()` 的 `wd`：`website_name|website_en` 包含匹配）。
        $wd = $this->stringFilterValue($query, 'wd');
        if ($wd !== null && trim($wd) !== '') {
            $filters['wd'] = trim($wd);
        }

        // （v10 `Website.php::listCacheData()`：`ids`，`area`/`lang`/`name` 逗号 IN；`lang` 在 v11 叫 `website_lang`，`lang` 已是界面语言）。
        // ：v10 `letter`（逗号 IN、`0-9`）、`level`（逗号 IN、`all`）；`'0'` 照 v10 `!empty` 视为没传。
        $filters += ContentListFilters::common($query);
        $filters += ContentListFilters::parse($query, ['ids'], [], ['area' => 'area', 'website_lang' => 'lang', 'name' => 'name']);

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
            // 繁简变体、`%`/`_` 字面量，同 `VodPublicService`；：Meili 开启时先用 Meili 召回（文本筛选 name/tag/class）。
            $this->meiliGateway->applyListKeyword($query, MeiliMid::WEBSITE, (string) $filters['wd'], ['name', 'en'], [
                'tags'    => $filters['tag']   !== null ? [$filters['tag']] : [],
                'classes' => $filters['class'] !== null ? [$filters['class']] : [],
            ], $filters['tag'] !== null || $filters['class'] !== null || isset($filters['in:name']));
        }

        if ($filters['tag'] !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM content_tag INNER JOIN tag ON tag.id = content_tag.tag_id WHERE content_tag.mid = ? AND content_tag.rid = website.id AND tag.name = ?)',
                [self::MID, $filters['tag']],
            );
        }

        if ($filters['class'] !== null) {
            $query->whereRaw(
                'EXISTS (SELECT 1 FROM content_class INNER JOIN class ON class.id = content_class.class_id WHERE content_class.mid = ? AND content_class.rid = website.id AND class.name = ?)',
                [self::MID, $filters['class']],
            );
        }

        ContentListFilters::apply($query, $filters);
        ContentListOrder::apply($query, $filters['order'], $filters['sort'], $perPage, $this->configService, array_key_exists('ids', $filters));

        $total = (clone $query)->count();

        /** @var \think\db\Query $query */
        $rows = $query->field([
            'id', 'type_id', 'type_id_1', 'name', 'sub', 'en', 'letter', 'color',
            'pic', 'area', 'lang', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month', 'updated_at',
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
        $query = Db::name('website');

        return $query->where('status', 1)->whereNull('recycled_at');
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function i18nForIds(array $ids, string $lang): array
    {
        $rows = Db::name('website_i18n')->whereIn('website_id', $ids)->where('lang', $lang)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['website_id']] = $row;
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

        [$name, $nameFallback] = $this->pick($useDefault, (string) $row['name'], $tr['name'] ?? null);
        [$sub, $subFallback]   = $this->pick($useDefault, (string) $row['sub'], $tr['sub'] ?? null);

        return [
            'id'            => (int) $row['id'],
            'type_id'       => (int) $row['type_id'],
            'type_id_1'     => (int) $row['type_id_1'],
            'name'          => $name,
            'name_fallback' => $nameFallback,
            'sub'           => $sub,
            'sub_fallback'  => $subFallback,
            'en'            => (string) $row['en'],
            'letter'        => (string) $row['letter'],
            'color'         => (string) $row['color'],
            'pic'           => (string) $row['pic'],
            'area'          => (string) $row['area'],
            'lang'          => (string) $row['lang'],
            'score'         => (float) $row['score'],
            'hits'          => (int) $row['hits'],
            'hits_day'      => (int) $row['hits_day'],
            'hits_week'     => (int) $row['hits_week'],
            'hits_month'    => (int) $row['hits_month'],
            'updated_at'    => $row['updated_at'],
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
        $tr          = $lang === $defaultLang ? null : Db::name('website_i18n')->where('website_id', $id)->where('lang', $lang)->find();

        $listItemFields = $this->formatListItem($row, $lang, $defaultLang, $tr);

        [$blurb, $blurbFallback]     = $this->pick($lang === $defaultLang, (string) $row['blurb'], $tr['blurb'] ?? null);
        [$content, $contentFallback] = $this->pick($lang === $defaultLang, (string) $row['content'], $tr['content'] ?? null);

        // ：area/lang/state/version 等补充可译字段与 tags/classes 照 v10 只在详情叠加译文（`mac_content_lang_overlay()`），列表仍是原文
        return array_merge($listItemFields, [
            'jump_url'         => (string) $row['jump_url'],
            'pic_screenshot'   => $row['pic_screenshot'] === null ? [] : array_values((array) json_decode((string) $row['pic_screenshot'], true)),
            'logo'             => (string) $row['logo'],
            'remarks'          => ContentI18nOverlay::text($tr, 'remarks', (string) $row['remarks']),
            'area'             => ContentI18nOverlay::text($tr, 'area', (string) $row['area']),
            'lang'             => ContentI18nOverlay::text($tr, 'language', (string) $row['lang']),
            'blurb'            => $blurb,
            'blurb_fallback'   => $blurbFallback,
            'content'          => $content,
            'content_fallback' => $contentFallback,
            'tags'             => ContentI18nOverlay::names($tr, 'tag', $this->taxonomyReader->tagNames(self::MID, $id)),
            'classes'          => ContentI18nOverlay::names($tr, 'class', $this->taxonomyReader->classNames(self::MID, $id)),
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
