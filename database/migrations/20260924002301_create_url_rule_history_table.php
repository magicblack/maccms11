<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 19「伪静态路由引擎」设计批次四（ §7.2，验收方决定第 2 条）：`url_rule` 页型模板
 * 的历史版本表，供旧链接 301 反解使用。
 *
 * **不设保留期，永久保留**（验收方决定第 2 条原文："不设保留期。……历史
 * 版本永久保留（体量极小）"）：与 `path.*` 页型模板键（12 个）一一对应的
 * 变更才会写一行——站长很少改这类配置，体量远小于访问日志/审计日志这类
 * 高频写入表，不需要 `--days` 清理命令。
 *
 * **每次变更追加一行，不覆盖**（§7.2 最后一条）：`ConfigService::update()`
 * 在写入新值的同一个事务里，把**变更前**的模板字符串连同变更时间写入本表，
 * 使同一个页型可能累积多条历史记录（对应"连续改两次规则，两次的旧地址都
 * 应该能被反解"这条验收要求）。反解时按 `replaced_at`/`id` 从新到旧遍历
 * 全部历史行，见 `app\common\service\UrlRuleService::resolveOldLink()`。
 */
final class CreateUrlRuleHistoryTable extends Migrator
{
    public function up(): void
    {
        $this->table('url_rule_history', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'url_rule 页型模板的历史版本（旧链接 301 反解用，永久保留）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '历史记录 ID'])
            ->addColumn('type', 'string', ['limit' => 32, 'null' => false, 'comment' => '页型（url_rule.<type> 的 <type>，如 vod/art/type/play…）'])
            ->addColumn('old_template', 'string', ['limit' => 255, 'null' => false, 'comment' => '变更前的模板字符串'])
            ->addColumn('replaced_at', 'datetime', ['null' => false, 'comment' => '该模板被替换（即本次配置保存）的时间'])
            ->addIndex(['type', 'replaced_at'], ['name' => 'idx_type_replaced_at'])
            ->addIndex(['replaced_at'], ['name' => 'idx_replaced_at'])
            ->create();
    }

    public function down(): void
    {
        $this->table('url_rule_history')->drop()->save();
    }
}
