<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 11「会员变现」任务包 11A「积分体系与流水台账」。
 *
 * `points_log` 表在阶段 0（迁移 `20260910000009`）已按 v10 `mac_plog`
 * 结构建好（`user_id`/`peer_uid`/`type`/`points`/`remarks`/`created_at`），
 * 但业务代码从未引用过（`grep -rl points_log app` 阶段 0 之后仍是零命中）。
 * 11A 把它升级为 `PointsLedgerService` 的落地表，补四列：
 *
 * - `biz_type`：业务类型注册表键（见
 *   `app\common\service\points\PointsBizTypeRegistry`），字符串而非复用既有
 *   `type` tinyint——后者的注释是"沿用 v10 plog_type 取值"，`V10Migrate`
 *   命令从未消费过 `points_log`/`plog_type`（`grep` 零命中），但既然
 *   已有注释锚定"v10 语义"，就不重新定义它的取值去装 v11 的注册表键，
 *   避免未来真的接入 v10 历史数据导入时两套语义打架；`type` 列保留原样
 *   （新插入行沿用其默认值 1，不消费也不破坏）。
 * - `biz_id`：业务标识（人工调账存管理员 id，其余业务类型未来存
 *   mid/rid 或订单号，均为字符串）。
 * - `idempotency_key`：幂等键，`{biz_type}:{uid}:{调用方去重串}` 拼接后
 *   写入，唯一索引兜底并发重复写入。允许为 NULL（MySQL 唯一索引下多个
 *   NULL 互不冲突）——`PointsLedgerService::record()` 永远会填一个非空
 *   值，为 NULL 只是给列结构留的兼容余量，不代表业务上真的会出现空值行。
 * - `balance_after`：本次变动后的 `user.points` 快照，与台账其余变动
 *   累加值必须能对上账（验收标准 9）。
 *
 * 可逆：`change()` 单方法，think-migration 自动生成反向 dropColumn/
 * dropIndex。幂等：走 phinx 迁移台账，同一版本号只执行一次。
 */
final class AddLedgerColumnsToPointsLog extends Migrator
{
    public function change(): void
    {
        $this->table('points_log')
            ->addColumn('biz_type', 'string', ['limit' => 50, 'null' => false, 'default' => '', 'after' => 'points', 'comment' => '业务类型，PointsBizTypeRegistry 白名单键'])
            ->addColumn('biz_id', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'after' => 'biz_type', 'comment' => '业务标识：人工调账存操作管理员 id，其余业务类型存 mid/rid 或订单号'])
            ->addColumn('idempotency_key', 'string', ['limit' => 191, 'null' => true, 'default' => null, 'after' => 'biz_id', 'comment' => '幂等键 {biz_type}:{uid}:{调用方去重串}，唯一索引'])
            ->addColumn('balance_after', 'integer', ['null' => false, 'default' => 0, 'after' => 'remarks', 'comment' => '本次变动后 user.points 快照'])
            ->addIndex(['idempotency_key'], ['name' => 'uk_idempotency_key', 'unique' => true])
            ->addIndex(['biz_type', 'created_at'], ['name' => 'idx_biz_type_time'])
            ->update();
    }
}
