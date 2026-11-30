<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\Convert;
use think\facade\Db;

/**
 * `mac_dynamics` → `dynamic`。保留 `dynamics_id`；`dyn_text` 原样（v10 写入时已 `mac_filter_xss`，
 * v11 兼容层 `DynamicService::legacyDecorate()` 原样输出 `text`，与 v10 逐字节一致，同 `CommentStep` 口径）。
 *
 * 两处形状转换，让迁入行与 v11 原生写入的行一致（`DynamicService::isVisible()` 按 v11 形状判定原生时间线可见性）：
 * - `follow`：v10 `rid=被关注人, pid=0`（`common/model/Follow.php:147`），v11 `rid=0, pid=被关注人`（`FollowService::follow()`）。
 * - `comment`/`reply`/`danmaku`：v11 需要 `extra.source_id`，v10 不存（`common/model/Comment.php:258`、`Danmaku.php:190`）。按源表反查：
 *   comment/reply 取 `user_id/mid/rid/pid` 相同、`comment_time` 与 `dyn_time` 相差不超过 {@see self::MATCH_WINDOW} 秒中最近的一条；
 *   danmaku 取 `user_id`、`vod_id=rid` 相同、`danmaku_send_time` 最近的一条。找不到 → `extra` 为 NULL，记 warn（兼容层照常可见）。
 *   v10 写动态与写源行在同一请求内先后发生，时间差正常为 0～1 秒。
 */
final class DynamicStep extends IdKeyedCopyStep
{
    /** 源行与动态时间差的容忍上限（秒）。 */
    private const MATCH_WINDOW = 5;

    /** @var array<string, list<array{id: int, time: int}>> 本块 comment/reply 候选，键 `user:mid:rid:pid` */
    private array $commentCandidates = [];

    /** @var array<string, list<array{id: int, time: int}>> 本块 danmaku 候选，键 `user:vod` */
    private array $danmakuCandidates = [];

    public function name(): string
    {
        return 'dynamic';
    }

    protected function sourceTable(): string
    {
        return 'dynamics';
    }

    protected function sourceIdColumn(): string
    {
        return 'dynamics_id';
    }

    protected function targetTable(): string
    {
        return 'dynamic';
    }

    protected function beforeChunk(array $rows): void
    {
        $this->commentCandidates = [];
        $this->danmakuCandidates = [];

        $commentUsers = [];
        $danmakuUsers = [];
        $minTime      = PHP_INT_MAX;
        $maxTime      = 0;
        foreach ($rows as $row) {
            $type = (string) $row['dynamics_type'];
            if (!in_array($type, ['comment', 'reply', 'danmaku'], true)) {
                continue;
            }
            $time    = (int) $row['dyn_time'];
            $minTime = min($minTime, $time);
            $maxTime = max($maxTime, $time);
            if ($type === 'danmaku') {
                $danmakuUsers[(int) $row['user_id']] = true;
            } else {
                $commentUsers[(int) $row['user_id']] = true;
            }
        }

        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        if ($commentUsers !== []) {
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            foreach ($query->name('comment')->field('comment_id, user_id, comment_mid, comment_rid, comment_pid, comment_time')
                ->whereIn('user_id', array_keys($commentUsers))
                ->whereBetween('comment_time', [$minTime - self::MATCH_WINDOW, $maxTime + self::MATCH_WINDOW])
                ->select()->toArray() as $c) {
                $key                             = $c['user_id'] . ':' . $c['comment_mid'] . ':' . $c['comment_rid'] . ':' . $c['comment_pid'];
                $this->commentCandidates[$key][] = ['id' => (int) $c['comment_id'], 'time' => (int) $c['comment_time']];
            }
        }
        if ($danmakuUsers !== []) {
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            foreach ($query->name('danmaku')->field('danmaku_id, user_id, vod_id, danmaku_send_time')
                ->whereIn('user_id', array_keys($danmakuUsers))
                ->whereBetween('danmaku_send_time', [$minTime - self::MATCH_WINDOW, $maxTime + self::MATCH_WINDOW])
                ->select()->toArray() as $d) {
                $this->danmakuCandidates[$d['user_id'] . ':' . $d['vod_id']][] = ['id' => (int) $d['danmaku_id'], 'time' => (int) $d['danmaku_send_time']];
            }
        }
    }

    /**
     * @param list<array{id: int, time: int}> $candidates
     */
    private static function nearest(array $candidates, int $time): ?int
    {
        $best  = null;
        $delta = self::MATCH_WINDOW + 1;
        foreach ($candidates as $candidate) {
            $d = abs($candidate['time'] - $time);
            if ($d <= self::MATCH_WINDOW && ($d < $delta || ($d === $delta && $best !== null && $candidate['id'] < $best))) {
                $best  = $candidate['id'];
                $delta = $d;
            }
        }

        return $best;
    }

    protected function transform(array $row, Report $report): array
    {
        $id     = (int) $row['dynamics_id'];
        $type   = (string) $row['dynamics_type'];
        $userId = (int) $row['user_id'];
        $mid    = (int) $row['dyn_mid'];
        $rid    = (int) $row['dyn_rid'];
        $pid    = (int) $row['dyn_pid'];
        $time   = (int) $row['dyn_time'];

        $extra = null;
        if ($type === 'follow') {
            $pid = $rid;
            $rid = 0;
        } elseif (in_array($type, ['comment', 'reply', 'danmaku'], true)) {
            $sourceId = $type === 'danmaku'
                ? self::nearest($this->danmakuCandidates[$userId . ':' . $rid] ?? [], $time)
                : self::nearest($this->commentCandidates[$userId . ':' . $mid . ':' . $rid . ':' . $pid] ?? [], $time);
            if ($sourceId === null) {
                $report->warn($this->name(), ReportCode::DYNAMIC_SOURCE_UNMATCHED, 'mac_dynamics', $id, "{$type} 动态在源表中找不到对应行（±" . self::MATCH_WINDOW . ' 秒），extra.source_id 留空：旧接口照常可见，新版动态流不展示');
            } else {
                $extra = (string) json_encode(['source_id' => $sourceId]);
            }
        }

        return [
            'id'         => $id,
            'user_id'    => $userId,
            'type'       => $type,
            'mid'        => $mid,
            'rid'        => $rid,
            'pid'        => $pid,
            'text'       => mb_substr((string) $row['dyn_text'], 0, 500),
            'extra'      => $extra,
            'created_at' => Convert::unixToDatetime($time),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'type'       => (string) $row['type'],
            'mid'        => (int) $row['mid'],
            'rid'        => (int) $row['rid'],
            'pid'        => (int) $row['pid'],
            'text'       => (string) $row['text'],
            'extra'      => self::normalizeJson($row['extra']),
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
