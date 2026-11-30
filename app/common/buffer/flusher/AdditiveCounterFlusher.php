<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use InvalidArgumentException;
use think\facade\Db;

/**
 * 单字段累加计数刷写的通用实现（阶段 9 任务包 9B「评论」计划）：`comment`
 * 表的 `reply_count`（子回复数）、`report`（被举报次数）两列都是"只做一次
 * `UPDATE ... JOIN (VALUES ...) `累加、不做归零/日周月切换"的最简单计数
 * 形态，与 `ContentHitsFlusher`（多列日周月切换）、`ContentDiggFlusher`
 * （固定两列 up/down）都不同，因此单独抽一个只认「表名+字段名」的基类，
 * 具体计数器各自声明一个无参构造的薄子类（`CommentReplyCountFlusher`/
 * `CommentReportFlusher`），供 `BufferRegistry::flusher()` 的 `app($class)`
 * 无参容器实例化直接使用。
 *
 * 表名+字段名只接受白名单常量，不接受任意字符串拼接进 SQL（同
 * `ContentHitsFlusher`/`ContentDiggFlusher` 的既有做法）——阶段 9 任务包
 * 9D「弹幕 + 聊天室」新增 `danmaku`/`chat_message` 两张表各自的 `report`
 * 列，两张表均无 `up`/`down` 顶踩列，只登记 `report`。
 */
abstract class AdditiveCounterFlusher implements FlusherInterface
{
    /**
     * @var array<string, array<int, string>>
     */
    private const ALLOWED = [
        'comment' => ['reply_count', 'report'],
        // 阶段 9 任务包 9E「关注 + 私信 + 动态流」：关注数/粉丝数，请求内不
        // 直接 UPDATE，走异步缓冲（见 FollowService）。
        'user' => ['follow_count', 'fans_count'],
        // 阶段 9 任务包 9C「留言板 + 分享」新增：`vod.share_count`——`vod`
        // 是目前唯一建过这一列的内容表（art/manga/topic/actor/role/website
        // 均无对应列，见 `ShareService` 类注释），只登记这一个白名单条目。
        'vod' => ['share_count'],
        // 阶段 9 任务包 9D「弹幕 + 聊天室」新增：两张表各自的 `report` 列。
        'danmaku'      => ['report'],
        'chat_message' => ['report'],
        // 阶段 19L 批次六（v10 旧入口兼容 G2「互动社交」）新增：`gbook`
        // 表原无 `report` 列（v10 `Gbook::report()` 实际累加的是
        // `gbook_up`，见迁移 `20260927000101` 类注释），本包补真实举报
        // 计数列。
        'gbook' => ['report'],
    ];

    private readonly string $table;
    private readonly string $field;

    public function __construct(private readonly string $bufferName, string $table, string $field)
    {
        if (!in_array($field, self::ALLOWED[$table] ?? [], true)) {
            throw new InvalidArgumentException("不允许的累加计数字段：{$table}.{$field}");
        }

        $this->table = $table;
        $this->field = $field;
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
            $n = (int) ($fields[$this->field] ?? 0);
            if ($n === 0) {
                continue;
            }

            $bind["id{$i}"] = (int) $member;
            $bind["n{$i}"]  = $n;
            $rowExprs[]     = "ROW(:id{$i}, :n{$i})";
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
        $field        = $this->field;

        return <<<SQL
            UPDATE `{$table}`
            JOIN (VALUES {$valuesClause}) AS `src` (`id`, `n`)
                ON `{$table}`.`id` = `src`.`id`
            SET
                `{$table}`.`{$field}` = GREATEST(`{$table}`.`{$field}` + `src`.`n`, 0)
            SQL;
    }
}
