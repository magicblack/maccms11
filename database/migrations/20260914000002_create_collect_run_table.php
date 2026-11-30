<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 采集运行记录（阶段 8「采集与数据交换」计划 8A，v11 取舍 2）：每次点击
 * "开始采集"落一行；每个 Job 只处理一页，处理完更新 `current_page` 与三项
 * 计数，断点续采 = 从 `current_page` 重新投递——断点状态落库而不是本地文件
 * /带 TTL 的缓存（无状态铁律）。
 *
 * `status` 用 tinyint 而不是 MySQL `enum`（与全仓库其余状态列同一风格，
 * `collect`/`ext_sync_job` 等表皆如此），取值 0=queued 1=running 2=done
 * 3=failed 4=cancelled。
 *
 * 索引：
 * - `idx_collect_created`：覆盖"某资源站的运行历史列表，按时间倒序"
 *   （8B 的运行列表接口）。
 * - `idx_status`：覆盖"扫描仍在 running/queued 的记录"（8B 取消/续采、
 *   worker 重启后的自愈扫描）。
 */
final class CreateCollectRunTable extends Migrator
{
    public function change(): void
    {
        $this->table('collect_run', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '采集运行记录（断点续采、失败重试的状态载体）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '运行记录 ID'])
            ->addColumn('collect_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '资源站 ID -> collect.id'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '运行状态 0=queued 1=running 2=done 3=failed 4=cancelled'])
            ->addColumn('param', 'json', ['null' => true, 'default' => null, 'comment' => '本次运行发起时的参数快照（页码范围/t/pg 等）'])
            ->addColumn('current_page', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当前处理到的页码，断点续采据此从下一页重新投递'])
            ->addColumn('total_pages', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '总页数，取自资源站接口首页响应'])
            ->addColumn('success_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '成功入库条目数'])
            ->addColumn('skipped_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '跳过条目数（未绑定分类/命中过滤词/opt 策略不新增或不更新）'])
            ->addColumn('failed_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '失败条目数'])
            ->addColumn('last_error', 'text', ['null' => true, 'default' => null, 'comment' => '最近一次失败的错误信息（含网络错误分类，见 app\\common\\service\\http\\NetworkErrorKind）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '发起时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->addIndex(['collect_id', 'created_at'], ['name' => 'idx_collect_created'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->create();
    }
}
