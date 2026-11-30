<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 数据库备份／还原任务表（阶段 12「后台管理全集」计划任务包 12D「数据库
 * 管理」，v11 取舍 2/3/4）：备份与还原共用同一张状态机表，`type` 区分
 * 两种任务——还原是一种特殊任务，本身不产生新的备份文件，但会先自动
 * 触发一次"预备份"（记录在 `pre_backup_id`，指向本表另一行 `type=backup`
 * 的记录）。
 *
 * 备份产物不落节点本地磁盘（无状态铁律），`object_key`/`size_bytes`/
 * `checksum` 描述的是对象存储（RustFS，经既有 `Filesystem::disk('s3')`）
 * 里的文件，`runtime/` 只作流式中转、任务结束即删（见
 * `app\common\job\Db\BackupJob`/`RestoreJob`）。
 *
 * `checksum` 是 sha256 十六进制（64 字符）：还原请求必须带上目标备份的
 * 校验和，服务端比对不一致即拒绝 422（`db_restore_checksum_mismatch`），
 * 这是还原这个破坏性操作的二次确认手段。
 *
 * 状态机（`status`）：0=queued（已登记，等待队列消费）
 * 1=running（worker 正在处理）2=done（成功）3=failed（失败，见
 * `error_message`）。`BackupJob`/`RestoreJob` 出队时先做条件更新
 * `WHERE id=? AND status=0`（幂等，仿 `CollectRunService::completePage()`
 * 的裁定），未生效即跳过，避免 think-queue at-least-once 语义下同一任务
 * 被重复执行。
 *
 * 不加外键（与全仓库既有风格一致）。`source_backup_id`/`pre_backup_id`
 * 均软引用本表自身 `id`。
 */
final class CreateDbBackupTaskTable extends Migrator
{
    public function change(): void
    {
        $this->table('db_backup_task', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '数据库备份／还原任务（状态机 + 对象存储位置 + 校验和）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '任务 ID'])
            ->addColumn('type', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '任务类型 0=backup 1=restore'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '任务状态 0=queued 1=running 2=done 3=failed'])
            ->addColumn('source_backup_id', 'biginteger', ['signed' => false, 'null' => true, 'default' => null, 'comment' => 'type=restore 时，被还原的目标备份任务 id -> db_backup_task.id'])
            ->addColumn('pre_backup_id', 'biginteger', ['signed' => false, 'null' => true, 'default' => null, 'comment' => 'type=restore 时，还原前自动生成的预备份任务 id -> db_backup_task.id'])
            ->addColumn('object_key', 'string', ['limit' => 255, 'null' => true, 'default' => null, 'comment' => '对象存储内的备份文件 key（type=backup 且 status=done 才有值）'])
            ->addColumn('size_bytes', 'biginteger', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '备份文件大小（字节）'])
            ->addColumn('checksum', 'string', ['limit' => 64, 'null' => true, 'default' => null, 'comment' => '备份文件 sha256 校验和（十六进制小写 64 字符）'])
            ->addColumn('table_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '备份/还原涉及的表数量'])
            ->addColumn('row_count', 'biginteger', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '备份/还原涉及的行数'])
            ->addColumn('error_message', 'text', ['null' => true, 'default' => null, 'comment' => '失败原因（含网络错误分类文案，见 app\\common\\service\\http\\NetworkErrorKind）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '登记时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->addColumn('started_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '开始处理时间'])
            ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '结束时间（成功或失败）'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->addIndex(['type', 'created_at'], ['name' => 'idx_type_created'])
            ->create();
    }
}
