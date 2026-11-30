<?php

declare(strict_types=1);

namespace app\common\service\contentbatch;

/**
 * 支持「按筛选批量」后台任务的内容服务：影片 / 文章 / 漫画 / 网址。
 */
interface FilterBatchable
{
    /**
     * 同步校验 filter 模式的请求体（非法照旧抛 422），返回此刻命中的行数；不写任何数据。
     *
     * @param array<string, mixed> $data
     */
    public function prepareFilterBatch(array $data): int;

    /**
     * 处理 `id > $afterId` 的命中行，最多 `$maxChunks` 块（每块 1000 行）。
     *
     * @param array<string, mixed> $data
     *
     * @return array{cursor: int, processed: int, updated: int, done: bool}
     */
    public function runFilterBatchSlice(array $data, int $afterId, int $maxChunks): array;
}
