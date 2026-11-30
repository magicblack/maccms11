<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\service\metric\MetricSeriesService;
use app\common\service\metric\MonitorMetricKeys;
use app\common\util\Clock;
use think\Cache;
use think\facade\Log;
use Throwable;

/**
 * `GET /admin/monitor/live`：实时面板的聚合 KPI。
 *
 * 读 `metric_minute` 的全局 v10 键：负载、内存、CPU 取近 1 小时分钟序列的最后一点；QPS 与错误率按近 300 秒求和；
 * p95 从近 300 秒合并后的直方图估算。结果在 Valkey 共享缓存 {@see CACHE_SECONDS} 秒，多个管理员同时开着实时页也只算一次
 * （v10 `LIVE_CACHE_SEC`）；读写缓存失败时直接计算、不缓存，不抛异常。
 *
 * ：`online`/`pv5m` 不再只取值——同时返回**采样时刻**（分钟桶起点，不是请求时刻）与有效性；超过
 * {@see SAMPLE_MAX_AGE_SECONDS} 或从没有点时为 `null`（前端显示 `--`），新鲜的真实 0 仍是 0。
 * 最新点按分钟指标保留策略查询，所以超过 1 小时但尚未被清理的采样仍保留时刻并标记过期，不会掉成「从未采样」。
 * 别的 KPI 的旧值规则不动。
 */
final class MonitorLiveService
{
    public const CACHE_SECONDS = 5;

    /**
     * 在线/PV 采样新鲜度上限：固定 180 秒的展示阈值，不是「60 秒分钟桶 + 60 秒缓冲 + 120 秒」的算术结论。
     * 它容忍当前分钟桶未结束（≤60 秒）、`stat_pv` 异步缓冲的正常刷写周期（默认 60 秒）和一次分钟漏采；
     * `metric:flush-minute` 的队列延迟没有已证实硬上限，所以不能宣称 180 秒覆盖任意延迟，超过即显示过期并保留最后时刻。
     */
    public const SAMPLE_MAX_AGE_SECONDS = 180;

    private const CACHE_KEY = 'monitor:live';

    /** 其它 KPI 的 1 小时分钟序列；在线/PV 单独走保留策略内的最新点查询，避免 1 小时窗口丢掉过期时刻。 */
    private const KEYS = ['http.req', 'http.5xx', 'sys.load1', 'sys.mem.used_pct', 'sys.cpu.pct'];

    private const SAMPLE_KEYS = ['biz.online', 'biz.pv5m'];

    public function __construct(
        private readonly MetricSeriesService $seriesService,
        private readonly MonitorHeartbeatService $heartbeatService,
        private readonly Cache $cache,
        private readonly Clock $clock,
    ) {
    }

