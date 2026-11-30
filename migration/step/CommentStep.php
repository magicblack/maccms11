<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\Convert;
use think\facade\Db;

/**
 * `mac_comment` → `comment`。保留 `comment_id`；正文原样（v10 与 v11 都存 `htmlentities` + 过滤后的形态，
 * `CommentService.php:254`），`name` 照搬昵称快照，赞踩与举报计数照搬。
 *
 * `reply_count` 不照搬 `comment_reply`（v10 全仓没有写入点，恒为 0），按 v11 语义重算：状态为 1 的直接回复数
 * （`CommentService.php:278-279` 回复当下可见时 +1、审核通过时 +1）。每个分块一条 GROUP BY 查询（{@see self::beforeChunk()}）。
 * `mid` 不在 v11 支持的模块内的照迁并记 warn，v11 前台不展示、后台列表可见。
 */
final class CommentStep extends IdKeyedCopyStep
{
    /** v11 `CommentService::MID_LIST`，与 v10 前台放行的一组相同（`index/Comment.php:100`）。 */
    private const MIDS = [1, 2, 3, 8, 9, 11, 12];

    /** @var array<int, int> 本分块各评论的可见回复数 */
    private array $replyCounts = [];

    public function name(): string
    {
        return 'comment';
    }

    protected function sourceTable(): string
    {
        return 'comment';
    }

    protected function sourceIdColumn(): string
    {
        return 'comment_id';
    }

    protected function targetTable(): string
    {
        return 'comment';
    }

    protected function beforeChunk(array $rows): void
    {
        $ids = array_map(static fn (array $row): int => (int) $row['comment_id'], $rows);
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        /** @var array<int, array{comment_pid: int|string, n: int|string}> $counts */
        $counts = $query->name('comment')->field('comment_pid, COUNT(*) AS n')->whereIn('comment_pid', $ids)->where('comment_status', 1)->group('comment_pid')->select()->toArray();

        $this->replyCounts = [];
        foreach ($counts as $count) {
            $this->replyCounts[(int) $count['comment_pid']] = (int) $count['n'];
        }
    }

    protected function transform(array $row, Report $report): array
    {
        $id  = (int) $row['comment_id'];
        $mid = (int) $row['comment_mid'];
        if (!in_array($mid, self::MIDS, true)) {
            $report->warn($this->name(), ReportCode::COMMENT_MID_UNKNOWN, 'mac_comment', $id, "comment_mid={$mid} 不在 v11 支持的模块内，照迁，前台不展示");
        }

        return [
            'id'          => $id,
            'mid'         => $mid,
            'rid'         => (int) $row['comment_rid'],
            'pid'         => (int) $row['comment_pid'],
            'user_id'     => (int) $row['user_id'],
            'status'      => (int) $row['comment_status'],
            'name'        => (string) $row['comment_name'],
            'ip'          => Convert::ipToString((int) $row['comment_ip']),
            'content'     => (string) $row['comment_content'],
            'up'          => (int) $row['comment_up'],
            'down'        => (int) $row['comment_down'],
            'reply_count' => $this->replyCounts[$id] ?? 0,
            'report'      => (int) $row['comment_report'],
            'created_at'  => Convert::unixToDatetime((int) $row['comment_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'mid'         => (int) $row['mid'],
            'rid'         => (int) $row['rid'],
            'pid'         => (int) $row['pid'],
            'user_id'     => (int) $row['user_id'],
            'status'      => (int) $row['status'],
            'name'        => (string) $row['name'],
            'ip'          => (string) $row['ip'],
            'content'     => (string) $row['content'],
            'up'          => (int) $row['up'],
            'down'        => (int) $row['down'],
            'reply_count' => (int) $row['reply_count'],
            'report'      => (int) $row['report'],
            'created_at'  => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
