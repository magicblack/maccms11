<?php

declare(strict_types=1);

namespace app\common\service\content;

use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSyncService;
use app\common\util\CacheKey;
use think\facade\Db;

/**
 * 回收站放入/恢复的通用实现：按主表名 + id 列表操作 `recycled_at`，成功时
 * `bumpDomain($domain)`。抽取自 `VodService::recycle()`/`restore()`（阶段 3A
 * 「文章核心」计划做法第 0 节）；行为逐字保持不变。
 *
 * 阶段 5D-1「索引与同步管道」计划新增：`recycle()`/`restore()` 是全部 7
 * 个内容模块（`$table`/`$domain` 对这 7 个模块恒相等，见各 Service 调用点）
 * 共用的唯一入口，天然是比在 7 个 Service 里各自补一份同步调用更省事的
 * 统一切入点——成功（`$count>0`）后把调用方传入的 `$ids`（可能比真正被
 * 本次调用影响的行更宽，如包含已经在回收站里、`whereNull` 未命中的 id）
 * 原样交给 `MeiliSyncService::syncMany()`；同步内部按当前 DB 状态重新核算
 * 可见性，多同步几条未变化的行是幂等的（该方法 docblock 有说明）。
 */
final class RecycleBinService
{
    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly MeiliSyncService $meiliSyncService,
    ) {
    }

    /**
     * @param array<int, int> $ids
     */
    public function recycle(string $table, array $ids, string $domain): int
    {
        $now = date('Y-m-d H:i:s');

        $count = Db::name($table)->whereIn('id', $ids)->whereNull('recycled_at')
            ->update(['recycled_at' => $now]);

        if ($count > 0) {
            $this->cacheKey->bumpDomain($domain);
            $this->syncMeili($table, $ids);
        }

        return $count;
    }

    /**
     * @param array<int, int> $ids
     */
    public function restore(string $table, array $ids, string $domain): int
    {
        $count = Db::name($table)->whereIn('id', $ids)->whereNotNull('recycled_at')
            ->update(['recycled_at' => null]);

        if ($count > 0) {
            $this->cacheKey->bumpDomain($domain);
            $this->syncMeili($table, $ids);
        }

        return $count;
    }

    /**
     * @param array<int, int> $ids
     */
    private function syncMeili(string $table, array $ids): void
    {
        $mid = MeiliMid::midForTable($table);
        if ($mid !== null) {
            $this->meiliSyncService->syncMany($mid, $ids);
        }
    }
}
