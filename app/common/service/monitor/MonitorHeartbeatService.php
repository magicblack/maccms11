<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use think\facade\Cache;
use think\facade\Log;
use Throwable;

/**
 * 监控心跳（阶段 18「部署编排」计划任务包 18S，前端缺口 #13）。
 *
 * v10 的监控 cron 探测是"外部请求一个带 token 的 URL 驱动任务执行"
 * （`GET /api.php/monitor/cron?token=...`），v11 不存在这个机制——
 * 定时任务由 scheduler 容器循环调用 `php think schedule:tick`
 * 驱动（阶段 18G），不存在"外部 cron 请求一个 URL"这一环，`cron_token`/
 * `cron_url`/token 重置端点都没有对应物，故不搬（计划原文，详见
 * `docs/contracts/admin-monitor.md`）。
 *
 * 本类只做"心跳"这一件事：`schedule:tick` **每次运行**（不管本轮是否
 * 命中任何定时项）都调用 {@see recordTick()} 把当前时间写入 Valkey；
 * 后台 `GET /admin/monitor/heartbeat` 调用 {@see status()} 只读该状态。
 *
 * ：v10 的监控 cron 旧入口 `api.php/monitor/cron` 在阶段 19L 补回，照 v10 `MonitorCron.php:73-76` 的 `heartbeat`
 * 阶段写心跳（{@see recordCron()}，单独一个键，记录来源）。只用外部 cron 驱动的站点没有 scheduler 心跳，后台按「任一来源
 * 新鲜即正常」判活，两个来源的时间分别返回。
 * 判活阈值 180 秒（scheduler 循环节奏约 60 秒一轮，180 秒 = 3 轮，允许
 * 单轮执行耗时波动，同时足够灵敏地发现"scheduler 容器整体停摆"）。
 *
 * **Valkey 降级语义**（同 `DomainResolver::loadWhitelist()`/阶段 18H
 * 既定做法）：
 * - 写入失败（`recordTick()`）：吞掉异常记日志，**不得影响 `schedule:tick`
 *   本身**——心跳只是可观测性数据，不是任务执行的前置条件。
 * - 读取失败（`status()`）：返回 `last_heartbeat_at=null, alive=null`，
 *   不抛异常、不返回 5xx——`null` 与"读到了但已过期"（`alive=false`）
 *   含义不同，不能合并。
 */
final class MonitorHeartbeatService
{
    private const CACHE_KEY = 'monitor:heartbeat';

    /** ：`api.php/monitor/cron` 旧入口写的心跳（v10 `monitor_state.cron_heartbeat`）。 */
    private const CRON_CACHE_KEY = 'monitor:heartbeat:cron';

    /** 判活阈值（秒）：最近一次心跳距今超过这个值视为"没在跑"。 */
    private const ALIVE_THRESHOLD_SECONDS = 180;

    /** ：v10 `Monitor::HEARTBEAT_DEAD_SEC`（`admin/controller/Monitor.php:30`），{@see legacyStatus()} 用。 */
    public const LEGACY_DEAD_SECONDS = 300;

    /**
     * `schedule:tick` 每次运行都调用。**绝不向外抛异常**——见类文档
     * 「Valkey 降级语义」。
     */
    public function recordTick(int $now): void
    {
        try {
            Cache::store('redis')->set(self::CACHE_KEY, $now);
        } catch (Throwable $e) {
            Log::warning('MonitorHeartbeatService::recordTick() 写入 Valkey 失败，不影响本轮 schedule:tick：' . $e->getMessage());
        }
    }

    /**
     * ：`api.php/monitor/cron` 的 `heartbeat` 阶段调用。失败向上抛，由旧入口记进该阶段的 `errors`（照 v10）。
     */
    public function recordCron(int $now): void
    {
        Cache::store('redis')->set(self::CRON_CACHE_KEY, $now);
    }

    /**
     * ：v10 `heartbeatStatus()` 形状（`admin/controller/Monitor.php:715-724`），给监控首页横幅与实时面板用：
     * `last` 为两个来源中较新的心跳 unix 秒（没有为 0），`age = now - last`（没有为 -1），`alive = last > 0 && age <= 300`。
     * Valkey 读失败时按没有心跳返回（v10 读不到 `monitor_state` 时同样是 0），不抛异常。
     *
     * @return array{last: int, age: int, alive: bool}
     */
    public function legacyStatus(int $now): array
    {
        try {
            $store     = Cache::store('redis');
            $scheduler = $store->get(self::CACHE_KEY);
            $cron      = $store->get(self::CRON_CACHE_KEY);
        } catch (Throwable $e) {
            Log::warning('MonitorHeartbeatService::legacyStatus() 读取 Valkey 失败，按没有心跳返回：' . $e->getMessage());
            $scheduler = $cron = null;
        }
        $last = max((int) ($scheduler ?? 0), (int) ($cron ?? 0));
        $age  = $last > 0 ? $now - $last : -1;

        return ['last' => $last, 'age' => $age, 'alive' => $last > 0 && $age <= self::LEGACY_DEAD_SECONDS];
    }

    /**
     * `last_heartbeat_at`/`alive` 取两个来源中较新的一个：任一来源 ≤ 180 秒即 `alive=true`；两个都没有记录或读取失败为 `null`。
     *
     * @return array{last_heartbeat_at: ?string, alive: ?bool, scheduler_heartbeat_at: ?string, cron_heartbeat_at: ?string}
     */
    public function status(): array
    {
        try {
            $store     = Cache::store('redis');
            $scheduler = $store->get(self::CACHE_KEY);
            $cron      = $store->get(self::CRON_CACHE_KEY);
        } catch (Throwable $e) {
            Log::warning('MonitorHeartbeatService::status() 读取 Valkey 失败，按未知状态返回：' . $e->getMessage());

            return ['last_heartbeat_at' => null, 'alive' => null, 'scheduler_heartbeat_at' => null, 'cron_heartbeat_at' => null];
        }

        $times = array_filter([$scheduler === null ? null : (int) $scheduler, $cron === null ? null : (int) $cron], static fn (?int $t): bool => $t !== null);
        $last  = $times === [] ? null : max($times);

        return [
            'last_heartbeat_at'      => $last      === null ? null : date('Y-m-d H:i:s', $last),
            'alive'                  => $last      === null ? null : (time() - $last) <= self::ALIVE_THRESHOLD_SECONDS,
            'scheduler_heartbeat_at' => $scheduler === null ? null : date('Y-m-d H:i:s', (int) $scheduler),
            'cron_heartbeat_at'      => $cron      === null ? null : date('Y-m-d H:i:s', (int) $cron),
        ];
    }
}
