<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\CacheKey;
use think\facade\Db;

/**
 * 前台直播分类查询（阶段 4D「前台与计数」计划）：`GET /api/live-categories`。
 * 骨架照抄 `ActorPublicService` 的列表部分，不修改 `LiveCategoryService`
 * （后台读写），本类只读。`live_category` 8 列没有 `recycled_at`
 * （4C 已确认「无回收站，直接物理删除」），可见性只判 `status=1`。
 *
 * 只有列表，没有单条详情端点（4D 计划正文只列了
 * `GET /api/live-categories`，没有 `GET /api/live-categories/{id}`）；
 * 也没有多语言（`live_category` 没有 `*_i18n` 表）、没有点击计数
 * （4D 计划的 hit 端点只有 actor/role/topic/website/live 五个，不含
 * 分类本身）。
 */
final class LiveCategoryPublicService
{
    private const CACHE_TTL = 300;

    private const MAX_CACHED_PAGE = 10;

    /** @var array<int, string> */
    private const ALLOWED_QUERY_KEYS = ['page', 'per_page'];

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

        if ($page > self::MAX_CACHED_PAGE) {
            return $this->buildList($page, $perPage);
        }

        $key = $this->cacheKey->make('live_category', '_', 'list:' . $page . ':' . $perPage);

        /** @var array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $result = $this->buildList($page, $perPage);
        $this->cacheKey->put($key, $result, self::CACHE_TTL);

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
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    private function buildList(int $page, int $perPage): array
    {
        $query = Db::name('live_category')->where('status', 1);
        $total = (clone $query)->count();

        $rows = $query->order('sort', 'asc')->order('id', 'asc')
            ->field(['id', 'name', 'en', 'pic'])
            ->page($page, $perPage)->select()->toArray();

        $items = array_map(static fn (array $row): array => [
            'id'   => (int) $row['id'],
            'name' => (string) $row['name'],
            'en'   => (string) $row['en'],
            'pic'  => (string) $row['pic'],
        ], $rows);

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }
}
