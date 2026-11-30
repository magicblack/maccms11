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
use think\facade\Db;

/**
 * 前台专题查询（阶段 4D「前台与计数」计划任务 4D-1/4D-2）：`GET /api/topics`、
 * `GET /api/topics/{id}` 与 web 详情页共用的数据组装。骨架照抄
 * `ActorPublicService`，不修改 `TopicService`（后台读写），本类只读，且只读
 * 可见专题：`status=1 AND recycled_at IS NULL`。`topic` 没有 `type_id`，
 * 不做分类启用检查。
 *
 * 4D-2「专题关联内容合并」：v10 的两路合并（精确 `content_relation` +
 * `topic_tag` 模糊匹配）在本类内 `array_merge`：
 * - 第一路（精确）：`content_relation`（`src_mid=3`）按 `sort` 升序取
 *   `dst_mid`/`dst_id`，回查 vod/art 的可见行；
 * - 第二路（模糊）：专题自身的标签（`content_tag mid=3`）命中的 vod 与 art，各自按 `updated_at` 降序，影片在前、
 *   文章在后——照 v10 `common/model/Topic.php:343-362`（`topic_tag` 同时匹配 `vod_tag` 与 `art_tag`）。
 *   前按 `mid_scope` 只取一个模块，而 `mid_scope` 实际是 v10 `topic_type` 分类文本，与关联范围无关；
 * - 两路按「精确在前、模糊在后」拼接并按 `(mid,id)` 去重，然后分页
 *   （`page`/`limit`，`limit` 上限 50，字段名故意不叫 `per_page`——与
 *   5 个模块统一列表分页的 `page`/`per_page` 区分，避免与「专题自身也支持
 *   分页参数」混淆，同计划正文 4D-2 节字面）。
 * - 返回项只含前台需要的最小字段集（`mid`/`id`/`name`/`en`/`pic`/`hits`/
 *   `updated_at`），不复用 `VodPublicService`/`ArtPublicService` 的完整
 *   列表项形状——那两个类的格式化方法是私有的，且完整形状里的分页/受限
 *   置空等字段对专题聚合场景没有意义；不做多语言回退（专题聚合是跨模块的
 *   轻量引用列表，各条目本身的完整多语言数据由它们各自的详情接口提供）。
 */
final class TopicPublicService
{
    /** `mid=3`：专题模块，同 `TopicService::MID`。 */
    private const MID = 3;

    /** `content_relation.dst_mid`：1=影片 2=文章，同 `TopicService::ALLOWED_DST_MID`。 */
    private const MID_VOD = 1;

    private const MID_ART = 2;

    private const MAX_CACHED_PAGE = 10;

    /** 模糊路候选行数上限，防止单条标签命中过多内容时查询过大（无计划字面依据，纯性能保护）。 */
    private const MAX_FUZZY_CANDIDATES = 200;

    /** @var array<int, string> */
    private const ALLOWED_LIST_QUERY_KEYS = ['order', 'level', 'page', 'per_page', 'lang', 'wd'];

    /** @var array<int, string> */
    private const ALLOWED_DETAIL_QUERY_KEYS = ['page', 'limit', 'lang'];

    /**
     * `GET /api/topics/recommend`（阶段 19「运维支撑与合规收尾」计划任务
     * 包 19M，v10 对照 `application/api/controller/Topic.php::
     * get_recommend()`）允许的查询键。
     *
     * @var array<int, string>
     */
    private const ALLOWED_RECOMMEND_QUERY_KEYS = ['ids', 'num', 'start', 'by', 'lang'];

    private const RECOMMEND_NUM_DEFAULT = 5;

    private const RECOMMEND_NUM_MIN = 1;

    private const RECOMMEND_NUM_MAX = 20;

    /** `ids` 原始查询串长度上限（v10 没有这道限制，纯防护：挡住超长字符串在 `explode()` 后产生海量数组）。 */
    private const RECOMMEND_IDS_MAX_LENGTH = 2000;

    /** `by`（非 `ids` 分支的排序字段，v10 只支持这两个，`list()` 的 `hits_day` 等扩展排序不适用本端点）。 */
    private const RECOMMEND_BY_COLUMNS = [
        'time' => 'updated_at',
        'hits' => 'hits',
    ];

    /** @var array<string, string> */
    private const ORDER_COLUMNS = [
        'time'       => 'updated_at',
        'hits'       => 'hits',
        'hits_day'   => 'hits_day',
        'hits_week'  => 'hits_week',
        'hits_month' => 'hits_month',
        'score'      => 'score',
    ];