    /** @return array<string, mixed> */
    public function live(): array
    {
        $cacheUsable = true;
        try {
            $cached = $this->cache->store('redis')->get(self::CACHE_KEY);
            if (is_array($cached) && $cached !== []) {
                return $cached;
            }
        } catch (Throwable $e) {
            $cacheUsable = false;
            Log::warning('MonitorLiveService：读实时面板缓存失败，直接计算：' . $e->getMessage());
        }

        $payload = $this->compute();
        if ($cacheUsable) {
            try {
                $this->cache->store('redis')->set(self::CACHE_KEY, $payload, self::CACHE_SECONDS);
            } catch (Throwable $e) {
                Log::warning('MonitorLiveService：写实时面板缓存失败：' . $e->getMessage());
            }
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function compute(): array
    {
        $now    = (int) $this->clock->now();
        $from   = $now - 3600;
        $series = $this->seriesService->minutePoints(self::KEYS, $from, $now);
        $latest = $this->seriesService->latestMinutePoints(self::SAMPLE_KEYS, $now);
        // p95 必须从合并后的直方图算，不能对每分钟的 p95 取平均（v10 注释）。
        $p95 = MonitorMetricKeys::estimatePercentile($this->seriesService->latencyHistogram($now - 300, $now), 0.95);

        $req5m = $this->sumSince($series['http.req'], $now - 300);
        $err5m = $this->sumSince($series['http.5xx'], $now - 300);

        [$online, $onlineAt, $onlineStale] = $this->sampleOf($latest['biz.online'] ?? [], $now);
        [$pv5m, $pv5mAt, $pv5mStale]       = $this->sampleOf($latest['biz.pv5m'] ?? [], $now);

        return [
            'ts'           => $now,
            'online'       => $online,
            'online_at'    => $onlineAt,
            'online_stale' => $onlineStale,
            'pv5m'         => $pv5m,
            'pv5m_at'      => $pv5mAt,
            'pv5m_stale'   => $pv5mStale,
            'online_est'   => false,
            'qps'          => $req5m > 0 ? round($req5m / 300.0, 2) : 0,
            'err_rate'     => $req5m > 0 ? round(100.0 * $err5m / $req5m, 2) : 0,
            'p95_ms'       => $p95 === null ? null : round($p95['value'], 0),
            'p95_clamped'  => $p95 !== null && $p95['clamped'],
            'load1'        => $this->lastOf($series['sys.load1']),
            'mem_pct'      => $this->lastOf($series['sys.mem.used_pct']),
            'cpu_pct'      => $this->lastOf($series['sys.cpu.pct']),
            'spark'        => [
                'req'  => $this->sparkOf($series['http.req'], $from, $now),
                'cpu'  => $this->sparkOf($series['sys.cpu.pct'], $from, $now),
                'mem'  => $this->sparkOf($series['sys.mem.used_pct'], $from, $now),
                'load' => $this->sparkOf($series['sys.load1'], $from, $now),
            ],
            'heartbeat' => $this->heartbeatService->legacyStatus($now),
        ];
    }

    /**
     * ：`biz.online`/`biz.pv5m` 这类「采样计数」的取值 + 采样时刻 + 有效性。
     *
     * 采样时刻取保留策略内**最新点的键**（`bucket_start`），不是请求时刻；`ts` 变了采样时刻也不会变。没有点时值为
     * `null`、时刻为 `null`，不能当 0（采不到与真实 0 必须能区分）；有点但超过 {@see SAMPLE_MAX_AGE_SECONDS} 时
     * 值置 `null` 但保留采样时刻，供页面提示「最后采样 HH:mm」，绝不拿旧数冒充当前值。
     *
     * @param array<int, float> $points 已按时间升序（键为分钟桶起点）
     *
     * @return array{0: int|null, 1: int|null, 2: bool} [值, 采样时刻, 是否不可用]
     */
    private function sampleOf(array $points, int $now): array
    {
        $at = array_key_last($points);
        if ($at === null) {
            return [null, null, true];
        }
        if ($now - $at > self::SAMPLE_MAX_AGE_SECONDS) {
            return [null, $at, true];
        }

        return [(int) $points[$at], $at, false];
    }

    /** @param array<int, float> $points */
    private function sumSince(array $points, int $since): float
    {
        $sum = 0.0;
        foreach ($points as $t => $v) {
            if ($t >= $since) {
                $sum += $v;
            }
        }

        return $sum;
    }

    /**
     * v10 `lastOf()`：时间最晚的点。**没有点返回 `null` 而不是 0**：采不到与真的 0% 必须能区分，
     * 前端 `v()` 只把 `null` 画成 `--`。在线/PV 不走这里，由 {@see sampleOf()} 单独处理「无点/过期/真实 0」。
     *
     * @param array<int, float> $points 已按时间升序
     */
    private function lastOf(array $points): ?float
    {
        return $points === [] ? null : (float) end($points);
    }

    /**
     * v10 `sparkOf()`：按分钟对齐的列式数据，缺点为 null（断线即断线）。
     *
     * @param array<int, float> $points
     *
     * @return array{0: list<int>, 1: list<float|null>}
     */
    private function sparkOf(array $points, int $from, int $to): array
    {
        $axis = [];
        $vals = [];
        for ($t = intdiv($from, 60) * 60; $t <= $to; $t += 60) {
            $axis[] = $t;
            $vals[] = $points[$t] ?? null;
        }

        return [$axis, $vals];
    }
}
