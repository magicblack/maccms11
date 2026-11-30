<?php

declare(strict_types=1);

namespace app\common\service\monitor;

/**
 * 两次采样做差：CPU 使用率与 MySQL QPS 都靠
 * 累计计数器的差值得到，纯函数、不碰任何外部状态，便于用手算的字面量夹具验证。
 *
 * 一律返回 `null`（而不是 0 或被钳制的值）的情形：没有上一次采样（首次）、计数倒退（重启/回绕）、
 * 累计值模式与上次不同（cgroup v2 `usec` 与 v1 `nsec` 与 host `jiffies` 不可比）、时间差小于 20 秒（差值太小，
 * 抖动占比大）或大于 300 秒（上一次基准已过期，TTL 本来就是 300 秒，这里再判一次防时钟问题）。
 * 使用率超过 105% 视为读错返回 `null`（**不靠钳制掩盖错误**）；100% 到 105% 之间视为计时抖动，钳到 100。
 */
final class ResourceDelta
{
    public const MIN_INTERVAL_SECONDS = 20;
    public const MAX_INTERVAL_SECONDS = 300;

    /** 允许的计时抖动上限（百分比）：超过 100 但不超过本值，钳到 100；再大视为读错。 */
    private const JITTER_CEILING_PERCENT = 105.0;

    /**
     * @param array{mode: string, at: float|int, used: int, total: int|null}|null $previous 上一次的原始累计值
     * @param array{mode: string, at: float|int, used: int, total: int|null}      $current
     * @param float|null                                                          $cores    可用核数（`proc` 模式不需要，由 jiffies 总量自带核数）
     */
    public static function cpuPercent(?array $previous, array $current, ?float $cores): ?float
    {
        $elapsed = self::elapsed($previous, $current);
        if ($previous === null || $elapsed === null || $previous['mode'] !== $current['mode']) {
            return null;
        }
        // 计数倒退时差值为负，算出的使用率为负，由 bound() 统一拒绝（返回 null），这里不再重复判断。
        $used = $current['used'] - $previous['used'];

        if ($current['mode'] === 'proc') {
            $total = ($current['total'] ?? 0) - ($previous['total'] ?? 0);
            if ($total <= 0) {
                return null;
            }
            $percent = $used / $total * 100;
        } else {
            if ($cores === null || $cores <= 0) {
                return null;
            }
            $perSecond = $current['mode'] === 'v2' ? 1_000_000.0 : 1_000_000_000.0;
            $percent   = $used / ($elapsed * $perSecond) / $cores * 100;
        }

        return self::bound($percent);
    }

    /**
     * 累计计数器的每秒速率（MySQL `Questions` 的 QPS）。`$previous`/`$current` 的 `uptime` 用来识别服务重启：
     * 重启后计数器归零，`uptime` 必然变小，此时返回 `null` 且调用方应把当前值存为新基准。
     *
     * @param array{at: float|int, value: int, uptime: int}|null $previous
     * @param array{at: float|int, value: int, uptime: int}      $current
     */
    public static function rate(?array $previous, array $current): ?float
    {
        $elapsed = self::elapsed($previous, $current);
        if ($previous === null || $elapsed === null || $current['uptime'] < $previous['uptime']) {
            return null;
        }
        $delta = $current['value'] - $previous['value'];
        if ($delta < 0) {
            return null;
        }

        return round($delta / $elapsed, 2);
    }

    /**
     * @param array{at: float|int}|null $previous
     * @param array{at: float|int}      $current
     */
    private static function elapsed(?array $previous, array $current): ?float
    {
        if ($previous === null) {
            return null;
        }
        $elapsed = (float) $current['at'] - (float) $previous['at'];

        return $elapsed >= self::MIN_INTERVAL_SECONDS && $elapsed <= self::MAX_INTERVAL_SECONDS ? $elapsed : null;
    }

    private static function bound(float $percent): ?float
    {
        if (!is_finite($percent) || $percent < 0 || $percent > self::JITTER_CEILING_PERCENT) {
            return null;
        }

        return round(min($percent, 100.0), 2);
    }
}
