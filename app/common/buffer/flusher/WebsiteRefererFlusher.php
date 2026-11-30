<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use think\facade\Db;

/**
 * 网址导航带回流量（`POST /api/websites/{id}/visit`）计数刷写（阶段 4D
 * 「前台与计数」计划，计划正文「计数落库的接法」第 2 条）。
 *
 * 不复用 `ContentHitsFlusher`：该基类把 `hits`/`hits_day`/`hits_week`/
 * `hits_month`/`hits_at` 五个列名与取值键 `$fields['hits']` 全部写死在
 * SQL 里，而带回流量是另一套列 `referer`/`referer_day`/`referer_week`/
 * `referer_month`/`referer_at`（`20260910000007` 第 206-221 行），取值键
 * 也换成 `referer`。日/周/月归零写法照抄基类，只是列名与取值键不同；
 * `WHERE` 锚定 `website` 表，不做表名参数化（只有这一种用途，不需要）。
 *
 * **周以周日为一周起点**：`referer_week` 用 `YEARWEEK(x, 0)`，
 * 与 `ContentHitsFlusher` 同口径，见该类注释。
 */
final class WebsiteRefererFlusher implements FlusherInterface
{
    public function name(): string
    {
        return 'website_referer';
    }

    public function upsertChunk(array $rows): void
    {
        $bind = [];
        $i    = 0;

        foreach ($rows as $member => $fields) {
            $n = (int) ($fields['referer'] ?? 0);
            if ($n <= 0) {
                continue;
            }

            $bind["id{$i}"] = (int) $member;
            $bind["n{$i}"]  = $n;
            $i++;
        }

        if ($i === 0) {
            return;
        }

        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $connection->execute($this->buildSql($i), $bind);
    }

    /**
     * @param positive-int $count
     */
    private function buildSql(int $count): string
    {
        $rowExprs = [];
        for ($i = 0; $i < $count; $i++) {
            $rowExprs[] = "ROW(:id{$i}, :n{$i})";
        }
        $valuesClause = implode(', ', $rowExprs);

        return <<<SQL
            UPDATE `website`
            JOIN (VALUES {$valuesClause}) AS `src` (`id`, `n`)
                ON `website`.`id` = `src`.`id`
            SET
                `website`.`referer` = `website`.`referer` + `src`.`n`,
                `website`.`referer_day` = IF(`website`.`referer_at` IS NOT NULL AND DATE(`website`.`referer_at`) = CURDATE(), `website`.`referer_day` + `src`.`n`, `src`.`n`),
                `website`.`referer_week` = IF(`website`.`referer_at` IS NOT NULL AND YEARWEEK(`website`.`referer_at`, 0) = YEARWEEK(NOW(), 0), `website`.`referer_week` + `src`.`n`, `src`.`n`),
                `website`.`referer_month` = IF(`website`.`referer_at` IS NOT NULL AND DATE_FORMAT(`website`.`referer_at`, '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m'), `website`.`referer_month` + `src`.`n`, `src`.`n`),
                `website`.`referer_at` = NOW()
            SQL;
    }
}
