<?php

declare(strict_types=1);

namespace app\common\service\security;

use think\facade\Db;

/**
 * `GET /admin/access-anomalies` 只读分页查询（阶段 17「监控与安全」计划
 * 任务包 17D）。写入方是 `AnomalyDetector`，本类只负责只读查询，不提供
 * 任何写接口——同 `app\common\service\AccessLogService` 的分工。
 */
final class AccessAnomalyService
{
    /**
     * @param array<string, mixed> $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminList(array $filters, int $page, int $perPage): array
    {
        $builder = Db::name('access_anomaly');

        if (array_key_exists('type', $filters) && (string) $filters['type'] !== '') {
            $builder->where('type', (string) $filters['type']);
        }
        if (array_key_exists('ip_or_segment', $filters) && (string) $filters['ip_or_segment'] !== '') {
            $builder->where('ip_or_segment', (string) $filters['ip_or_segment']);
        }
        if (array_key_exists('disposition', $filters) && (string) $filters['disposition'] !== '') {
            $builder->where('disposition', (string) $filters['disposition']);
        }

        $hasFrom = array_key_exists('from', $filters) && (string) $filters['from'] !== '';
        $hasTo   = array_key_exists('to', $filters)   && (string) $filters['to']   !== '';

        if ($hasFrom) {
            $builder->where('last_seen_at', '>=', (string) $filters['from']);
        }
        if ($hasTo) {
            $builder->where('last_seen_at', '<=', (string) $filters['to']);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('last_seen_at', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::formatRow(...), $rows), 'total' => $total];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatRow(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'type'          => (string) $row['type'],
            'ip_or_segment' => (string) $row['ip_or_segment'],
            'matched_rule'  => (string) $row['matched_rule'],
            'hit_count'     => (int) $row['hit_count'],
            'disposition'   => (string) $row['disposition'],
            'reason'        => (string) $row['reason'],
            'first_seen_at' => (string) $row['first_seen_at'],
            'last_seen_at'  => (string) $row['last_seen_at'],
            'created_at'    => (string) $row['created_at'],
        ];
    }
}
