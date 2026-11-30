<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `mpt`（会员付费点播）插件（阶段 18「插件体系」计划任务包 18D）。
 *
 * 承载**规则维度**的解锁记录——`(user_id, scope_type, scope_id)` 唯一
 * 索引：一个用户对同一个分类/专题范围只会有一行记录，解锁一次即对该
 * 范围下全部内容的播放与下载两个维度永久生效。单片解锁（阶段 11C）
 * 继续读写 `content_unlock`，本表不复制、不重叠。
 *
 * **独立审核 P1-1 返工：唯一索引锚定范围而不是规则 ID**——第一版是
 * `(user_id, rule_id)`，实测坐实站长删除规则再在同一范围内重建新规则后，
 * 已经真实付费的用户被要求二次付费（老记录的 `rule_id` 指向一条已经
 * 不存在的规则，`findApplicableRule()` 返回的新规则 ID 与老记录对不上）。
 * `(scope_type, scope_id)` 才是稳定不变的业务身份（规则改范围要新建，
 * 见 `MptRuleService::updateRule()` 文档），改锚这两列之后，规则删除
 * 重建不影响已解锁用户的判定结果。`rule_id` 列保留，但只是"当次解锁时
 * 命中的是哪条规则"的审计快照，不参与唯一性判定，规则被删除/替换后也
 * 不回填更新，因此改为可空（`null`＝当次落库时的规则后续已被删除，
 * 理论上不会发生在刚创建的行上，只是为了避免外键式的强绑定语义）。
 *
 * 唯一索引兜底幂等：并发下重复解锁请求即便都通过了"是否已解锁"的查询
 * （竞态窗口），第二个 `insert` 会撞上 `uk_user_scope` 抛
 * `DuplicateException`，由 `app\common\service\plugin\mpt\MptRuleService::unlock()`
 * 捕获后按"已解锁"正常返回，不重复扣分（`PointsLedgerService::record()`
 * 自身按幂等键 `mpt_scope:<scope_type>:<scope_id>` 的幂等也是第二层
 * 保险，与 `ContentUnlockService::unlock()` 同一防线设计，见该类文档）。
 *
 * 版本号 `20260922000402`——阶段 18「18B–18E 派单前的范围裁定」为 18D
 * 分配的号段。本迁移在合并进 main 之前经历过一次返工改列，未曾在任何
 * 共享环境运行过，因此直接改写这份迁移本身而不是另加一份迁移。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreatePluginMptUnlockTable extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_mpt_unlock', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'mpt 插件：规则维度解锁记录'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '记录 ID'])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '会员 ID -> user.id'])
            ->addColumn('scope_type', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => '解锁范围 type=分类 topic=专题，唯一性锚点'])
            ->addColumn('scope_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '范围目标 ID，随 scope_type 解释为 type.id 或 topic.id，唯一性锚点'])
            ->addColumn('rule_id', 'biginteger', ['signed' => false, 'null' => true, 'comment' => '当次解锁命中的规则 ID 快照 -> plugin_mpt_rule.id，仅供审计，不参与唯一性判定，规则被删除/替换后不回填'])
            ->addColumn('points', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '实付积分快照'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addIndex(['user_id', 'scope_type', 'scope_id'], ['name' => 'uk_user_scope', 'unique' => true])
            ->create();
    }
}
