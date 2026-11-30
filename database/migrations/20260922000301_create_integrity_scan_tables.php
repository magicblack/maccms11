<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 文件完整性异步比对任务表（阶段 18「安全巡检」计划任务包 18K-A「A3
 * 文件完整性」）：`POST /admin/safety/integrity/scan` 登记一行、投递队列
 * `integrity.scan`（{@see \app\common\job\Integrity\ScanJob}）异步执行，
 * `GET /admin/safety/integrity` 只读查询最近一次结果——与 12D
 * `db_backup_task`、12E `data_replace_task` 是同一种"登记 + 异步执行 +
 * 只读查询"状态机写法，不另起一套（`status` 语义同样是
 * 0=queued/1=running/2=done/3=failed）。
 *
 * `integrity_scan_result` 只记差异行（`modified`/`missing`/`extra`
 * 三类之一），哈希完全一致的文件不落任何行——同 12E
 * `data_replace_task_row` 只记原值快照、不记未命中行是同一个"只存有信息
 * 量的差异"的取舍，避免几千个文件里绝大多数"一致"的行白占存储。
 * `path` 是相对仓库根路径的字符串（如 `app/BaseController.php`），
 * `expected_sha256`/`actual_sha256` 是十六进制摘要，均非 secret，可安全
 * 落库/展示（阶段 18K-A 硬约束 3 管的是配置里的密钥明文，不管文件路径与
 * 哈希）。
 *
 * 不加外键（同仓库既有任务表风格）。
 */
final class CreateIntegrityScanTables extends Migrator
{
    public function change(): void
    {
        $this->table('integrity_scan', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '文件完整性异步扫描任务（状态机）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '任务 ID'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '任务状态 0=queued 1=running 2=done 3=failed'])
            ->addColumn('requested_by', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '发起扫描的管理员 ID -> admin.id（审计用途，软引用，不加外键）'])
            ->addColumn('manifest_generated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '本次比对所用清单（对象存储 integrity/manifest.json）的生成时间，扫描真正执行后才填，登记时未知'])
            ->addColumn('include_vendor', 'tinyinteger', ['signed' => true, 'null' => false, 'default' => 0, 'comment' => '本次比对的清单是否包含 vendor/（跟随清单自身记录的取值，不由触发请求指定）'])
            ->addColumn('manifest_file_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '清单里记录的文件总数'])
            ->addColumn('scanned_file_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '本次扫描实际在本地遍历到的文件总数'])
            ->addColumn('modified_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '哈希不一致的文件数'])
            ->addColumn('missing_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '清单有、本地文件不存在的数量'])
            ->addColumn('extra_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '本地存在、清单没有的数量'])
            ->addColumn('error_message', 'text', ['null' => true, 'default' => null, 'comment' => '失败原因'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '登记时间'])
            ->addColumn('started_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '开始处理时间'])
            ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '结束时间（成功或失败）'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->create();

        $this->table('integrity_scan_result', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '文件完整性扫描差异行（只记 modified/missing/extra，一致文件不落行）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '差异行 ID'])
            ->addColumn('scan_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '所属任务 -> integrity_scan.id'])
            ->addColumn('category', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '差异类别 0=modified（哈希不一致）1=missing（清单有本地无）2=extra（本地有清单无）'])
            ->addColumn('path', 'string', ['limit' => 500, 'null' => false, 'default' => '', 'comment' => '相对仓库根路径（如 app/BaseController.php），非 secret'])
            ->addColumn('expected_sha256', 'string', ['limit' => 64, 'null' => true, 'default' => null, 'comment' => '清单记录的哈希；category=extra 时为 NULL'])
            ->addColumn('actual_sha256', 'string', ['limit' => 64, 'null' => true, 'default' => null, 'comment' => '本地实测的哈希；category=missing 时为 NULL'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '写入时间'])
            ->addIndex(['scan_id'], ['name' => 'idx_scan'])
            ->addIndex(['scan_id', 'category'], ['name' => 'idx_scan_category'])
            ->create();
    }
}
