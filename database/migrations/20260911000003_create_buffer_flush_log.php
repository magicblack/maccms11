<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 异步批量写入缓冲的刷写台账（2026-09-11 计划「异步批量写入」/「阶段 2D：
 * 前台接口与计数」2D1）：每个刷写事务块提交时同时插入一行，`(batch_id,
 * chunk_no)` 联合主键保证重放时天然幂等（`INSERT` 撞主键即说明这一块已经
 * 处理过，跳过不重复累加）。
 *
 * 索引（独立审核第三轮 P2-1）：
 * - `idx_name_cleaned(name, cleaned_at)`：覆盖 `BufferFlushService::
 *   recoverUncleaned()` 的 `WHERE name = ? AND cleaned_at IS NULL`，每次
 *   `flush()` 拿到锁之后都会跑一次这条查询。
 * - `idx_cleaned(cleaned_at)`：覆盖 `cleanupOldLog()` 的
 *   `WHERE cleaned_at IS NOT NULL AND cleaned_at < ?`（对 `cleaned_at` 建
 *   索引后，`<` 范围扫描天然从非 NULL 值开始，同时满足这两个条件）。
 *   `cleanupOldLog()` 另一条按 `created_at` 统计卡住行数的查询继续复用
 *   `idx_created`——两条清理相关的查询字段不同（一条按何时清理完成筛选、
 *   一条按何时写入筛选），保留各自对应的索引，不合并成一个复合索引，
 *   避免其中一条退化成只能走索引前缀、失去范围扫描效率。
 *
 * 独立审核复核（新 P1-A）：原本崩溃恢复靠 Valkey 里一个带 TTL 的
 * `pending_cleanup` 清单 key（`manifest_sha1` 列只是核对这份清单有没有被
 * 覆盖）——但 TTL 到期与「已经正常 HDEL 完成」在 `$redis->get() === false`
 * 这一个判断上完全无法区分：进程崩溃后超过 1 小时没有人再调用一次
 * `flush()`，清单自然过期，下一轮会把它当成「已清理」直接跳过 HDEL，已经
 * 落库的 member 却仍然原样留在 flushing 哈希里，被当成全新增量重新计入，
 * 静默重复计数（复现脚本 `scratchpad/recheck-2d1/ttl_repro.php`）。
 *
 * 修法：删掉 `manifest_sha1` 列与整套 Valkey 清单机制，真相只放在 MySQL
 * 里——本行新增 `members`（这个 chunk 提交时的 member 列表，JSON）与
 * `cleaned_at`（HDEL 完成后标记，NULL 表示"业务数据已落库、但对应的
 * Valkey 清理还没做完/没做"）。崩溃恢复不再依赖任何有 TTL 的中间状态，
 * 直接查 `cleaned_at IS NULL` 的行按 `members` 精确重放 HDEL，MySQL 行
 * 只要没被清理任务删掉就永远不会"自然过期消失"。详见
 * `BufferFlushService` 类顶部的崩溃点推演。本迁移尚未合并进 main，直接
 * 改这个文件而不是另开一个 `ALTER` 迁移。
 */
final class CreateBufferFlushLog extends Migrator
{
    public function change(): void
    {
        $this->table('buffer_flush_log', ['id' => false, 'primary_key' => ['batch_id', 'chunk_no'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '异步批量写入缓冲的刷写台账（精确一次去重）'])
            ->addColumn('batch_id', 'string', ['limit' => 40, 'null' => false, 'comment' => '本次刷写批次号（UUIDv7 或 时间戳-随机串）'])
            ->addColumn('chunk_no', 'integer', ['signed' => false, 'null' => false, 'comment' => '批次内的分块序号，从 0 起'])
            ->addColumn('name', 'string', ['limit' => 40, 'null' => false, 'comment' => '缓冲名（config/buffer.php 注册表里的 name）'])
            ->addColumn('rows', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '该分块写入的行数'])
            ->addColumn('members', 'json', ['null' => true, 'default' => null, 'comment' => '该 chunk 提交时的 member 列表（JSON 数组），崩溃恢复时按此精确重放 HDEL；独立审核第三轮 P3-1：ConfigService 的 buffer.chunk 字段已加 max=5000 上限校验（见该字段定义处说明），这里的行数不会超过 5000'])
            ->addColumn('cleaned_at', 'datetime', ['null' => true, 'default' => null, 'comment' => 'HDEL 完成后的标记时间；NULL 表示业务数据已提交但对应的 Valkey 清理还未做完，恢复时据此判断要不要重放 HDEL'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '写入时间'])
            ->addIndex(['created_at'], ['name' => 'idx_created'])
            ->addIndex(['name', 'cleaned_at'], ['name' => 'idx_name_cleaned'])
            ->addIndex(['cleaned_at'], ['name' => 'idx_cleaned'])
            ->create();
    }
}
