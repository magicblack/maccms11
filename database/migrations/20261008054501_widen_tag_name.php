<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：`tag.name` 从 varchar(60) 扩到 varchar(255)，容纳 v10 的最长标签。
 *
 * v10 标签来自各表 `*_tag` 逗号串，最宽的 `actor_tag`/`topic_tag` 是 varchar(255)（v10 `install.sql:29,858`），
 * 单个标签最长 255 字符；原 60 的列宽让迁移在超长标签上整步失败。`uk_name` 索引 255×4=1020 字节，不超 InnoDB 3072 上限。
 *
 * 用 `up()`/`down()` 而非 `change()`：`changeColumn` 不能被 phinx 自动逆向，同
 * `20261005000101_widen_data_replace_task_row_values.php` 的既定写法。重复执行同一目标宽度是 no-op。
 * `down()` 改回 60：表里有超过 60 字符的标签时直接抛异常拒绝回滚——严格模式下收窄本来也会失败，
 * 这里先查、给出明确原因，不截断站长的标签名。
 */
final class WidenTagName extends Migrator
{
    public function up(): void
    {
        $this->table('tag')
            ->changeColumn('name', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '标签名（全局唯一，最长 255 与 v10 *_tag 列宽一致）'])
            ->update();
    }

    public function down(): void
    {
        $rows = $this->fetchAll('SELECT COUNT(*) AS c FROM `tag` WHERE CHAR_LENGTH(`name`) > 60');
        $long = (int) ($rows[0]['c'] ?? 0);
        if ($long > 0) {
            throw new \RuntimeException("tag 表有 {$long} 个标签名超过 60 字符，不能收窄 tag.name；先处理这些标签再回滚");
        }

        $this->table('tag')
            ->changeColumn('name', 'string', ['limit' => 60, 'null' => false, 'default' => '', 'comment' => '标签名（全局唯一）'])
            ->update();
    }
}
