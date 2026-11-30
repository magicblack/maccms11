<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 内容按筛选批量任务表：
 * `POST /admin/{vods,arts,mangas,websites}/batch` 的 filter 模式登记一行，队列 `content.batch` 分片执行。
 *
 * 状态 0=queued 1=running 2=done 3=failed。`request` 存原请求体（执行时重新校验）；`cursor_id` 是已处理到的最大 id，
 * 每处理完一块（1000 行）提交后推进，重投时从它之后继续。
 */
final class CreateContentBatchTaskTable extends Migrator
{
    public function change(): void
    {
        $this->table('content_batch_task', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '内容按筛选批量任务（issue 796）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '任务 ID'])
            ->addColumn('resource', 'string', ['limit' => 16, 'null' => false, 'comment' => 'vod/art/manga/website'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '0=queued 1=running 2=done 3=failed'])
            ->addColumn('request', 'json', ['null' => false, 'comment' => '原请求体（filter + 操作），执行时重新校验'])
            ->addColumn('matched', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '提交时命中行数'])
            ->addColumn('processed', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '已处理行数'])
            ->addColumn('updated', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '实际改动行数'])
            ->addColumn('cursor_id', 'biginteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '已处理到的最大内容 id'])
            ->addColumn('error_message', 'string', ['limit' => 500, 'null' => true, 'default' => null, 'comment' => '失败原因'])
            ->addColumn('created_by', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '提交的管理员 id'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null])
            ->addIndex(['resource', 'status'], ['name' => 'idx_resource_status'])
            ->create();
    }
}
