<?php

declare(strict_types=1);

namespace app\common\service\security;

use app\common\util\Clock;
use InvalidArgumentException;
use think\facade\Db;

/**
 * `php think security:prune [--days=N]` 的业务逻辑（阶段 17「监控与
 * 安全」计划任务包 17D，取舍 8：「保留期下限不可为 0」）。
 *
 * 一条命令清理两张表，保留窗口按各自 `created_at` 计算：
 * - `access_anomaly`：全部超龄行直接清理——检测事件是诊断性数据，
 *   过期后没有需要长期保留的理由。
 * - `ip_block`：**只清理已经失效的行**（`revoked_at IS NOT NULL` 或
 *   `expires_at` 已过期）且超龄；仍然生效中的封禁无论创建了多久都
 *   不会被清理——这条命令绝不能删掉一条还在保护站点的封禁记录。
 *
 * `--days` 下限 1、上限 3650，同 `MetricPruneService`/`StatPruneService`
 * 既定口径，`--days=0` 是非法输入，不是"不清理"的哨兵值。
 *
 * ：不传 `--days` 时 `access_anomaly` 按 `security.anomaly_retain_days`（v10 `retain_access_days`，出厂 30）
 * 清理，读取后照 v10 `AbnormalAccessDetector::purge()` 钳到 1..365（直接写库的越界值也不会变成"未来阈值"清空整张表）；
 * `ip_block` 仍按 {@see self::DEFAULT_DAYS}。
 *
 * ：`monitor_abnormal_access`（IP×分钟聚合）与 `access_anomaly` 同一保留天数（v10 `retain_access_days` 管的就是这张表，
 * `AbnormalAccessDetector::purge()` 按 `stat_min` 删）。
 */
final class SecurityPruneService
{
    public const DEFAULT_DAYS = 90;
    public const MIN_DAYS     = 1;
    public const MAX_DAYS     = 3650;

    public function __construct(private readonly Clock $clock)
    {
    }

    /**
     * @param int|null $anomalyDays `access_anomaly` 单独的保留天数（不传 `--days` 时取 `security.anomaly_retain_days`），钳到 1..365；null 同 `$days`
     *
     * @return array{access_anomaly: int, ip_block: int, monitor_abnormal_access: int}
     *
     * @throws InvalidArgumentException 保留天数越界（下限 1，不是 0）
     */
    public function prune(int $days, ?int $anomalyDays = null): array
    {
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException(sprintf(
                '--days 必须是 %d-%d 之间的整数（取舍 8：保留期下限不可为 0）',
                self::MIN_DAYS,
                self::MAX_DAYS,
            ));
        }

        $now       = (int) $this->clock->now();
        $threshold = date('Y-m-d H:i:s', $now - $days * 86400);
        $nowStr    = date('Y-m-d H:i:s', $now);

        $anomalyThreshold = $anomalyDays === null ? $threshold : date('Y-m-d H:i:s', $now - min(365, max(1, $anomalyDays)) * 86400);
        $anomalyDeleted   = Db::name('access_anomaly')->where('created_at', '<', $anomalyThreshold)->delete();
        $abnormalDeleted  = Db::name('monitor_abnormal_access')->where('stat_min', '<', strtotime($anomalyThreshold))->delete();

        $blockDeleted = Db::name('ip_block')
            ->where('created_at', '<', $threshold)
            ->where(function ($q) use ($nowStr) {
                $q->whereNotNull('revoked_at')->whereOr('expires_at', '<', $nowStr);
            })
            ->delete();

        return ['access_anomaly' => $anomalyDeleted, 'ip_block' => $blockDeleted, 'monitor_abnormal_access' => $abnormalDeleted];
    }
}
