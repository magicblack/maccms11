<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use Throwable;

/**
 * v10 监控键的节点级采集：系统负载、内存与 swap、磁盘、
 * 开机时长、PHP-FPM、OPcache。`sys.cpu.pct` 的做差结果由 `ResourceSampler` 传入；**口径是宿主** `/proc/stat`（：
 * 与同页的 `sys.mem.*`、`sys.load*` 一致；v10 用 cgroup 是因为它在 FPM worker 里执行，v11 的 scheduler 容器代表不了站点负载）。
 *
 * 照 v10 铁律：每一项独立 try，任何一项失败都不影响其它项；拿不到的指标**不写行**（稀疏即语义），原因进 `skipped`，
 * 键名与英文原因照 v10。返回的 `metrics` 是 `MetricsService::recordMany()` 的入参形状（`['g', metric, tag, value]`）。
 */
final class V10MetricCollector
{
    public function __construct(
        private readonly ProcFileReader $reader,
        private readonly ResourceRuntime $runtime,
        private readonly MonitorProbeRuntime $probe,
    ) {
    }

    /**
     * @param array<int, string> $extraMounts `monitor.resource_disk_paths`（v10 `disk_mounts`），`/` 恒在第一个
     * @param bool               $cpuCounted  能读到宿主 `/proc/stat` 累计计数器（读不到时 `skipped` 写明原因）
     *
     * @return array{metrics: list<array{0: string, 1: string, 2: string, 3: float}>, skipped: array<string, string>}
     */
    public function collect(?float $cpuPercent, bool $cpuCounted, array $extraMounts): array
    {
        $metrics = [];
        $skipped = [];

        if ($cpuPercent !== null) {
            $metrics[] = ['g', 'sys.cpu.pct', '', round($cpuPercent, 2)];
        } else {
            // 原因字符串照 v10 `MonitorCollector.php`（review P1：改字符串会让既有 Unit 断言与 v10 口径脱钩）。
            $skipped['sys.cpu'] = $cpuCounted ? 'first sample, need one more interval' : 'no /proc/stat and no cgroup cpu accounting';
        }
        // 闭包必须按引用捕获 `$metrics`/`$skipped`：箭头函数按值捕获，写进去的全落在副本上。
        $this->attempt('sys.load', $skipped, function () use (&$metrics, &$skipped): void {
            $this->load($metrics, $skipped);
        });
        $this->attempt('sys.mem', $skipped, function () use (&$metrics, &$skipped): void {
            $this->memory($metrics, $skipped);
        });
        $this->attempt('sys.disk', $skipped, function () use (&$metrics, &$skipped, $extraMounts): void {
            $this->disk($metrics, $skipped, $extraMounts);
        });
        $this->attempt('sys.uptime', $skipped, function () use (&$metrics, &$skipped): void {
            $this->uptime($metrics, $skipped);
        });
        $this->attempt('php.fpm', $skipped, function () use (&$metrics, &$skipped): void {
            $this->fpm($metrics, $skipped);
        });
        $this->attempt('php.opcache', $skipped, function () use (&$metrics, &$skipped): void {
            $this->opcache($metrics, $skipped);
        });

        return ['metrics' => $metrics, 'skipped' => $skipped];
    }

    /**
     * 解析 `/proc/meminfo`（v10 `parseMemInfo()`，`:326-361`）：老内核没有 `MemAvailable` 时退回 `MemFree`。纯函数，供单测。
     *
     * @return array{total_kb: int, avail_kb: int, swap_total_kb?: int, swap_free_kb?: int}|null
     */
    public static function parseMemInfo(string $content): ?array
    {
        $want = ['MemTotal' => 'total_kb', 'MemAvailable' => 'avail_kb', 'MemFree' => 'free_kb', 'SwapTotal' => 'swap_total_kb', 'SwapFree' => 'swap_free_kb'];
        $out  = [];
        foreach (explode("\n", $content) as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $name = trim(substr($line, 0, $pos));
            if (isset($want[$name]) && preg_match('/(\d+)/', substr($line, $pos + 1), $m) === 1) {
                $out[$want[$name]] = (int) $m[1];
            }
        }
        if (($out['total_kb'] ?? 0) <= 0) {
            return null;
        }
        if (!isset($out['avail_kb']) && isset($out['free_kb'])) {
            $out['avail_kb'] = $out['free_kb'];
        }
        if (!isset($out['avail_kb'])) {
            return null;
        }
        unset($out['free_kb']);

        /** @var array{total_kb: int, avail_kb: int, swap_total_kb?: int, swap_free_kb?: int} $out */
        return $out;
    }

