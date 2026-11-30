<?php

declare(strict_types=1);

namespace app\common\service\alert;

use InvalidArgumentException;
use think\facade\Db;

/**
 * `php think alert:prune [--days=N]` 的业务逻辑（阶段 17「监控与安全」
 * 计划任务包 17C，取舍 8：「保留期下限不可为 0」）。清理超过保留天数的
 * `alert_event`；`alert_rule`（规则本身）不在本命令清理范围内——规则是
 * 配置，不是需要按时间滚动清理的日志/事件表。
 *
 * 写法与既定先例 `app\common\service\metric\MetricPruneService`/
 * `app\common\service\analytics\StatPruneService` 完全一致：`--days`
 * 下限是 1，不是 0，`--days=0` 是非法输入（`InvalidArgumentException`），
 * 不是"不清理"的哨兵值；上限 3650 防溢出（负数/超大天数会让阈值落到
 * 未来，`DELETE WHERE created_at < 未来时刻` 等于清空整张表，见
 * `~/.claude/`「形态一」教训，本类用范围钳制正面挡住这个输入）。
 */
final class AlertPruneService
{
    public const DEFAULT_DAYS = 180;
    public const MIN_DAYS     = 1;
    public const MAX_DAYS     = 3650;

    /**
     * @return array{alert_event: int}
     *
     * @throws InvalidArgumentException 保留天数越界（下限 1，不是 0）
     */
    public function prune(int $days): array
    {
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException(sprintf(
                '--days 必须是 %d-%d 之间的整数（取舍 8：告警事件保留期下限不可为 0）',
                self::MIN_DAYS,
                self::MAX_DAYS,
            ));
        }

        $threshold = date('Y-m-d H:i:s', time() - $days * 86400);

        $deleted = Db::name('alert_event')->where('created_at', '<', $threshold)->delete();

        return ['alert_event' => $deleted];
    }
}
