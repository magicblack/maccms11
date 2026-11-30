<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use app\common\service\SpiderStatService;
use think\facade\Db;

/**
 * `spider_stat` 缓冲 → `spider_stat_day`。member 为 `<Y-m-d>|<引擎>`，field `hits` 为本轮累计次数；
 * 按 `(stat_date, bot)` 唯一键 `INSERT … AS new ON DUPLICATE KEY UPDATE hits = hits + new.hits` 累加。不认识的 member（日期格式不对、
 * 引擎不在 v10 列表里）丢弃，不落脏数据、不中断整个 chunk。
 */
final class SpiderStatFlusher implements FlusherInterface
{
    public function name(): string
    {
        return 'spider_stat';
    }

    public function upsertChunk(array $rows): void
    {
        $values = [];
        $bind   = [];
        $i      = 0;
        foreach ($rows as $member => $fields) {
            $hits  = (int) ($fields['hits'] ?? 0);
            $parts = explode('|', (string) $member, 2);
            if ($hits <= 0 || count($parts) !== 2 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $parts[0]) !== 1 || !in_array($parts[1], SpiderStatService::BOTS, true)) {
                continue;
            }
            $values[]      = "(:d{$i}, :b{$i}, :h{$i})";
            $bind["d{$i}"] = $parts[0];
            $bind["b{$i}"] = $parts[1];
            $bind["h{$i}"] = $hits;
            $i++;
        }
        if ($values === []) {
            return;
        }

        $table = Db::name('spider_stat_day')->getTable();
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $connection->execute(
            // 新行别名写法（同 VodPlayFailFlusher），不用 MySQL 8 已弃用的那个旧函数；有别名时旧值必须带表名前缀
            "INSERT INTO `{$table}` (`stat_date`, `bot`, `hits`) VALUES " . implode(', ', $values)
            . " AS new ON DUPLICATE KEY UPDATE `{$table}`.`hits` = `{$table}`.`hits` + new.`hits`",
            $bind,
        );
    }
}
