<?php

declare(strict_types=1);

namespace app\common\service\content;

/**
 * 批量操作的分块循环骨架：把目标 id 列表按固定大小切块，逐块调用调用方
 * 提供的闭包（每块闭包内部各自开自己的事务/加锁，块与块之间不是原子的），
 * 汇总 `updated`/`skipped_ids`（截断到 100 条）/`deletedRows`。
 *
 * 只做「切块 + 汇总」这一纯机械的循环骨架，不涉及任何业务规则（字段校验、
 * SQL 更新、权限判断等仍由调用方的闭包自行完成）——因此从 `VodService`
 * 与 `ArtService` 中抽出复用，不违反阶段 3A 计划做法第 0 条「批量分块循环
 * 与替换校验逻辑本身不做抽取」的决定（那条决定针对的是业务规则，不是这个
 * 纯机械的切块/汇总外壳）。
 */
final class BatchChunkRunner
{
    private const MAX_SKIPPED_IDS = 100;

    /**
     * @param array<int, int>       $ids
     * @param int<1, max>           $chunkSize
     * @param callable(array<int, int>): array{updated: int, skipped: array<int, int>, deletedRows: array<int, array<string, mixed>>} $chunkHandler
     *
     * @return array{updated: int, skippedIds: array<int, int>, deletedRows: array<int, array<string, mixed>>}
     */
    public function run(array $ids, int $chunkSize, callable $chunkHandler): array
    {
        $updated     = 0;
        $skippedIds  = [];
        $deletedRows = [];

        foreach (array_chunk($ids, $chunkSize) as $chunkIds) {
            $result = $chunkHandler($chunkIds);

            $updated += $result['updated'];
            foreach ($result['skipped'] as $id) {
                if (count($skippedIds) < self::MAX_SKIPPED_IDS) {
                    $skippedIds[] = $id;
                }
            }
            foreach ($result['deletedRows'] as $row) {
                $deletedRows[] = $row;
            }
        }

        return ['updated' => $updated, 'skippedIds' => $skippedIds, 'deletedRows' => $deletedRows];
    }
}
