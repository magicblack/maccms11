<?php

declare(strict_types=1);

namespace app\common\util;

use think\facade\Db;

/**
 * 点击数回显：v10 `Ajax::hits()`（`application/index/controller/Ajax.php:296-335`）的日/周/月滚动算法逐行照抄
 * （周以周日为一周起点，`getdate()['wday']`），与 `ContentHitsFlusher` 的落库口径（`YEARWEEK(x, 0)`，）同一周起点，
 * 回显的周点击与随后刷写进库的一致。
 *
 * 计数本身走 `CounterBuffer`（异步落库），所以回显 = **计数前**读的落库快照 + 缓冲里尚未刷写的增量（`CounterBuffer::peek()`，
 * 同顶踩回显的口径）+ 本次。必须在 `incr()` 之前读快照与增量：同步缓冲驱动下 `incr()` 直接写库，事后再读会把本次算两遍。
 * 未刷写的增量按「都发生在当前日/周/月」计入（刷写周期远短于一天，跨零点的那一个周期内会多算进新的一天）。
 */
final class HitsRoller
{
    private function __construct()
    {
    }

    /**
     * 读一行的四个点击数与上次点击时间（`hits_at`）；行不存在时全 0。
     *
     * @return array{hits: int, hits_day: int, hits_week: int, hits_month: int, hits_at: int}
     */
    public static function snapshot(string $table, int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name($table)->where('id', $id)->field(['hits', 'hits_day', 'hits_week', 'hits_month', 'hits_at'])->find();

        return [
            'hits'       => (int) ($row['hits'] ?? 0),
            'hits_day'   => (int) ($row['hits_day'] ?? 0),
            'hits_week'  => (int) ($row['hits_week'] ?? 0),
            'hits_month' => (int) ($row['hits_month'] ?? 0),
            'hits_at'    => self::unixTs($row['hits_at'] ?? null),
        ];
    }

    private static function unixTs(mixed $value): int
    {
        $ts = is_string($value) && $value !== '' ? strtotime($value) : false;

        return $ts === false ? 0 : $ts;
    }

    /**
     * 快照 + 本次点击，按 v10 滚动；`$pending` 为缓冲里尚未刷写的增量，加到四个计数上（见类文档）。
     *
     * @param array{hits: int, hits_day: int, hits_week: int, hits_month: int, hits_at?: int} $hits
     *
     * @return array{hits: int, hits_day: int, hits_week: int, hits_month: int}
     */
    public static function roll(array $hits, int $lastHitAt, int $now, int $pending = 0): array
    {
        $new = getdate($now);
        $old = getdate($lastHitAt);

        $rolled               = ['hits' => $hits['hits'], 'hits_day' => $hits['hits_day'], 'hits_week' => $hits['hits_week'], 'hits_month' => $hits['hits_month']];
        $rolled['hits_month'] = ($new['year'] === $old['year'] && $new['mon'] === $old['mon']) ? $rolled['hits_month'] + 1 : 1;

        $ws                  = (int) mktime(0, 0, 0, $new['mon'], $new['mday'], $new['year']) - ($new['wday'] * 86400);
        $we                  = (int) mktime(23, 59, 59, $new['mon'], $new['mday'], $new['year']) + ((6 - $new['wday']) * 86400);
        $rolled['hits_week'] = ($lastHitAt >= $ws && $lastHitAt <= $we) ? $rolled['hits_week']   + 1 : 1;

        $rolled['hits_day'] = ($new['year'] === $old['year'] && $new['mon'] === $old['mon'] && $new['mday'] === $old['mday']) ? $rolled['hits_day'] + 1 : 1;
        ++$rolled['hits'];

        if ($pending > 0) {
            foreach ($rolled as $field => $value) {
                $rolled[$field] = $value + $pending;
            }
        }

        return $rolled;
    }
}