    /**
     * @param array<string, string>  $skipped
     * @param callable(): void        $fn
     */
    private function attempt(string $key, array &$skipped, callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            $skipped[$key] = 'error: ' . $e->getMessage();
        }
    }

    /**
     * v10 `collectLoad()`（`:301-317`）。
     *
     * @param list<array{0: string, 1: string, 2: string, 3: float}> $metrics
     * @param array<string, string>                                     $skipped
     */
    private function load(array &$metrics, array &$skipped): void
    {
        $load = $this->probe->loadavg();
        if ($load === null) {
            $skipped['sys.load'] = 'sys_getloadavg() unavailable';

            return;
        }
        if (!is_array($load) || count($load) < 3) {
            $skipped['sys.load'] = 'sys_getloadavg() returned unexpected value';

            return;
        }
        $load = array_values($load);
        foreach (['sys.load1', 'sys.load5', 'sys.load15'] as $i => $key) {
            $metrics[] = ['g', $key, '', round((float) $load[$i], 2)];
        }
    }

    /**
     * v10 `collectMemory()`（`:363-389`）：swap 总量为 0 时不写 `sys.swap.used_pct`。
     *
     * @param list<array{0: string, 1: string, 2: string, 3: float}> $metrics
     * @param array<string, string>                                     $skipped
     */
    private function memory(array &$metrics, array &$skipped): void
    {
        $mem = self::parseMemInfo($this->reader->read('/proc/meminfo') ?? '');
        if ($mem === null) {
            $skipped['sys.mem'] = '/proc/meminfo unreadable or unparsable';

            return;
        }
        $total     = $mem['total_kb'];
        $avail     = $mem['avail_kb'];
        $metrics[] = ['g', 'sys.mem.used_pct', '', round(100.0 * ($total - $avail) / $total, 2)];
        $metrics[] = ['g', 'sys.mem.avail_mb', '', round($avail / 1024.0, 2)];

        $swapTotal = $mem['swap_total_kb'] ?? 0;
        if ($swapTotal > 0) {
            $swapFree  = $mem['swap_free_kb'] ?? $swapTotal;
            $metrics[] = ['g', 'sys.swap.used_pct', '', round(100.0 * ($swapTotal - $swapFree) / $swapTotal, 2)];
        }
    }

    /**
     * v10 `collectDisk()`/`diskMounts()`（`:391-439`）：`/` 加站长配置的绝对路径，去重；`|` 是指标键的维度分隔符，含 `|` 的路径不采。
     *
     * @param list<array{0: string, 1: string, 2: string, 3: float}> $metrics
     * @param array<string, string>                                     $skipped
     * @param array<int, string>                                        $extraMounts
     */
    private function disk(array &$metrics, array &$skipped, array $extraMounts): void
    {
        $mounts = ['/'];
        foreach ($extraMounts as $one) {
            $one = trim($one);
            if ($one !== '' && str_starts_with($one, '/') && !str_contains($one, '|')) {
                $mounts[] = $one;
            }
        }
        foreach (array_values(array_unique($mounts)) as $mount) {
            $free  = $this->runtime->diskFree($mount);
            $total = $this->runtime->diskTotal($mount);
            if ($free === false || $total === false || $total <= 0) {
                $skipped['sys.disk|' . $mount] = 'unreadable (open_basedir?)';

                continue;
            }
            $metrics[] = ['g', 'sys.disk.used_pct', $mount, round(100.0 * ($total - $free) / $total, 2)];
            $metrics[] = ['g', 'sys.disk.free_mb', $mount, round($free / 1048576.0, 2)];
        }
    }

    /**
     * v10 `collectUptime()`（`:441-453`）。
     *
     * @param list<array{0: string, 1: string, 2: string, 3: float}> $metrics
     * @param array<string, string>                                     $skipped
     */
    private function uptime(array &$metrics, array &$skipped): void
    {
        $raw = $this->reader->read('/proc/uptime');
        if ($raw === null || preg_match('/^([\d.]+)/', trim($raw), $m) !== 1) {
            $skipped['sys.uptime'] = '/proc/uptime unreadable';

            return;
        }
        $metrics[] = ['g', 'sys.uptime_sec', '', round((float) $m[1], 0)];
    }

    /**
     * v10 `collectFpm()`（`:459-485`）。
     *
     * @param list<array{0: string, 1: string, 2: string, 3: float}> $metrics
     * @param array<string, string>                                     $skipped
     */
    private function fpm(array &$metrics, array &$skipped): void
    {
        $st = $this->probe->fpmStatus();
        if ($st === null) {
            $skipped['php.fpm'] = 'fpm_get_status() unavailable (not running under PHP-FPM)';

            return;
        }
        if (!is_array($st)) {
            $skipped['php.fpm'] = 'fpm_get_status() returned false (pm.status_path not configured?)';

            return;
        }
        $map = [
            'active-processes'     => 'php.fpm.active',
            'idle-processes'       => 'php.fpm.idle',
            'listen-queue'         => 'php.fpm.queue',
            'max-children-reached' => 'php.fpm.max_children_reached',
            'slow-requests'        => 'php.fpm.slow_req',
        ];
        foreach ($map as $src => $key) {
            if (isset($st[$src]) && is_numeric($st[$src])) {
                $metrics[] = ['g', $key, '', (float) $st[$src]];
            }
        }
    }

    /**
     * v10 `collectOpcache()`（`:487-521`）。
     *
     * @param list<array{0: string, 1: string, 2: string, 3: float}> $metrics
     * @param array<string, string>                                     $skipped
     */
    private function opcache(array &$metrics, array &$skipped): void
    {
        $st = $this->probe->opcacheStatus();
        if ($st === null) {
            $skipped['php.opcache'] = 'opcache_get_status() unavailable';

            return;
        }
        if (!is_array($st) || empty($st['opcache_enabled'])) {
            $skipped['php.opcache'] = 'opcache disabled or restricted (opcache.restrict_api?)';

            return;
        }
        $hit = $st['opcache_statistics']['opcache_hit_rate'] ?? null;
        if (is_numeric($hit)) {
            $metrics[] = ['g', 'php.opcache.hit_pct', '', round((float) $hit, 2)];
        }
        $used = $st['memory_usage']['used_memory'] ?? null;
        $free = $st['memory_usage']['free_memory'] ?? null;
        if (is_numeric($used) && is_numeric($free) && (float) $used + (float) $free > 0) {
            $metrics[] = ['g', 'php.opcache.mem_used_pct', '', round(100.0 * (float) $used / ((float) $used + (float) $free), 2)];
        }
    }
}
