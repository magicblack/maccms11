<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\util\Clock;
use app\common\util\NodeIdentity;
use Closure;
use Throwable;

final class HostResourceProbe
{
    public function __construct(
        private readonly ProcFileReader $reader,
        private readonly ResourceRuntime $runtime,
        private readonly NodeIdentity $identity,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array{scope?: string, paths?: array<int, string>} $options
     *
     * @return array<string, mixed>
     */
    public function snapshot(array $options = []): array
    {
        $environment = $this->environment($options['scope'] ?? 'auto');
        $container   = $environment === 'container';
        $supported   = $environment                                                   !== 'unsupported';
        $v2          = $container && $this->read('/sys/fs/cgroup/cgroup.controllers') !== null;
        $scope       = $container ? 'container' : 'host';
        $source      = $container ? ($v2 ? 'cgroup-v2' : 'cgroup-v1') : 'proc';
        $node        = $this->identity->id();
        if ($container && preg_match('~/containers/([a-fA-F0-9]{64})/hostname(?:\s|$)~', $this->read('/proc/self/mountinfo') ?? '', $matches) === 1) {
            $node .= '#' . substr($matches[1], 0, 8);
        }
        $time   = date('Y-m-d H:i:s', (int) $this->clock->now());
        $role   = $this->attempt(fn () => $this->runtime->role());
        $memory = $supported ? $this->memory($container, $v2) : $this->emptyMemory();
        $load   = $supported ? $this->load() : [null, null, null];

        return [
            'generated_at' => $time,
            'nodes'        => [[
                'node'         => $node,
                'role'         => in_array($role, ['web', 'queue', 'scheduler'], true) ? $role : 'web',
                'environment'  => $environment,
                'collected_at' => $time,
                'stale'        => false,
                'cpu'          => ['percent' => null, 'cores' => $supported ? $this->cores($container, $v2) : null, 'scope' => $scope, 'source' => $source],
                'memory'       => $memory + ['scope' => $scope, 'source' => $source],
                'load'         => ['load1' => $load[0], 'load5' => $load[1], 'load15' => $load[2], 'scope' => 'host'],
                'disks'        => $this->disks($options['paths'] ?? [], $supported),
                'php'          => [
                    'memory_bytes' => $supported ? $this->attempt(fn () => $this->runtime->memory()) : null,
                    'peak_bytes'   => $supported ? $this->attempt(fn () => $this->runtime->peakMemory()) : null,
                    'opcache'      => $supported ? $this->opcache() : null,
                ],
            ]],
            'services' => ['mysql' => null, 'valkey' => null],
        ];
    }

    /**
     * 原始 CPU 累计计数器：cgroup v2 `cpu.stat` 的 `usage_usec`（微秒）、
     * cgroup v1 `cpuacct.usage`（纳秒）、host `/proc/stat` 首行 jiffies（`used` = 非空闲、`total` = 全部）。
     * 读不到或格式异常返回 `null`，不抛异常；`mode` 区分三种不可互比的口径。
     *
     * @param array{scope?: string, paths?: array<int, string>} $options
     *
     * @return array{mode: string, used: int, total: int|null, cores: float|null}|null
     */
    public function cpuCounter(array $options = []): ?array
    {
        $environment = $this->environment($options['scope'] ?? 'auto');
        if ($environment === 'unsupported') {
            return null;
        }
        $container = $environment === 'container';
        $v2        = $container && $this->read('/sys/fs/cgroup/cgroup.controllers') !== null;
        $cores     = $this->cores($container, $v2);

        if (!$container) {
            return $this->hostCpuCounter();
        }

        if ($v2) {
            $used = $this->statValue($this->read('/sys/fs/cgroup/cpu.stat'), 'usage_usec');

            return $used === null ? null : ['mode' => 'v2', 'used' => $used, 'total' => null, 'cores' => $cores];
        }
        $used = self::unsigned(trim($this->read('/sys/fs/cgroup/cpuacct/cpuacct.usage') ?? $this->read('/sys/fs/cgroup/cpu/cpuacct.usage') ?? ''));

        return $used === null ? null : ['mode' => 'v1', 'used' => $used, 'total' => null, 'cores' => $cores];
    }

    /**
     * 宿主 CPU 累计计数器：**始终**读 `/proc/stat` 首行，容器内该文件也是宿主累计值（不受 cgroup namespace 影响）。
     * 供 `sys.cpu.pct` 使用，与 `sys.mem.*`/`sys.load*` 的宿主口径一致；节点级 `host_cpu_percent` 仍用 {@see self::cpuCounter()}
     * 的 cgroup 口径。两套基准在 `ResourceStateStore` 里分开存，互不覆盖。
     *
     * @return array{mode: string, used: int, total: int|null, cores: float|null}|null
     */
    public function hostCpuCounter(): ?array
    {
        $line   = strtok($this->read('/proc/stat') ?? '', "\n");
        $fields = $line === false ? [] : preg_split('/\s+/', trim($line));
        if ($fields === false || ($fields[0] ?? '') !== 'cpu' || count($fields) < 9) {
            return null;
        }
        $values = [];
        foreach (array_slice($fields, 1, 8) as $field) {
            $value = self::unsigned($field);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }
        $total = array_sum($values);
        $idle  = $values[3] + $values[4];

        return ['mode' => 'proc', 'used' => $total - $idle, 'total' => $total, 'cores' => $this->processorCount()];
    }

    private function environment(string $scope): string
    {
        if ($this->attempt(fn () => $this->runtime->osFamily()) !== 'Linux') {
            return 'unsupported';
        }
        if (in_array($scope, ['host', 'container'], true)) {
            return $scope;
        }
        if ($this->read('/.dockerenv') !== null) {
            return 'container';
        }
        if ($this->read('/run/.containerenv') !== null) {
            return 'container';
        }
        if (preg_match('/docker|kubepods|containerd|lxc/i', $this->read('/proc/1/cgroup') ?? '') === 1) {
            return 'container';
        }
        if ($this->read('/sys/fs/cgroup/cgroup.controllers') !== null) {
            foreach (explode("\n", $this->read('/proc/self/mountinfo') ?? '') as $line) {
                $parts  = explode(' - ', $line, 2);
                $fields = preg_split('/\s+/', $parts[0]);
                if (($fields[4] ?? '') === '/' && str_starts_with($parts[1] ?? '', 'overlay ')) {
                    return 'container';
                }
            }
        }

        return 'host';
    }

    private function cores(bool $container, bool $v2): ?float
    {
        if (!$container) {
            return $this->processorCount();
        }
        if ($v2) {
            $parts = preg_split('/\s+/', trim($this->read('/sys/fs/cgroup/cpu.max') ?? ''));
            if ($parts === false || count($parts) !== 2) {
                return null;
            }
            $quota     = $parts[0];
            $period    = self::unsigned($parts[1]);
            $unlimited = $quota === 'max';
        } else {
            $quota     = trim($this->read('/sys/fs/cgroup/cpu/cpu.cfs_quota_us') ?? '');
            $period    = self::unsigned(trim($this->read('/sys/fs/cgroup/cpu/cpu.cfs_period_us') ?? ''));
            $unlimited = $quota === '-1';
        }
        if ($period === null || $period <= 0) {
            return null;
        }
        if ($unlimited) {
            return $this->processorCount();
        }
        $value = self::unsigned($quota);

        return $value !== null && $value > 0 ? round($value / $period, 2) : null;
    }

    private function processorCount(): ?float
    {
        $content = $this->read('/proc/cpuinfo');
        if ($content === null) {
            return null;
        }
        $count = preg_match_all('/^processor\s*:\s*\d+\s*$/m', $content);

        return $count > 0 ? (float) $count : null;
    }

    /** @return array{used_bytes: ?int, limit_bytes: ?int, percent: ?float} */
    private function memory(bool $container, bool $v2): array
    {
        if (!$container) {
            $host = $this->hostMemory();
            if ($host === null) {
                return $this->emptyMemory();
            }
            [$total, $available] = $host;

            return ['used_bytes' => $total - $available, 'limit_bytes' => $total, 'percent' => round(($total - $available) / $total * 100, 2)];
        }
        $base      = $v2 ? '/sys/fs/cgroup/' : '/sys/fs/cgroup/memory/';
        $current   = self::unsigned(trim($this->read($base . ($v2 ? 'memory.current' : 'memory.usage_in_bytes')) ?? ''));
        $rawLimit  = trim($this->read($base . ($v2 ? 'memory.max' : 'memory.limit_in_bytes')) ?? '');
        $limit     = self::unsigned($rawLimit);
        $unlimited = $v2 ? $rawLimit === 'max' : ($limit !== null && $limit >= 1152921504606846976);
        if ($current === null || (!$unlimited && ($limit === null || $limit <= 0))) {
            return $this->emptyMemory();
        }
        $stat     = $this->read($base . 'memory.stat');
        $inactive = $this->statValue($stat, $v2 ? 'inactive_file' : 'total_inactive_file');
        if (!$v2 && !preg_match('/^total_inactive_file(?:\s|$)/m', $stat ?? '')) {
            $inactive = $this->statValue($stat, 'inactive_file');
        }
        if ($inactive === null || $inactive > $current) {
            return $this->emptyMemory();
        }
        $used        = $current - $inactive;
        $denominator = $unlimited ? ($this->hostMemory()[0] ?? null) : $limit;
        if ($denominator === null || $denominator <= 0 || $used > $denominator) {
            return $this->emptyMemory();
        }

        return ['used_bytes' => $used, 'limit_bytes' => $unlimited ? null : $limit, 'percent' => round($used / $denominator * 100, 2)];
    }

    /** @return array{int, int}|null */
    private function hostMemory(): ?array
    {
        $content = $this->read('/proc/meminfo') ?? '';
        if (preg_match('/^MemTotal:\s+(\d+)\s+kB\s*$/m', $content, $totalMatch)            !== 1
            || preg_match('/^MemAvailable:\s+(\d+)\s+kB\s*$/m', $content, $availableMatch) !== 1) {
            return null;
        }
        $total     = self::unsigned($totalMatch[1]);
        $available = self::unsigned($availableMatch[1]);
        if ($total === null || $available === null || $total <= 0 || $available > $total || $total > intdiv(PHP_INT_MAX, 1024)) {
            return null;
        }

        return [$total * 1024, $available * 1024];
    }

    private function statValue(?string $content, string $key): ?int
    {
        if ($content === null || preg_match('/^' . preg_quote($key, '/') . '\s+(\S+)\s*$/m', $content, $matches) !== 1) {
            return null;
        }

        return self::unsigned($matches[1]);
    }

    /** @return array{used_bytes: null, limit_bytes: null, percent: null} */
    private function emptyMemory(): array
    {
        return ['used_bytes' => null, 'limit_bytes' => null, 'percent' => null];
    }

    /** @return array{?float, ?float, ?float} */
    private function load(): array
    {
        $parts  = preg_split('/\s+/', trim($this->read('/proc/loadavg') ?? ''));
        $result = [];
        foreach ([0, 1, 2] as $index) {
            $raw      = $parts[$index] ?? '';
            $value    = preg_match('/^\d+(?:\.\d+)?$/D', $raw) === 1 ? (float) $raw : null;
            $result[] = $value !== null && is_finite($value) ? $value : null;
        }

        return [$result[0], $result[1], $result[2]];
    }

    /**
     * @param array<int, string> $paths
     *
     * @return array<int, array{path: string, used_bytes: ?int, total_bytes: ?int, percent: ?float}>
     */
    private function disks(array $paths, bool $supported): array
    {
        $targets = [];
        if ($paths === []) {
            $targets = [
                ['runtime', $this->attempt(fn () => $this->runtime->runtimePath())],
                ['temp', $this->attempt(fn () => $this->runtime->temporaryPath())],
            ];
        } else {
            foreach ($paths as $path) {
                $targets[] = [$path, $path];
            }
        }
        $result = [];
        foreach ($targets as [$label, $path]) {
            $total = $supported                           && is_string($path) ? $this->attempt(fn () => $this->runtime->diskTotal($path)) : null;
            $free  = $supported                           && is_string($path) ? $this->attempt(fn () => $this->runtime->diskFree($path)) : null;
            $valid = (is_int($total) || is_float($total)) && (is_int($free) || is_float($free))
                                                          && is_finite((float) $total) && is_finite((float) $free)
                                                          && $total > 0 && $total < PHP_INT_MAX && $free >= 0 && $free <= $total;
            $result[] = [
                'path'        => $label,
                'used_bytes'  => $valid ? (int) ($total - $free) : null,
                'total_bytes' => $valid ? (int) $total : null,
                'percent'     => $valid ? round(($total - $free) / $total * 100, 2) : null,
            ];
        }

        return $result;
    }

    /** @return array{used_bytes: ?int, hit_rate: ?float}|null */
    private function opcache(): ?array
    {
        $status = $this->attempt(fn () => $this->runtime->opcache());
        if (!is_array($status)) {
            return null;
        }
        $used = $status['memory_usage']['used_memory']            ?? null;
        $rate = $status['opcache_statistics']['opcache_hit_rate'] ?? null;

        return [
            'used_bytes' => is_int($used)                      && $used                             >= 0 ? $used : null,
            'hit_rate'   => (is_int($rate) || is_float($rate)) && is_finite((float) $rate) && $rate >= 0 && $rate <= 100 ? (float) $rate : null,
        ];
    }

    private static function unsigned(string $raw): ?int
    {
        if (preg_match('/^\d+$/D', $raw) !== 1) {
            return null;
        }
        $digits  = ltrim($raw, '0');
        $maximum = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($maximum) || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            return null;
        }

        return (int) $raw;
    }

    private function read(string $path): ?string
    {
        try {
            return $this->reader->read($path);
        } catch (Throwable) {
            return null;
        }
    }

    /** @param Closure(): mixed $operation */
    private function attempt(Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (Throwable) {
            return null;
        }
    }
}