    /** 同 `TopicService::EXTEND_FIELDS`。 */
    private const EXTEND_FIELDS = ['type', 'area', 'lang', 'year', 'star', 'director', 'state', 'version'];

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly DataCache $dataCache,
        private readonly ConfigService $configService,
        private readonly ContentTaxonomyReader $taxonomyReader,
        private readonly ContentVoteService $contentVote,
        private readonly MeiliSearchGateway $meiliGateway,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query, string $lang): array
    {
        $this->assertNoUnknownKeys($query, self::ALLOWED_LIST_QUERY_KEYS);

        $page    = $this->queryInt($query, 'page', 1);
        $perPage = $this->queryInt($query, 'per_page', 20);
        $order   = $this->resolveOrder($query);
        $level   = array_key_exists('level', $query) ? (int) $query['level'] : null;
        // ：v10 `wd`（`topic_name|topic_en|topic_sub` 包含匹配）。
        $wd = isset($query['wd']) && is_string($query['wd']) && trim($query['wd']) !== '' ? trim($query['wd']) : null;

        if ($page > self::MAX_CACHED_PAGE) {
            return $this->buildList($order, $level, $page, $perPage, $lang, $wd);
        }

        $key = $this->cacheKey->make('topic', $lang, 'list:' . $order . ':' . ($level ?? 'all') . ':' . $page . ':' . $perPage . ($wd === null ? '' : ':wd:' . hash('sha256', $wd)));

        /** @var array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}|null $cached */
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $result = $this->buildList($order, $level, $page, $perPage, $lang, $wd);
        $this->dataCache->put($key, $result);

        return $result;
    }

    /**
     * 专题推荐位（阶段 19「运维支撑与合规收尾」计划任务包 19M，v10 对照
     * `Topic::get_recommend()`）。两种互斥形态，规则逐条照 v10：
     *
     * - **传 `ids`**（逗号分隔，按出现顺序）：结果**恒定长度 = `num`**——
     *   多出的 id 截断，不足的用占位补全（`empty=true`，其余字段为空/0），
     *   不可见（`status!=1` 或已回收）或查无此 id 的位置同样补占位，
     *   用于首页固定网格位（"编辑手动把指定专题固定到指定格子，缺失时
     *   该格显示占位而不是错位"）。
     * - **不传 `ids`**：按 `by`（`time`/`hits`，默认 `time`）取热门榜，
     *   `start` 偏移 + `num` 条数（`limit(start, num)`），结果条数随实际
     *   可见专题数量变化，不补占位。
     *
     * `num` 默认 5，钳制 1-20（v10 原样）。v11 不做"服务端拼 URL"
     * （`topic_link`，架构差异，见 `Type.php` 一节既定口径），响应字段
     * 复用 `formatListItem()`（`PublicTopicListItem` 形状）+ `empty` 标记，
     * 不透出 v10 专用的 `topic_link`/`topic_id` 等字段名。
     *
     * 结果按 `topic` 缓存域整体缓存（与 `list()`/`detail()` 共用同一个
     * 已登记域，见 `CacheShapeDomainRegistry`），`ids` 场景下不同 `ids`
     * 组合产生不同 cache key，站长在后台调整固定位的 `ids` 后天然读到新
     * 缓存，不需要额外的失效动作。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function recommend(array $query, string $lang): array
    {
        $this->assertNoUnknownKeys($query, self::ALLOWED_RECOMMEND_QUERY_KEYS);

        $num = $this->queryInt($query, 'num', self::RECOMMEND_NUM_DEFAULT);
        $num = max(self::RECOMMEND_NUM_MIN, min(self::RECOMMEND_NUM_MAX, $num));

        $idsRaw = array_key_exists('ids', $query) && is_string($query['ids']) ? trim($query['ids']) : '';
        if (mb_strlen($idsRaw) > self::RECOMMEND_IDS_MAX_LENGTH) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($idsRaw !== '') {
            $key = $this->cacheKey->make('topic', $lang, 'recommend:ids:' . $idsRaw . ':' . $num);

            /** @var array{items: array<int, array<string, mixed>>, total: int}|null $cached */
            $cached = $this->dataCache->get($key);
            if ($cached !== null) {
                return $cached;
            }

            $result = $this->buildRecommendByIds($idsRaw, $num, $lang);
            $this->dataCache->put($key, $result);

            return $result;
        }

        $start = max(0, $this->queryInt($query, 'start', 0));
        $by    = array_key_exists('by', $query) && is_string($query['by']) && array_key_exists($query['by'], self::RECOMMEND_BY_COLUMNS)
            ? $query['by']
            : 'time';

        $key = $this->cacheKey->make('topic', $lang, 'recommend:popular:' . $by . ':' . $start . ':' . $num);

        /** @var array{items: array<int, array<string, mixed>>, total: int}|null $cached */
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $result = $this->buildRecommendPopular($by, $start, $num, $lang);
        $this->dataCache->put($key, $result);

        return $result;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    public function detail(int $id, array $query, string $lang): array
    {
        $this->assertNoUnknownKeys($query, self::ALLOWED_DETAIL_QUERY_KEYS);

        $topic = $this->cachedTopic($id, $lang);
        if ($topic === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $page  = $this->queryInt($query, 'page', 1);
        $limit = $this->queryInt($query, 'limit', 20);

        return array_merge($topic, $this->relatedContent($id, $page, $limit));
    }

    /**
     * web 专题详情页数据；`null` 表示不可见（404）。
     *
     * @return array{topic: array<string, mixed>, related: array<string, mixed>}|null
     */
    public function webDetail(int $id, string $lang, int $page = 1, int $limit = 20): ?array
    {
        $topic = $this->cachedTopic($id, $lang);
        if ($topic === null) {
            return null;
        }

        return ['topic' => $topic, 'related' => $this->relatedContent($id, $page, $limit)];
    }

    /**
     * @return array<int, string>
     */
    public function translatedLangs(int $topicId): array
    {
        $default = $this->defaultLang();
        $langs   = [$default];

        $rows = Db::name('topic_i18n')->where('topic_id', $topicId)->select()->toArray();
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
     * 专题主体字段（不含关联内容），供 `detail()`/`webDetail()` 共用；
     * `null` 表示不可见。
     *
     * @return array<string, mixed>|null
     */
    private function cachedTopic(int $id, string $lang): ?array
    {
        $key = $this->cacheKey->make('topic', $lang, 'topic:' . $id);

        /** @var array<string, mixed>|false|null $cached */
        $cached = $this->dataCache->get($key);
        if ($cached !== null) {
            if ($cached === false) {
                return null;
            }

            /** @var array<string, mixed> $cached */

            return $this->withLiveCounters($id, $cached);
        }

        $result = $this->buildTopic($id, $lang);

        $this->dataCache->put($key, $result ?? false);

        return $result === null ? null : $this->withLiveCounters($id, $result);
    }

    /**
     * 点赞缓冲尚未 flush、收藏也不走 topic 表字段：详情不能直接吐缓存里的
     * `up`/`down`（同 `ContentVoteService::displayedDigg()` 对 vod 的口径），
     * 收藏人数按 `user_record` 现查。
     *
     * @param array<string, mixed> $topic
     *
     * @return array<string, mixed>
     */
    private function withLiveCounters(int $id, array $topic): array
    {
        $digg          = $this->contentVote->displayedDigg('topic', $id);
        $topic['up']   = $digg['up'];
        $topic['down'] = $digg['down'];
        $topic['fav']  = $this->displayedFavCount($id);

        return $topic;
    }

    private function displayedFavCount(int $id): int
    {
        return (int) Db::name('user_record')
            ->where('mid', self::MID)
            ->where('type', 2)
            ->where('rid', $id)
            ->count();
    }

    /**
     * @param array<string, mixed> $query
     * @param array<int, string>   $allowedKeys
     */
    private function assertNoUnknownKeys(array $query, array $allowedKeys): void
    {
        foreach (array_keys($query) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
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
     */
    private function resolveOrder(array $query): string
    {
        $order = array_key_exists('order', $query) && is_string($query['order']) ? $query['order'] : 'time';

        return array_key_exists($order, self::ORDER_COLUMNS) ? $order : 'time';
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    private function buildList(string $order, ?int $level, int $page, int $perPage, string $lang, ?string $wd = null): array
    {
        $query = $this->visibleQuery();

        if ($level !== null) {
            $query->where('level', $level);
        }
        if ($wd !== null) {
            // 繁简变体；Meili 开启时先用 Meili 召回。
            $this->meiliGateway->applyListKeyword($query, MeiliMid::TOPIC, $wd, ['name', 'en', 'sub'], [], false);
        }

        $orderColumn = self::ORDER_COLUMNS[$order];
        $query->order($orderColumn, 'desc')->order('id', 'desc');

        $total = (clone $query)->count();

        /** @var \think\db\Query $query */
        $rows = $query->field([
            'id', 'name', 'en', 'sub', 'letter', 'color', 'blurb', 'remarks',
            'pic', 'pic_thumb', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month', 'updated_at',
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

    /** @var array<int, string> 推荐位/热门榜查询共用的字段集合，同 `buildList()`。 */
    private const RECOMMEND_FIELDS = [
        'id', 'name', 'en', 'sub', 'letter', 'color', 'blurb', 'remarks',
        'pic', 'pic_thumb', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month', 'updated_at',
    ];

    /**
     * v10 `ids` 分支：按出现顺序截断/补零到长度恰为 `$num`，查出可见行，
     * 缺失/不可见位置用占位补全。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    private function buildRecommendByIds(string $idsRaw, int $num, string $lang): array
    {
        $parts      = explode(',', $idsRaw);
        $orderedIds = [];
        foreach ($parts as $part) {
            if (count($orderedIds) >= $num) {
                break;
            }
            $orderedIds[] = max(0, (int) trim($part));
        }
        while (count($orderedIds) < $num) {
            $orderedIds[] = 0;
        }
        $orderedIds = array_slice($orderedIds, 0, $num);

        $wantIds = array_values(array_unique(array_filter($orderedIds, static fn (int $id): bool => $id > 0)));

        $byId = [];
        if ($wantIds !== []) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $this->visibleQuery()->whereIn('id', $wantIds)->field(self::RECOMMEND_FIELDS)->select()->toArray();
            foreach ($rows as $row) {
                $byId[(int) $row['id']] = $row;
            }
        }

        $defaultLang  = $this->defaultLang();
        $translations = $byId === [] || $lang === $defaultLang ? [] : $this->i18nForIds(array_keys($byId), $lang);

        $items = [];
        foreach ($orderedIds as $tid) {
            if ($tid <= 0 || !isset($byId[$tid])) {
                $items[] = $this->recommendPlaceholder();

                continue;
            }

            $formatted          = $this->formatListItem($byId[$tid], $lang, $defaultLang, $translations[$tid] ?? null);
            $formatted['empty'] = false;
            $items[]            = $formatted;
        }

        return ['items' => $items, 'total' => count($items)];
    }

    /**
     * v10 无 `ids` 分支：按 `$by` 对应列降序、`start` 偏移取 `$num` 条，不
     * 补占位（结果条数随实际可见数据量变化）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    private function buildRecommendPopular(string $by, int $start, int $num, string $lang): array
    {
        $orderColumn = self::RECOMMEND_BY_COLUMNS[$by];

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->visibleQuery()
            ->order($orderColumn, 'desc')->order('id', 'desc')
            ->field(self::RECOMMEND_FIELDS)
            ->limit($start, $num)
            ->select()->toArray();

        $defaultLang  = $this->defaultLang();
        $ids          = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $translations = $ids === [] || $lang === $defaultLang ? [] : $this->i18nForIds($ids, $lang);

        $items = array_map(function (array $row) use ($lang, $defaultLang, $translations): array {
            $formatted          = $this->formatListItem($row, $lang, $defaultLang, $translations[(int) $row['id']] ?? null);
            $formatted['empty'] = false;

            return $formatted;
        }, $rows);

        return ['items' => $items, 'total' => count($items)];
    }

    /**
     * 占位记录：`empty=true`，其余字段清零/清空（v10 `topic_empty=1` 语义），
     * 用于 `ids` 分支的缺失位置。字段集合与 `formatListItem()` 的返回形状
     * 一致（不含 `topic_link`，见 `recommend()` 类文档）。
     *
     * @return array<string, mixed>
     */
    private function recommendPlaceholder(): array
    {
        return [
            'id'             => 0,
            'name'           => '',
            'name_fallback'  => false,
            'en'             => '',
            'sub'            => '',
            'sub_fallback'   => false,
            'letter'         => '',
            'color'          => '',
            'blurb'          => '',
            'blurb_fallback' => false,
            'remarks'        => '',
            'pic'            => '',
            'pic_thumb'      => '',
            'score'          => 0.0,
            'hits'           => 0,
            'hits_day'       => 0,
            'hits_week'      => 0,
            'hits_month'     => 0,
            'updated_at'     => null,
            'empty'          => true,
        ];
    }

    private function visibleQuery(): \think\db\Query
    {
        /** @var \think\db\Query $query */
        $query = Db::name('topic');

        return $query->where('status', 1)->whereNull('recycled_at');
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, array<string, mixed>>
     */
    private function i18nForIds(array $ids, string $lang): array
    {
        $rows = Db::name('topic_i18n')->whereIn('topic_id', $ids)->where('lang', $lang)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['topic_id']] = $row;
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
        [$sub, $subFallback]     = $this->pick($useDefault, (string) $row['sub'], $tr['sub'] ?? null);
        [$blurb, $blurbFallback] = $this->pick($useDefault, (string) $row['blurb'], $tr['blurb'] ?? null);

        return [
            'id'             => (int) $row['id'],
            'name'           => $name,
            'name_fallback'  => $nameFallback,
            'en'             => (string) $row['en'],
            'sub'            => $sub,
            'sub_fallback'   => $subFallback,
            'letter'         => (string) $row['letter'],
            'color'          => (string) $row['color'],
            'blurb'          => $blurb,
            'blurb_fallback' => $blurbFallback,
            'remarks'        => (string) $row['remarks'],
            'pic'            => (string) $row['pic'],
            'pic_thumb'      => (string) $row['pic_thumb'],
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
    private function buildTopic(int $id, string $lang): ?array
    {
        $row = $this->visibleQuery()->where('id', $id)->find();
        if ($row === null) {
            return null;
        }

        $defaultLang = $this->defaultLang();
        $tr          = $lang === $defaultLang ? null : Db::name('topic_i18n')->where('topic_id', $id)->where('lang', $lang)->find();

        $listItemFields = $this->formatListItem($row, $lang, $defaultLang, $tr);

        [$seoKey, $seoKeyFallback]     = $this->pick($lang === $defaultLang, (string) $row['seo_key'], $tr['seo_key'] ?? null);
        [$seoDes, $seoDesFallback]     = $this->pick($lang === $defaultLang, (string) $row['seo_des'], $tr['seo_des'] ?? null);
        [$seoTitle, $seoTitleFallback] = $this->pick($lang === $defaultLang, (string) $row['seo_title'], $tr['seo_title'] ?? null);
        [$content, $contentFallback]   = $this->pick($lang === $defaultLang, (string) $row['content'], $tr['content'] ?? null);

        // ：area/lang/state/version 等补充可译字段与 tags/classes 照 v10 只在详情叠加译文（`mac_content_lang_overlay()`），列表仍是原文
        // ：`type` 是 v10 `topic_type`（`common.php:3782` 可译）；v11 原文在 `mid_scope`，译文只叠加在 `type`
        return array_merge($listItemFields, [
            'tpl'                => (string) $row['tpl'],
            'mid_scope'          => (string) $row['mid_scope'],
            'type'               => ContentI18nOverlay::text($tr, 'type', (string) $row['mid_scope']),
            'pic_slide'          => (string) $row['pic_slide'],
            'seo_key'            => $seoKey,
            'seo_key_fallback'   => $seoKeyFallback,
            'seo_des'            => $seoDes,
            'seo_des_fallback'   => $seoDesFallback,
            'seo_title'          => $seoTitle,
            'seo_title_fallback' => $seoTitleFallback,
            'content'            => $content,
            'content_fallback'   => $contentFallback,
            'extend'             => $row['extend'] === null ? array_fill_keys(self::EXTEND_FIELDS, '') : (array) json_decode((string) $row['extend'], true),
            'remarks'            => ContentI18nOverlay::text($tr, 'remarks', (string) $row['remarks']),
            'tags'               => ContentI18nOverlay::names($tr, 'tag', $this->taxonomyReader->tagNames(self::MID, $id)),
            // 阶段 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」：详情补充
            // 展示字段，同 vod/art/manga 阶段 6C 既有做法，见
            // ActorPublicService::buildDetail() 同款注释。
            'up'        => (int) $row['up'],
            'down'      => (int) $row['down'],
            'score_num' => (int) $row['score_num'],
        ]);
    }

    /**
     * 4D-2「专题关联内容合并」：精确 `content_relation` + 标签模糊匹配两路
     * 拼接去重后分页。
     *
     * @return array{items: array<int, array<string, mixed>>, pagination: array{page: int, limit: int, total: int, total_pages: int}}
     */
    private function relatedContent(int $topicId, int $page, int $limit): array
    {
        $exact = $this->exactRelated($topicId);

        $seen = [];
        foreach ($exact as $item) {
            $seen[$item['mid'] . ':' . $item['id']] = true;
        }

        $merged = array_merge($exact, $this->fuzzyRelated($topicId, self::MID_VOD, $seen), $this->fuzzyRelated($topicId, self::MID_ART, $seen));
        $total  = count($merged);

        $offset = ($page - 1) * $limit;
        $items  = array_slice($merged, $offset, $limit);

        return [
            'items'      => $items,
            'pagination' => [
                'page'        => $page,
                'limit'       => $limit,
                'total'       => $total,
                'total_pages' => $limit > 0 ? (int) ceil($total / $limit) : 0,
            ],
        ];
    }

    /**
     * 第一路（精确）：`content_relation`（`src_mid=3`）按 `sort` 升序，回查
     * vod/art 的可见行，不可见行直接剔除。
     *
     * @return array<int, array<string, mixed>>
     */
    private function exactRelated(int $topicId): array
    {
        $rows = Db::name('content_relation')
            ->where('src_mid', self::MID)->where('src_id', $topicId)
            ->order('sort', 'asc')
            ->field(['dst_mid', 'dst_id'])
            ->select()->toArray();

        $vodIds = [];
        $artIds = [];
        foreach ($rows as $row) {
            if ((int) $row['dst_mid'] === self::MID_VOD) {
                $vodIds[] = (int) $row['dst_id'];
            } elseif ((int) $row['dst_mid'] === self::MID_ART) {
                $artIds[] = (int) $row['dst_id'];
            }
        }

        $vodById = $this->visibleContentByIds(self::MID_VOD, $vodIds);
        $artById = $this->visibleContentByIds(self::MID_ART, $artIds);

        $items = [];
        foreach ($rows as $row) {
            $mid = (int) $row['dst_mid'];
            $id  = (int) $row['dst_id'];
            $row = $mid === self::MID_VOD ? ($vodById[$id] ?? null) : ($artById[$id] ?? null);
            if ($row !== null) {
                $items[] = $row;
            }
        }

        return $items;
    }

    /**
     * 第二路（模糊）：专题自身标签（`content_tag mid=3`）命中的目标模块内容
     * （按 `updated_at` 降序），排除已在精确路出现过的 `(mid,id)`。
     *
     * @param array<string, true> $seen
     *
     * @return array<int, array<string, mixed>>
     */
    private function fuzzyRelated(int $topicId, int $targetMid, array $seen): array
    {
        $tagIds = Db::name('content_tag')->where('mid', self::MID)->where('rid', $topicId)->column('tag_id');
        if ($tagIds === []) {
            return [];
        }

        $table = $targetMid === self::MID_VOD ? 'vod' : 'art';

        $candidateIds = Db::name('content_tag')
            ->where('mid', $targetMid)
            ->whereIn('tag_id', $tagIds)
            ->column('rid');
        $candidateIds = array_values(array_unique(array_map('intval', $candidateIds)));

        if ($candidateIds === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        // ：禁用分类（含父分类禁用的子分类）下的内容不出现在专题里（同 #1700）。
        $rows = $this->typeVisibility->excludeDisabledFor($table, Db::name($table)
            ->whereIn('id', $candidateIds)
            ->where('status', 1)->whereNull('recycled_at'))
            ->order('updated_at', 'desc')->order('id', 'desc')
            ->limit(self::MAX_FUZZY_CANDIDATES)
            ->field(['id', 'name', 'en', 'pic', 'hits', 'updated_at'])
            ->select()->toArray();

        $items = [];
        foreach ($rows as $row) {
            $key = $targetMid . ':' . $row['id'];
            if (array_key_exists($key, $seen)) {
                continue;
            }
            $items[] = $this->formatRelatedItem($targetMid, $row);
        }

        return $items;
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, array<string, mixed>> id => 最小字段集
     */
    private function visibleContentByIds(int $mid, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $table = $mid === self::MID_VOD ? 'vod' : 'art';

        $rows = $this->typeVisibility->excludeDisabledFor($table, Db::name($table)
            ->whereIn('id', $ids)
            ->where('status', 1)->whereNull('recycled_at'))
            ->field(['id', 'name', 'en', 'pic', 'hits', 'updated_at'])
            ->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['id']] = $this->formatRelatedItem($mid, $row);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatRelatedItem(int $mid, array $row): array
    {
        return [
            'mid'        => $mid,
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'en'         => (string) $row['en'],
            'pic'        => (string) $row['pic'],
            'hits'       => (int) $row['hits'],
            'updated_at' => $row['updated_at'],
        ];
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
