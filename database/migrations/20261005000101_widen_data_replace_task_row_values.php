<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use think\migration\Migrator;

/**
 * ：数据替换字段范围恢复到 v10（vod/art/manga 的正文等长文本列、`vod_play_url.url` 等）。
 *
 * `data_replace_task_row.old_value`/`current_value` 原为 `text`（64KB），12E 时白名单只有 URL/图片类短字段，够用。
 * 现在可以替换 `vod.content`/`art.content` 这类 `mediumtext` 列（16MB），原值快照必须同宽，否则 MySQL 严格模式下
 * 写快照会报 `Data too long`，整块回滚。改为 `mediumtext`。
 *
 * 用 `up()`/`down()` 而非 `change()`：`changeColumn` 不能被 phinx 自动逆向，同
 * `20260918000101_add_card_password_hash_and_content_unlock.php` 的既定写法。幂等：重复执行同一目标类型是 no-op。
 * `down()` 改回 `text`：若已存在超过 64KB 的快照，MySQL 严格模式会拒绝，需先清理历史任务行，见回滚说明。
 */
final class WidenDataReplaceTaskRowValues extends Migrator
{
    public function up(): void
    {
        $this->table('data_replace_task_row')
            ->changeColumn('old_value', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null, 'comment' => '阶段一（预览时读到）的原值；replaced 行的替换前原值即为此值经阶段二复核确认未变后的值（mediumtext，能装下 vod.content 等长文本列）'])
            ->changeColumn('current_value', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null, 'comment' => '仅 status=skipped 时有意义，记录阶段二复核时读到的当前值；replaced 行恒为 NULL（mediumtext）'])
            ->update();
    }

    public function down(): void
    {
        $this->table('data_replace_task_row')
            ->changeColumn('old_value', 'text', ['null' => true, 'default' => null, 'comment' => '阶段一（预览时读到）的原值；replaced 行的替换前原值即为此值经阶段二复核确认未变后的值'])
            ->changeColumn('current_value', 'text', ['null' => true, 'default' => null, 'comment' => '独立审核第一轮返工项 1 新增：仅 status=skipped 时有意义，记录阶段二复核时读到的当前值，供人工判断"改成了什么"；replaced 行恒为 NULL'])
            ->update();
    }
}
