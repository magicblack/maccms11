<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * `mpt`（会员付费点播）插件（阶段 18「插件体系」计划任务包 18D）。
 *
 * 阶段 11C 的 `ContentUnlockService` 已完整实现"按单个内容付费解锁"
 * （价格来源是内容表自己的价格列，只能一片一片定价）。本表补的是 11C
 * 覆盖不到的粒度——按分类（`type_id`）或专题（`topic_id`）**批量定价**：
 * 一条规则命中一整个分类/专题下的全部影片，解锁一次即对该分类/专题下
 * 全部内容生效（解锁记录见 `plugin_mpt_unlock`，只认 `rule_id`，不逐片
 * 记录）。
 *
 * `scope_type`+`scope_id` 唯一索引：同一个分类/专题只允许存在一条规则，
 * 避免出现"同一个分类挂两条不同价格的规则"这种无法确定性判定的歧义。
 *
 * 版本号 `20260922000401`——阶段 18「18B–18E 派单前的范围裁定」为 18D
 * 分配的号段，只需要在本插件自己的迁移目录内唯一（`PluginMigrationRunner`
 * 每个插件一张独立版本表），不需要与核心 `database/migrations` 或其它
 * 插件的版本号协调。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreatePluginMptRuleTable extends Migrator
{
    public function change(): void
    {
        $this->table('plugin_mpt_rule', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'mpt 插件：按分类/专题批量定价规则'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '规则 ID'])
            ->addColumn('scope_type', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => '规则范围 type=分类 topic=专题'])
            ->addColumn('scope_id', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '范围目标 ID，随 scope_type 解释为 type.id 或 topic.id'])
            ->addColumn('points', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '解锁该范围一次性所需积分'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=禁用 1=启用'])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('updated_at', 'datetime', ['null' => false])
            ->addIndex(['scope_type', 'scope_id'], ['name' => 'uk_scope', 'unique' => true])
            ->create();
    }
}
