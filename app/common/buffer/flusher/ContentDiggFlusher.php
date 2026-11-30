<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use InvalidArgumentException;
use think\facade\Db;

/**
 * 顶踩计数刷写的通用实现（阶段 6C「顶踩与评分」计划，仿
 * `ContentHitsFlusher`）：`vod`/`art`/`manga` 三张表的 `up`/`down` 归档 SQL
 * 逐字相同，只有缓冲 name 与目标表名不同，因此各自声明一个无参构造的薄子类
 * （`VodDiggFlusher`/`ArtDiggFlusher`/`MangaDiggFlusher`），供
 * `BufferRegistry::flusher()` 的 `app($class)` 无参容器实例化直接使用。
 *
 * 与 `ContentHitsFlusher` 的关键差异：`up`/`down` 的增量可能是**负数**
 * （`ContentVoteService::digg()` 改票时对旧方向 -1、新方向 +1），不能像
 * hits 那样"非正数直接丢弃"——一个 member 在同一个 chunk 里 `up=-1,down=1`
 * （从顶改成踩）必须原样写入，`up`/`down` 均为 0 才是"这个 member 在这个
 * chunk 里没有净变化"，才可以跳过。
 *
 * 列是 `mediuminteger unsigned`：正常情况下每一次 -1 都有对应的 +1 在先
 * （改票前必然已经为旧方向贡献过 +1，无论是否已经刷写，累加是结合律的，
 * 见类注释推演），不会出现减到负数；仍用 `GREATEST(…, 0)` 兜底，避免
 * 理论外的竞态把整条 UPDATE 因无符号溢出而报错，从而拖垮整个 chunk。
 *
 * **列宽上限饱和**：`up`/`down` 是
 * `mediumint unsigned`，上限 16777215。后台影片编辑允许管理员手工填到上限，
 * 下一次真实点赞如果直接做无符号加法会报 1264，整个 chunk 事务回滚，同批
 * 其它内容一起失败。因此先 `CAST(... AS SIGNED)` 加增量，再
 * `LEAST(..., 16777215)` 封顶，最后保留 `GREATEST(..., 0)` 防负数下溢。
 */
abstract class ContentDiggFlusher implements FlusherInterface
{
    /**
     * `comment`（阶段 9 任务包 9B「评论」新增）：评论顶踩复用本类同一份
     * SQL——`comment.up`/`comment.down` 与 `vod`/`art`/`manga` 三列同名、
     * 同类型（`mediuminteger unsigned`），归档语义完全一致。`topic`/
     * `actor`/`role`/`website`（阶段 19 任务包 P1-12「跨模块搜索与顶踩
     * 评分扩展」新增）同样是 `mediuminteger unsigned` 的 `up`/`down` 列，
     * 复用同一份 SQL。
     *
     * @var array<int, string>
     */
    private const ALLOWED_TABLES = ['vod', 'art', 'manga', 'comment', 'topic', 'actor', 'role', 'website'];

    private readonly string $table;

    public function __construct(private readonly string $bufferName, string $table)
    {
        if (!in_array($table, self::ALLOWED_TABLES, true)) {
            throw new InvalidArgumentException("不允许的顶踩计数表：{$table}");
        }

        $this->table = $table;
    }

    public function name(): string
    {
        return $this->bufferName;
    }

    public function upsertChunk(array $rows): void
    {
        $bind     = [];
        $rowExprs = [];
        $i        = 0;

        foreach ($rows as $member => $fields) {
            $up   = (int) ($fields['up'] ?? 0);
            $down = (int) ($fields['down'] ?? 0);
            if ($up === 0 && $down === 0) {
                continue;
            }

            $bind["id{$i}"]   = (int) $member;
            $bind["up{$i}"]   = $up;
            $bind["down{$i}"] = $down;
            $rowExprs[]       = "ROW(:id{$i}, :up{$i}, :down{$i})";
            $i++;
        }

        if ($i === 0) {
            return;
        }

        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $connection->execute($this->buildSql($rowExprs), $bind);
    }

    /**
     * @param array<int, string> $rowExprs
     */
    private function buildSql(array $rowExprs): string
    {
        $valuesClause = implode(', ', $rowExprs);
        $table        = $this->table;

        return <<<SQL
            UPDATE `{$table}`
            JOIN (VALUES {$valuesClause}) AS `src` (`id`, `up`, `down`)
                ON `{$table}`.`id` = `src`.`id`
            SET
                `{$table}`.`up` = GREATEST(LEAST(CAST(`{$table}`.`up` AS SIGNED) + `src`.`up`, 16777215), 0),
                `{$table}`.`down` = GREATEST(LEAST(CAST(`{$table}`.`down` AS SIGNED) + `src`.`down`, 16777215), 0)
            SQL;
    }
}
