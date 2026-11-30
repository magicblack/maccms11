<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\CacheKey;
use think\db\BaseQuery;
use think\facade\Db;

/**
 * 前台「生效禁用分类」集合：禁用分类下的视频/文章/漫画在前台一律不可见（详情、播放、列表、搜索、公开 API 都 404/不出现）。
 *
 * 集合 = `status != 1` 的分类 ∪ 父分类 `status != 1` 的子分类（父分类禁用后子分类在导航里已整体消失，见
 * `TypeService::buildPublicTree()` 只取启用的顶级分类）。
 *
 * 偏离 v10（类别 3，v10 明显 bug）：v10 `mac_label_vod_detail()`（`application/common.php:5194-5212`）只加 `vod_status=1`，
 * 分类禁用只影响导航与分类列表（`Type.php:200`）。站长禁用分类的意图是下架整个分类，产品与作者确认按 404 处理，不做开关。
 *
 * 缓存在 `type` 域：分类的全部写操作都会 `bumpDomain('type')`，写后立即失效；Valkey 不可用时 `CacheKey::get()` 返回 null，直接查库。
 * 内容侧已缓存的详情、列表、搜索结果由 `TypeService` 在分类状态变化时 `bumpDomain()` 对应内容域与 `search` 域失效。
 */
final class TypeVisibilityService
{
    private const CACHE_TTL = 300;

    /**
     * 实例内备忘：一页上多个区块/多处读路径都会调本方法，按含 `type` 域版本号的缓存键记住结果，
     * 省掉重复的 Valkey 读；分类写操作 `bumpDomain('type')` 后键随版本号变化，下一次调用立即重算。
     *
     * @var array<string, array<int, int>>
     */
    private array $memo = [];

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    /**
     * @return array<int, int> 升序
     */
    public function disabledTypeIds(): array
    {
        $key = $this->cacheKey->make('type', '', 'disabled_ids');
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        /** @var array<int, int>|null $cached */
        $cached = $this->cacheKey->get($key);
        if (is_array($cached)) {
            return $this->memo[$key] = $cached;
        }

        /** @var array<int, array{id: int|string, pid: int|string, status: int|string}> $rows */
        $rows = Db::name('type')->field('id,pid,status')->select()->toArray();

        $disabled = [];
        foreach ($rows as $row) {
            if ((int) $row['status'] !== 1) {
                $disabled[(int) $row['id']] = true;
            }
        }

        $ids = array_keys($disabled);
        foreach ($rows as $row) {
            if (isset($disabled[(int) $row['pid']])) {
                $ids[] = (int) $row['id'];
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        $this->cacheKey->put($key, $ids, self::CACHE_TTL);

        return $this->memo[$key] = $ids;
    }

    /**
     * 给内容查询追加 `type_id NOT IN (生效禁用分类)`；集合为空时不加条件。
     *
     * @template T of BaseQuery
     * @param T $query
     * @return T
     */
    public function excludeDisabled(BaseQuery $query, string $column = 'type_id'): BaseQuery
    {
        $ids = $this->disabledTypeIds();
        if ($ids !== []) {
            $query->whereNotIn($column, $ids);
        }

        return $query;
    }

    /**
     * `Db::name($table)` 的动态表名场景：只有 vod/art/manga 有分类状态口径，其余表原样返回。
     *
     * @template T of BaseQuery
     * @param T $query
     * @return T
     */
    public function excludeDisabledFor(string $table, BaseQuery $query, string $column = 'type_id'): BaseQuery
    {
        return in_array($table, ['vod', 'art', 'manga'], true) ? $this->excludeDisabled($query, $column) : $query;
    }
}
