<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 附件台账工具（verify/init/scan）异步任务表（阶段 18T「图片本地化与
 * 附件台账工具」计划 §2）：三个工具共用同一套「预览 -> 执行」两段式状态机
 * （照 18K-B 扫描/清洗的写法，`type` 区分具体是哪个工具，不各开一套表——
 * 三者的生命周期与"预览产出指纹、执行带回指纹校验"完全同构）。
 *
 * - `verify`（核对台账）：预览逐条检查台账里的对象是否仍存在于存储，
 *   `annex_tool_task_row` 记下失效的台账行（`annex_id` 非空）；执行阶段
 *   对每一行再确认一次仍失效才删除对应 `annex` 行，不动存储对象。
 * - `init`（台账重建）：预览扫描内容表的封面/正文字段，找出引用了本站
 *   存储但台账里没有的对象（`annex_id` 为空，只有 `disk`/`path`）；执行
 *   阶段确认对象确实存在于存储后才补登 `annex` 行。
 * - `scan`（扫存储）：预览分页列举存储上传前缀下的对象，找出台账里没有
 *   的（`annex_id` 为空）；执行阶段同样是补登 `annex` 行，与 `init` 共用
 *   同一个执行逻辑，区别只在预览阶段候选行的来源。
 *
 * `annex_tool_task` 是预览任务；`annex_tool_execution` 是执行任务——与
 * 18K-B `malware_scan`/`malware_clean_task` 是同一种"预览一张表、执行
 * 另一张表，用 scan_id/task_id + 指纹绑定"结构。执行不落逐行明细表
 * （不设 `annex_tool_execution_row`）：本包的执行只是"删除一行台账"或
 * "补登一行台账"，都不改动存储对象本身、也不改动内容表，没有"原值"
 * 需要回溯，`annex_tool_execution` 上的 `processed_count`/
 * `skipped_count` 两个聚合计数已经足够描述结局，不需要像挂马清洗那样
 * 逐行落 `old_value` 快照。
 *
 * 不加外键（同仓库既有任务表风格）。
 */
final class CreateAnnexTaskTables extends Migrator
{
    public function change(): void
    {
        $this->table('annex_tool_task', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '附件台账工具预览任务（verify/init/scan 共用状态机）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '任务 ID'])
            ->addColumn('type', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => 'verify=核对台账 init=台账重建 scan=扫存储'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '任务状态 0=queued 1=running 2=done 3=failed'])
            ->addColumn('candidate_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '预览产出的候选行总数（verify=失效台账行数 init/scan=待补登对象数）'])
            ->addColumn('truncated', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '1=候选行数达到单次任务上限，结果可能不全（仅 scan 会用到，见 AnnexToolService 类文档）'])
            ->addColumn('confirm_fingerprint', 'char', ['limit' => 64, 'null' => true, 'default' => null, 'comment' => '本次预览结果集的确认指纹（sha256 十六进制），done 状态下必填，供执行接口校验'])
            ->addColumn('requested_by', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '发起预览的管理员 ID -> admin.id（软引用）'])
            ->addColumn('error_message', 'text', ['null' => true, 'default' => null, 'comment' => '失败原因'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '登记时间'])
            ->addColumn('started_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '开始处理时间'])
            ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '结束时间（成功或失败）'])
            ->addIndex(['type', 'status'], ['name' => 'idx_type_status'])
            ->create();

        $this->table('annex_tool_task_row', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '附件台账工具预览候选行'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '候选行 ID'])
            ->addColumn('task_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '所属预览任务 -> annex_tool_task.id'])
            ->addColumn('annex_id', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => 'verify 专用：待删除的既有台账行 -> annex.id；init/scan 为 NULL（尚未登记）'])
            ->addColumn('disk', 'string', ['limit' => 20, 'null' => false, 'default' => '', 'comment' => '存储盘'])
            ->addColumn('path', 'string', ['limit' => 512, 'null' => false, 'default' => '', 'comment' => '对象键'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '写入时间'])
            ->addIndex(['task_id'], ['name' => 'idx_task'])
            ->create();

        $this->table('annex_tool_execution', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '附件台账工具执行任务（依据预览任务 id + 确认指纹）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '执行任务 ID'])
            ->addColumn('type', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => '冗余自 annex_tool_task.type，便于不联表直接查看'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '任务状态 0=queued 1=running 2=done 3=failed'])
            ->addColumn('task_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '依据的预览任务 -> annex_tool_task.id'])
            ->addColumn('confirm_fingerprint', 'char', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '提交时校验通过的确认指纹，留痕供审计'])
            ->addColumn('total_candidate_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '提交时该次预览的候选行总数'])
            ->addColumn('processed_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '实际发生动作的行数（verify=删除的台账行数 init/scan=补登的台账行数），分块提交后立即累加'])
            ->addColumn('skipped_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '预览到执行之间状态已变化、安全跳过未处理的行数（verify=对象已补回 init/scan=对象已不存在或台账已存在同路径）'])
            ->addColumn('error_message', 'text', ['null' => true, 'default' => null, 'comment' => '失败原因'])
            ->addColumn('created_by', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '发起该执行的管理员 ID -> admin.id（软引用）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '登记时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->addColumn('started_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '开始处理时间'])
            ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '结束时间（成功或失败）'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->addIndex(['task_id'], ['name' => 'idx_task'])
            ->create();
    }
}
