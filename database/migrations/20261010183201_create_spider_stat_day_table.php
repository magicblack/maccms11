<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 搜索引擎蜘蛛每日抓取次数。一行 = 某日某引擎的次数。
 *
 * 写入：web 应用中间件 `SpiderStatTrack` 按 UA 关键词计入 `spider_stat` 缓冲，`SpiderStatFlusher` 以
 * `INSERT … AS new ON DUPLICATE KEY UPDATE hits = hits + new.hits` 落表（唯一键 `(stat_date, bot)` 是累加的基础）。
 * v10 读的 `runtime/log/bot/<日期>.txt` 全仓无写入代码（恒为 0），v11 不写节点本地文件，用缓冲 + 本表。
 *
 * 可逆、幂等：up 先判表是否存在；down 的 `drop()` 对已不存在的表不报错（同 `CreateStatDayDimTable`）。
 */
final class CreateSpiderStatDayTable extends Migrator
{
    public function up(): void
    {
        if ($this->hasTable('spider_stat_day')) {
            return;
        }

        $this->table('spider_stat_day', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '搜索引擎蜘蛛每日抓取次数'])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'identity' => true])
            ->addColumn('stat_date', 'date', ['null' => false, 'comment' => '日期'])
            ->addColumn('bot', 'string', ['limit' => 16, 'null' => false, 'comment' => '引擎名，取值同 v10 botlist()：Google、Baidu、Sogou…'])
            ->addColumn('hits', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '当日抓取次数'])
            ->addIndex(['stat_date', 'bot'], ['name' => 'uk_date_bot', 'unique' => true])
            ->create();
    }

    public function down(): void
    {
        $this->table('spider_stat_day')->drop()->save();
    }
}
