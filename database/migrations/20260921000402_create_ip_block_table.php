<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * IP 封禁记录（阶段 17「监控与安全」计划任务包 17D，取舍 5/6）。
 *
 * **取舍 6 落地**：本表是「可查的事件记录」一半——封禁状态本身的活跃/
 * 生效判断走 Valkey（`security:ip_block:<id>` 带 TTL + `security:
 * ip_block:active_ids` 索引集合，见 `app\common\service\security\
 * IpBlockService`），本表是持久记录，即使 Valkey 被整体 flush（验收标准
 * 7）本表数据也不受影响，可供事后审计查询「谁、什么时候、因为什么、
 * 封了哪个 IP、谁解封的」。
 *
 * **解封是软删除**（`revoked_at`/`revoked_by`），不是物理删除
 * `DELETE /admin/ip-blocks/:id`——同 `admin_audit`「能被删掉的记录等于
 * 没有记录」的精神：如果解封直接删行，事后无法证明"这个 IP 曾经被封禁
 * 过、什么时候解封的"。`revoked_at IS NULL AND expires_at > NOW()` 即为
 * 当前生效（供 `GET /admin/ip-blocks?active=1` 与 `IpBlockService` 的
 * Valkey 故障降级兜底判断复用同一口径）。
 *
 * `source`：`auto`（`AnomalyDetector` 自动创建）/`manual`（后台管理员
 * 手动创建，`POST /admin/ip-blocks`）。`created_by`：`manual` 时是操作
 * 管理员用户名快照，`auto` 时固定 `'system'`（同 `admin_audit` 系统操作
 * 快照口径，见 `AdminAuditPruneService` 类文档）。
 *
 * `ip_or_cidr` 支持单地址与 CIDR 网段（如 `1.2.3.0/24`），复用
 * `app\common\util\ClientIp` 既有的 CIDR 匹配实现（不重复造一份），
 * 见 `IpBlockService::isBlocked()`。不加唯一索引——同一 IP 允许存在
 * 多条历史记录（多次被封/解封），当前生效判断靠 `revoked_at`/
 * `expires_at`，不靠“同一值只能一行”。
 *
 * 不加外键（同仓库既有日志/记录表风格）。
 */
final class CreateIpBlockTable extends Migrator
{
    public function change(): void
    {
        $this->table('ip_block', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'IP 封禁记录（阶段17D）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '封禁行 ID'])
            ->addColumn('ip_or_cidr', 'string', ['limit' => 64, 'null' => false, 'comment' => '被封禁的 IP 或 CIDR 网段'])
            ->addColumn('reason', 'string', ['limit' => 255, 'null' => false, 'comment' => '封禁原因（可读文案，供申诉与复核，取舍 5）'])
            ->addColumn('source', 'string', ['limit' => 10, 'null' => false, 'comment' => 'auto/manual'])
            ->addColumn('created_by', 'string', ['limit' => 60, 'null' => false, 'default' => 'system', 'comment' => 'manual 时为管理员用户名快照，auto 时固定 system'])
            ->addColumn('expires_at', 'datetime', ['null' => false, 'comment' => '过期时间'])
            ->addColumn('revoked_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '解封时间，NULL 表示未被主动解封'])
            ->addColumn('revoked_by', 'string', ['limit' => 60, 'null' => true, 'default' => null, 'comment' => '解封操作的管理员用户名快照'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'comment' => '封禁行创建时间'])
            ->addIndex(['ip_or_cidr'], ['name' => 'idx_ip_or_cidr'])
            ->addIndex(['expires_at'], ['name' => 'idx_expires_at'])
            ->addIndex(['created_at'], ['name' => 'idx_created_at'])
            ->create();
    }
}
