<?php

declare(strict_types=1);

namespace app\common\buffer;

/**
 * 每个累加计数接入方实现一个 Flusher（2026-09-11 计划「阶段 2D」2D1「组件」）。
 * 公共刷写流程（拿锁、RENAME、HSCAN、分块、写 buffer_flush_log）统一在
 * `BufferFlushService` 里实现一次；Flusher 只管「一个 chunk 的 member => 字段
 * 增量」如何 upsert 进业务表，且 `driver=sync` 时 `CounterBuffer::incr()`
 * 直接调用同一个方法（用 1 行的 chunk），两条路径共用同一段 SQL 构造。
 */
interface FlusherInterface
{
    /**
     * 缓冲名，必须与 config/buffer.php 里登记的键一致。
     */
    public function name(): string;

    /**
     * @param array<string, array<string, int>> $rows member => [field => 增量,...]，
     *        member 已按字符串排序，调用方保证同一 member 只出现一次；
     *        字段只包含该 member 在这个 chunk 里实际有增量的那些（缺失字段
     *        视为本次没有变化，不代表业务表里该字段是 0）。
     */
    public function upsertChunk(array $rows): void;
}
