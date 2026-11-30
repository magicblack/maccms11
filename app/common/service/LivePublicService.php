<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\CacheKey;
use think\facade\Db;

/**
 * 前台直播频道查询（阶段 4D「前台与计数」计划）：`GET /api/lives`、
 * `GET /api/lives/{id}` 与 web 详情页共用的数据组装。骨架照抄
 * `ActorPublicService`，不修改 `LiveService`（后台读写），本类只读。
 *
 * 可见性：只看 `live.status=1`，不看所属分类是否停用、也不要求有分类（`cate_id=0`，）——照 v10
 * `api\Live::get_list()`/`get_detail()`（`api/controller/Live.php:53,125`，）；
 * `live`(19 列)/`live_category`(8 列) 都没有 `recycled_at`，4C 已确认
 * 「无回收站，直接物理删除」，不判该列（4D 计划正文「可见性统一」一节
 * 明确的例外）。
 *
 * **不做多语言**：`live_i18n` 表虽然存在（`20260910000007` 第 292-302
 * 行），但 4C 的 admin 端从未写过这张表（没有对应的写入口），4D 只做
 * 只读前台、不越权补 4C 遗留的写入口，因此本类不读 `live_i18n`——5 个
 * 模块里 live 是唯一的多语言例外（由派单方裁定，见计划「实施变更（4D）」
 * 小节）。等 4C 补丁批次把 admin 端 `live_i18n` 写入口补齐后，再回来接上
 * 这里的读取。
 *
 * 详情线路 `urls`（`live_url` 表）按 `sort` 升序原样返回，不压缩空档
 * （4C「保号语义」，4D 计划正文重申）。
 */
final class LivePublicService
{
    private const CACHE_TTL = 300;

    private const MAX_CACHED_PAGE = 10;

    /** @var array<int, string> */
    private const ALLOWED_QUERY_KEYS = ['cate_id', 'page', 'per_page'];

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(array $query): array
    {
        $this->assertNoUnknownKeys($query);

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;
        $cateId  = array_key_exists('cate_id', $query) ? (int) $query['cate_id'] : null;

        if ($page > self::MAX_CACHED_PAGE) {
            return $this->buildList($cateId, $page, $perPage);
        }

        $key = $this->cacheKey->make('live', '_', 'list:' . ($cateId ?? 0) . ':' . $page . ':' . $perPage);

        /** @var array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $result = $this->buildList($cateId, $page, $perPage);
        $this->cacheKey->put($key, $result, self::CACHE_TTL);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $result = $this->cachedDetail($id);
        if ($result === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $result;
    }

    /**
     * web 直播详情页数据；`null` 表示不可见（404）。
     *
     * @return array<string, mixed>|null
     */
    public function webDetail(int $id): ?array
    {
        return $this->cachedDetail($id);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cachedDetail(int $id): ?array
    {
        $key = $this->cacheKey->make('live', '_', 'detail:' . $id);

        /** @var array<string, mixed>|false|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        $result = $this->buildDetail($id);

        $this->cacheKey->put($key, $result ?? false, self::CACHE_TTL);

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
     * `cate_id` 提供时按 `sort DESC, id ASC` 排序（，照 v10 `api\Live::get_list()` 默认
     * `orderby=sort` → `live_sort desc, live_id asc`，v10 前台列表页与选台器都用它）；未提供时按
     * `updated_at DESC, id DESC`。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    private function buildList(?int $cateId, int $page, int $perPage): array
    {
        $query = $this->visibleQuery();
        if ($cateId !== null) {
            $query->where('cate_id', $cateId);
        }

        $total = (clone $query)->count();

        if ($cateId !== null) {
            $query->order('sort', 'desc')->order('id', 'asc');
        } else {
            $query->order('updated_at', 'desc')->order('id', 'desc');
        }

        /** @var \think\db\Query $query */
        $rows = $query->field([
            'id', 'cate_id', 'name', 'sub', 'en', 'pic', 'blurb', 'hits', 'hits_day', 'hits_week', 'hits_month', 'updated_at',
        ])->page($page, $perPage)->select()->toArray();

        $items = array_map($this->formatListItem(...), $rows);

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    private function visibleQuery(): \think\db\Query
    {
        /** @var \think\db\Query $query */
        $query = Db::name('live');

        return $query->where('status', 1);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatListItem(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'cate_id'    => (int) $row['cate_id'],
            'name'       => (string) $row['name'],
            'sub'        => (string) $row['sub'],
            'en'         => (string) $row['en'],
            'pic'        => (string) $row['pic'],
            'blurb'      => (string) $row['blurb'],
            'hits'       => (int) $row['hits'],
            'hits_day'   => (int) $row['hits_day'],
            'hits_week'  => (int) $row['hits_week'],
            'hits_month' => (int) $row['hits_month'],
            'updated_at' => $row['updated_at'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildDetail(int $id): ?array
    {
        $row = $this->visibleQuery()->where('id', $id)->find();
        if ($row === null) {
            return null;
        }

        $urlRows = Db::name('live_url')->where('live_id', $id)->order('sort', 'asc')->select()->toArray();

        return array_merge($this->formatListItem($row), [
            'content' => (string) $row['content'],
            'urls'    => array_map(static fn (array $u): array => [
                'sort'     => (int) $u['sort'],
                'quality'  => (string) $u['quality'],
                'protocol' => (string) $u['protocol'],
                'url'      => (string) $u['url'],
            ], $urlRows),
        ]);
    }
}
