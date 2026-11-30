<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use InvalidArgumentException;
use think\facade\Db;

/**
 * 评分聚合刷写的通用实现（阶段 6C「顶踩与评分」计划，仿
 * `ContentHitsFlusher`）：`vod`/`art`/`manga` 三张表的 `score_all`/
 * `score_num` 累加 SQL 逐字相同，各自声明一个无参构造的薄子类
 * （`VodScoreFlusher`/`ArtScoreFlusher`/`MangaScoreFlusher`）。
 *
 * `score_all` 的增量可能是**负数**（`ContentVoteService::score()` 改评分时
 * `新分-旧分`），`score_num` 只在"该用户首次评分"时才 +1（改评分不重复计入
 * 人次），因此同一 member 在同一 chunk 里可能 `score_all` 非零而
 * `score_num` 为 0，两者独立判断是否需要写入这一行（任一非零就要写）。
 *
 * `score` 每次都按 `score_all/score_num` 重算并保留一位小数
 * （`ROUND(...,1)`），`score_num` 归零（理论上不会发生——见 flusher 里的
 * `GREATEST` 兜底）时置 0.0，避免除零。
 */
abstract class ContentScoreFlusher implements FlusherInterface
{
    /**
     * `topic`/`actor`/`role`/`website`（阶段 19 任务包 P1-12「跨模块搜索
     * 与顶踩评分扩展」新增）：四张表的 `score`/`score_all`/`score_num`
     * 列与 `vod`/`art`/`manga` 同名、同类型，复用同一份 SQL；`comment`
     * 表没有评分列，不在此列表（评论只有顶踩，见 `ContentDiggFlusher`）。
     *
     * @var array<int, string>
     */
    private const ALLOWED_TABLES = ['vod', 'art', 'manga', 'topic', 'actor', 'role', 'website'];

    private readonly string $table;

    public function __construct(private readonly string $bufferName, string $table)
    {
        if (!in_array($table, self::ALLOWED_TABLES, true)) {
            throw new InvalidArgumentException("不允许的评分聚合表：{$table}");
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
            $allDelta = (int) ($fields['score_all'] ?? 0);
            $numDelta = (int) ($fields['score_num'] ?? 0);
            if ($allDelta === 0 && $numDelta === 0) {
                continue;
            }

            $bind["id{$i}"]  = (int) $member;
            $bind["all{$i}"] = $allDelta;
            $bind["num{$i}"] = $numDelta;
            $rowExprs[]      = "ROW(:id{$i}, :all{$i}, :num{$i})";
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
            JOIN (VALUES {$valuesClause}) AS `src` (`id`, `all`, `num`)
                ON `{$table}`.`id` = `src`.`id`
            SET
                `{$table}`.`score_all` = LEAST(GREATEST(`{$table}`.`score_all` + `src`.`all`, 0), 16777215),
                `{$table}`.`score_num` = GREATEST(`{$table}`.`score_num` + `src`.`num`, 0),
                `{$table}`.`score` = IF(
                    GREATEST(`{$table}`.`score_num` + `src`.`num`, 0) > 0,
                    LEAST(ROUND(GREATEST(`{$table}`.`score_all` + `src`.`all`, 0) / GREATEST(`{$table}`.`score_num` + `src`.`num`, 0), 1), 99.9),
                    0.0
                )
            SQL;
    }
}
