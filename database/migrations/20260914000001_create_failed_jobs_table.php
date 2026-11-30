<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * think-queue 3.0.12 `database` 失败驱动所需的表（阶段 8「采集与数据交换」
 * 计划 8A，v11 取舍 3：`config/queue.php` 的 `failed.type` 由 `none` 改为
 * `database`）。列名与类型对齐 vendor 自带的
 * `vendor/topthink/think-queue/src/queue/command/stubs/failed_jobs.stub`
 * （`think\queue\failed\Database::log()` 直接 `insertGetId(compact('connection',
 * 'queue', 'payload', 'exception', 'fail_time'))`，字段名不可改）：
 * `connection`/`queue` 为 text，`payload`/`exception` 为 longtext（think-migration
 * 的 `text` 类型按 `limit` 换算 MySQL 实际类型，`limit=2147483647` 即
 * `Phinx\Db\Adapter\MysqlAdapter::TEXT_LONG`，对应 `LONGTEXT`——与
 * `Column::longText()` 生成的列类型一致）；`fail_time` 本仓库统一按
 * `datetime` 存（不用 `timestamp` 的 `DEFAULT CURRENT_TIMESTAMP`，与全仓库
 * 其余表的时间列写法一致），反正 `Database::log()` 每次都会显式传
 * `fail_time` 的值，不依赖数据库端默认值。
 */
final class CreateFailedJobsTable extends Migrator
{
    public function change(): void
    {
        $this->table('failed_jobs', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'think-queue 失败任务持久化（database 失败驱动）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '失败记录 ID'])
            ->addColumn('connection', 'text', ['null' => false, 'comment' => '队列连接名（config/queue.php 的 connections key）'])
            ->addColumn('queue', 'text', ['null' => false, 'comment' => '队列名称'])
            ->addColumn('payload', 'text', ['limit' => 2147483647, 'null' => false, 'comment' => '失败任务的原始 payload（JSON 序列化）'])
            ->addColumn('exception', 'text', ['limit' => 2147483647, 'null' => false, 'comment' => '异常堆栈文本'])
            ->addColumn('fail_time', 'datetime', ['null' => false, 'comment' => '失败时间'])
            ->addIndex(['fail_time'], ['name' => 'idx_fail_time'])
            ->create();
    }
}
