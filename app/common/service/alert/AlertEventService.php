<?php

declare(strict_types=1);

namespace app\common\service\alert;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * 告警事件列表与确认。
 * 事件由 {@see AlertEvaluateService} 写：一条事件一行，触发到恢复原地更新；规则删除后历史仍以 `rule_name` 快照显示。
 */
final class AlertEventService
{
    /** @var list<string> v10 `event_status` 1/2/3 */
    public const STATUSES = ['triggered', 'recovered', 'acknowledged'];

    /**
     * v10 `event_ack()`：只把「触发中」改成「已确认」（人已看到，问题还没解决）；其它状态原样返回。事件仍是活跃的（`end_ts=0`），
     * 条件消失后照常判恢复。
     *
     * @return array<string, mixed>
     */
    public function acknowledge(int $id): array
    {
        $this->findRawOrFail($id);
        Db::name('alert_event')->where('id', $id)->where('status', 'triggered')->update(['status' => 'acknowledged']);

        return self::format($this->findRawOrFail($id));
    }

    /**
     * v10 `event()`：按开始时间倒序，可按状态筛选；v11 另可按规则筛选。
     *
     * @param array<string, mixed> $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(array $filters, int $page, int $perPage): array
    {
        $builder = Db::name('alert_event');

        if (array_key_exists('alert_rule_id', $filters)) {
            $builder->where('alert_rule_id', (int) $filters['alert_rule_id']);
        }
        if (array_key_exists('status', $filters) && (string) $filters['status'] !== '') {
            $builder->where('status', (string) $filters['status']);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('start_ts', 'desc')->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::format(...), $rows), 'total' => $total];
    }

    /** @return array<string, mixed> */
    private function findRawOrFail(int $id): array
    {
        $row = Db::name('alert_event')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'alert_rule_id' => (int) $row['alert_rule_id'],
            'rule_name'     => (string) $row['rule_name'],
            'metric'        => (string) $row['metric'],
            'severity'      => (int) $row['severity'],
            'status'        => (string) $row['status'],
            'value'         => (float) $row['value'],
            'baseline'      => (float) $row['baseline'],
            'threshold'     => (float) $row['threshold'],
            'summary'       => (string) $row['summary'],
            'start_ts'      => (int) $row['start_ts'],
            'last_ts'       => (int) $row['last_ts'],
            'end_ts'        => (int) $row['end_ts'],
            'notify_ts'     => (int) $row['notify_ts'],
            'notify_cnt'    => (int) $row['notify_cnt'],
            'notify_result' => (string) $row['notify_result'],
            'created_at'    => $row['created_at'],
        ];
    }
}
