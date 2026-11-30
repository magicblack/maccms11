<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use InvalidArgumentException;
use think\facade\Db;

/**
 * 内容点击计数刷写的通用实现（抽取自 `VodHitsFlusher`，阶段 3C「文章漫画
 * 前台」计划做法第 0 节）：`vod`/`art`/`manga` 三张表的 hits 归零 SQL
 * 逐字相同，只有缓冲 name 与目标表名不同，因此参数化成本类，具体计数器
 * 各自声明一个无参构造的薄子类（`VodHitsFlusher`/`ArtHitsFlusher`/
 * `MangaHitsFlusher`），供 `BufferRegistry::flusher()` 的 `app($class)`
 * 无参容器实例化直接使用，不需要改动注册表的实例化方式。
 *
 * 阶段 4D「前台与计数」计划：`actor`/`role`/`topic`/`website`/`live` 五张表
 * 同样都有 `hits`/`hits_day`/`hits_week`/`hits_month`/`hits_at` 五列，口径
 * 与 `vod`/`art`/`manga` 逐字相同，基类 SQL 原样可套，同样各自声明一个
 * 无参薄子类（`ActorHitsFlusher`/`RoleHitsFlusher`/`TopicHitsFlusher`/
 * `WebsiteHitsFlusher`/`LiveHitsFlusher`）。`website` 的带回流量
 * （`referer*` 列）口径不同（取值键、列名都不是 `hits*`），不走这个基类，
 * 见同目录 `WebsiteRefererFlusher`。
 *
 * **周以周日为一周起点**：`hits_week` 的归零判定用 `YEARWEEK(x, 0)`
 * （MySQL 模式 0：周日起点，返回值的年份部分是周归属年，跨年的周不会被拆开），不是 ISO 的 `YEARWEEK(x, 3)`
 * （周一起点）。早先（阶段 2D）写的是 ISO 周，与 v10 的口径差一天：周日那天的点击，v10 算新一周的第一天、
 * 与周六之间归零，ISO 口径却仍算上一周；周日与下周一之间 v10 不归零、ISO 口径却归零。与旧入口
 * `HitsRoller::roll()`（逐行照抄 v10）同一口径。`hits_day`/`hits_month` 与 v10 本来就一致。
 *
 * 表名只接受白名单常量（`vod`/`art`/`manga`/`actor`/`role`/`topic`/
 * `website`/`live`），不接受任意字符串拼接进 SQL——虽然调用方目前都是本
 * 文件内写死的子类常量、不来自外部输入，这道校验是防将来误配置成动态表名
 * 的保险丝，不是防注入的唯一防线。
 *
 * **列宽上限饱和**：这四列都是 `int unsigned`，
 * 上限 4294967295。后台影片编辑按 v10 表单允许管理员手工填到列宽上限；下一次
 * 真实点击的缓冲增量如果直接做无符号加法，MySQL 会报 1264，`BufferFlushService`
 * 的整块事务回滚，**同 chunk 其它内容的计数也一起失败且重试持续失败**。
 * 因此累加前先 `CAST(... AS SIGNED)` 再做 `LEAST(..., 4294967295)`：单行在物理
 * 列宽上限饱和，不把溢出扩散到同批其它行。周期重置分支的 `src.n` 同样封顶，
 * 饱和只影响“超过列可表示范围的那部分增量”，上限输入与滚动重置语义不变。
 */
abstract class ContentHitsFlusher implements FlusherInterface
{
    /** @var array<int, string> */
    private const ALLOWED_TABLES = ['vod', 'art', 'manga', 'actor', 'role', 'topic', 'website', 'live'];

    private readonly string $table;

    /**
     * @param bool $rolling   `true`（默认）日/周/月计数按滚动口径归零；`false` 四列无条件累加、从不
     *                        归零（任务包 PS D28：v10 `api\Live::hit` 的 `setInc` 四连，直播用它）
     * @param bool $totalOnly `true` 只累加 `hits` 一列，不碰 `hits_day`/`hits_week`/`hits_month`/`hits_at`
     *                        
     */
    public function __construct(private readonly string $bufferName, string $table, private readonly bool $rolling = true, private readonly bool $totalOnly = false)
    {
        if (!in_array($table, self::ALLOWED_TABLES, true)) {
            throw new InvalidArgumentException("不允许的计数表：{$table}");
        }

        $this->table = $table;
    }

    public function name(): string
    {
        return $this->bufferName;
    }

    public function upsertChunk(array $rows): void
    {
        $bind = [];
        $i    = 0;

        foreach ($rows as $member => $fields) {
            $n = (int) ($fields['hits'] ?? 0);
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
        $table        = $this->table;

        if ($this->totalOnly) {
            return <<<SQL
                UPDATE `{$table}`
                JOIN (VALUES {$valuesClause}) AS `src` (`id`, `n`)
                    ON `{$table}`.`id` = `src`.`id`
                SET
                    `{$table}`.`hits` = LEAST(CAST(`{$table}`.`hits` AS SIGNED) + `src`.`n`, 4294967295)
                SQL;
        }

        if (!$this->rolling) {
            return <<<SQL
                UPDATE `{$table}`
                JOIN (VALUES {$valuesClause}) AS `src` (`id`, `n`)
                    ON `{$table}`.`id` = `src`.`id`
                SET
                    `{$table}`.`hits` = LEAST(CAST(`{$table}`.`hits` AS SIGNED) + `src`.`n`, 4294967295),
                    `{$table}`.`hits_day` = LEAST(CAST(`{$table}`.`hits_day` AS SIGNED) + `src`.`n`, 4294967295),
                    `{$table}`.`hits_week` = LEAST(CAST(`{$table}`.`hits_week` AS SIGNED) + `src`.`n`, 4294967295),
                    `{$table}`.`hits_month` = LEAST(CAST(`{$table}`.`hits_month` AS SIGNED) + `src`.`n`, 4294967295),
                    `{$table}`.`hits_at` = NOW()
                SQL;
        }

        return <<<SQL
            UPDATE `{$table}`
            JOIN (VALUES {$valuesClause}) AS `src` (`id`, `n`)
                ON `{$table}`.`id` = `src`.`id`
            SET
                `{$table}`.`hits` = LEAST(CAST(`{$table}`.`hits` AS SIGNED) + `src`.`n`, 4294967295),
                `{$table}`.`hits_day` = IF(`{$table}`.`hits_at` IS NOT NULL AND DATE(`{$table}`.`hits_at`) = CURDATE(), LEAST(CAST(`{$table}`.`hits_day` AS SIGNED) + `src`.`n`, 4294967295), LEAST(CAST(`src`.`n` AS SIGNED), 4294967295)),
                `{$table}`.`hits_week` = IF(`{$table}`.`hits_at` IS NOT NULL AND YEARWEEK(`{$table}`.`hits_at`, 0) = YEARWEEK(NOW(), 0), LEAST(CAST(`{$table}`.`hits_week` AS SIGNED) + `src`.`n`, 4294967295), LEAST(CAST(`src`.`n` AS SIGNED), 4294967295)),
                `{$table}`.`hits_month` = IF(`{$table}`.`hits_at` IS NOT NULL AND DATE_FORMAT(`{$table}`.`hits_at`, '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m'), LEAST(CAST(`{$table}`.`hits_month` AS SIGNED) + `src`.`n`, 4294967295), LEAST(CAST(`src`.`n` AS SIGNED), 4294967295)),
                `{$table}`.`hits_at` = NOW()
            SQL;
    }
}
