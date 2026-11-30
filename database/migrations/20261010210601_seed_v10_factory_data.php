<?php

declare(strict_types=1);

use app\common\util\V10FactorySeed;
use think\migration\Migrator;

/**
 * 全新安装播种 v10 出厂数据：任务 9 条、签到里程碑 6 档、播放器 8 个、服务器组 1 个、示例分类 18 个，
 * 数据定义见 `V10FactorySeed`（v10 `install.sql`、`initdata.sql`、`extra/vodplayer.php`、`extra/vodserver.php`）。
 *
 * 幂等（逐表独立判断）：
 *   - `up()`：表里已有行即跳过这张表——升级站点的数据由 `v10:migrate` 迁入，不能叠加出厂数据；重复执行也不会重复写入。
 *   - `down()`：只删除内容仍与出厂值一致的行，被改过的行保留并输出提示，不做静默数据丢失。
 *
 * 空库先 `migrate:run` 再 `v10:migrate` 时，出厂行由对应迁移步骤在写入前清掉，迁入结果等于 v10 源库（同 #801 下载器）。
 */
final class SeedV10FactoryData extends Migrator
{
    public function up(): void
    {
        $now = date('Y-m-d H:i:s');
        foreach (V10FactorySeed::TABLES as $table) {
            if ($this->fetchRow("SELECT 1 FROM `{$table}` LIMIT 1") !== false) {
                continue;
            }

            $rows = array_map(
                static fn (array $row): array => array_merge($row, ['created_at' => $now, 'updated_at' => $now]),
                V10FactorySeed::rows($table),
            );
            $this->table($table)->insert($rows)->saveData();
        }
    }

    public function down(): void
    {
        foreach (array_reverse(V10FactorySeed::TABLES) as $table) {
            $key     = V10FactorySeed::key($table);
            $columns = '`id`,`' . implode('`,`', array_diff(V10FactorySeed::columns($table), ['id'])) . '`';
            /** @var array<int, array<string, mixed>> $rows */
            $rows     = $this->fetchAll("SELECT {$columns} FROM `{$table}`");
            $seedKeys = array_map('strval', array_column(V10FactorySeed::rows($table), $key));
            foreach ($rows as $row) {
                if (!in_array((string) $row[$key], $seedKeys, true)) {
                    continue;
                }
                $id = (int) $row['id'];
                if (!V10FactorySeed::matches($table, $row)) {
                    $this->getOutput()?->writeln("<comment>{$table} id={$id} 的内容已被修改，跳过删除（down 不覆盖站长改动，请手工处理）</comment>");

                    continue;
                }

                $this->execute("DELETE FROM `{$table}` WHERE `id` = {$id}");
            }
        }
    }
}
