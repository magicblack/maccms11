<?php

declare(strict_types=1);

namespace app\common\service\metric;

use InvalidArgumentException;
use think\facade\Db;

/**
 * `php think metric:prune [--days=N]` 的业务逻辑（阶段 17「监控与安全」
 * 计划任务包 17B，取舍 3/8：「保留期下限不可为 0」）。只清理
 * `metric_hour`（小时粒度明细）；`metric_day` 长期保留，不在本类清理
 * 范围内（同 `stat_day` 既定口径，见该迁移类文档）。
 *
 * **`--days` 下限是 1，不是 0**，写法与既定先例
 * `app\common\service\analytics\StatPruneService` 完全一致：`--days=0`
 * 是非法输入（`InvalidArgumentException`），与负数、超上界同一处理
 * 方式，不是"不清理"的哨兵值。
 */
final class MetricPruneService
{
    public const DEFAULT_DAYS = 90;
    public const MIN_DAYS     = 1;
    public const MAX_DAYS     = 3650;

    /**
     * @return array{metric_hour: int}
     *
     * @throws InvalidArgumentException 保留天数越界（下限 1，不是 0）
     */
    public function prune(int $days): array
    {
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException(sprintf(
                '--days 必须是 %d-%d 之间的整数（取舍 3/8：指标聚合保留期下限不可为 0）',
                self::MIN_DAYS,
                self::MAX_DAYS,
            ));
        }

        $threshold = date('Y-m-d H:i:s', time() - $days * 86400);

        $deleted = Db::name('metric_hour')->where('bucket_start', '<', $threshold)->delete();

        return ['metric_hour' => $deleted];
    }

    /** ：分钟粒度保留天数范围 = v10 `retain_min_days` 后台钳制（`admin/controller/Monitor.php:296-297`）。 */
    public const MINUTE_MIN_DAYS = 1;
    public const MINUTE_MAX_DAYS = 14;

    /**
     * ：清理 `metric_minute` 早于 `$days` 天的行（v10 `MonitorMetric::purge()` 的分钟表部分）。下限 1，同 `prune()` 的理由：
     * 0 或负数会让阈值落到当下或未来，`DELETE WHERE bucket_start < 阈值` 等于清空整张表。
     *
     * @throws InvalidArgumentException 保留天数越界
     */
    public function pruneMinutes(int $days): int
    {
        if ($days < self::MINUTE_MIN_DAYS || $days > self::MINUTE_MAX_DAYS) {
            throw new InvalidArgumentException(sprintf('分钟指标保留天数必须是 %d-%d 之间的整数', self::MINUTE_MIN_DAYS, self::MINUTE_MAX_DAYS));
        }

        return (int) Db::name('metric_minute')->where('bucket_start', '<', date('Y-m-d H:i:s', time() - $days * 86400))->delete();
    }
}
