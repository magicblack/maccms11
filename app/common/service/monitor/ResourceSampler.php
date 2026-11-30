<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\service\ConfigService;
use app\common\service\metric\MetricsService;
use app\common\util\Clock;
use think\facade\Log;

/**
 * `metric:sample-resources` 的业务逻辑：采**本节点**资源并写入 Valkey 快照与历史指标；
 * 抢到 `resource:leader:service` 的那个节点再采 MySQL 与 Valkey（共享依赖只采一份）。可在任意角色的节点上独立运行、幂等。
 *
 * 做差靠 {@see ResourceDelta}：CPU（cgroup v2 `usage_usec`、v1 `cpuacct.usage`、host `/proc/stat`）与 MySQL `Questions`
 * 的上一次原始累计值存 `resource:prev:<nodeKey>`/`resource:prev:service`（TTL 300 秒）；**外层 `sys.cpu.pct` 用宿主
 * `/proc/stat`，基准另存 `resource:prev:hostcpu:<nodeKey>`**。**无论本次做差得 `null` 还是数值，
 * 都把本次原始值存为新基准**（首次、计数倒退、MySQL 重启后都需要新基准）。
 *
 * 历史指标走 `MetricsService::observeGauge()`，**值为 `null` 不写**（不写 0 冒充）。Valkey 不可用时：快照与基准写失败只记日志，
 * 后续触达点由请求内短路跳过，整个命令耗时有上界（一次读超时），不重试、不挂起。
 *
 * **v10 监控键**：本节点再按 v10 `MonitorCollector` 采 `sys.*`/`php.*`（{@see V10MetricCollector}），主锁节点再写
 * `db.*`（照 v10 `collectDb()`，`MonitorCollector.php:540-597`）与 `biz.*`（{@see MonitorBizSampler}）；取不到的项与原因按来源写进
 * `resource:capabilities`（`GET /admin/monitor/capabilities`）。两者是必填依赖：think-container 对「有默认值的类参数」只在该类被
 * 显式绑定时才注入，写成 `?X $x = null` 生产上会恒为 null（QA 时实测踩到）。
 */
final class ResourceSampler
{
    public function __construct(
        private readonly ConfigService $config,
        private readonly HostResourceProbe $probe,
        private readonly ResourceStateStore $store,
        private readonly ServiceStatusSource $services,
        private readonly MetricsService $metrics,
        private readonly Clock $clock,
        private readonly V10MetricCollector $v10,
        private readonly MonitorBizSampler $biz,
    ) {
    }

    /**
     * @return array{enabled: bool, node: string|null, leader: bool, stored: bool, cpu_percent: float|null, services: array<string, bool>}
     */
    public function run(): array
    {
        $settings = $this->config->get('monitor');
        if (($settings['resource_sample_enabled'] ?? true) === false) {
            return ['enabled' => false, 'node' => null, 'leader' => false, 'stored' => false, 'cpu_percent' => null, 'services' => []];
        }
        $scope = $settings['resource_scope']      ?? 'auto';
        $paths = $settings['resource_disk_paths'] ?? [];
        /** @var array<int, string> $paths */
        $paths   = is_array($paths) ? $paths : [];
        $options = ['scope' => is_string($scope) ? $scope : 'auto', 'paths' => $paths];

        $now      = $this->clock->now();
        $snapshot = $this->probe->snapshot($options);
        /** @var array<string, mixed> $node */
        $node    = $snapshot['nodes'][0];
        $nodeKey = ResourceStateStore::nodeKey((string) $node['node'], (string) $node['role']);

        $counter = $this->probe->cpuCounter($options);
        // 宿主 CPU 与节点 CPU 分开：`sys.cpu.pct` 用宿主口径，`host_cpu_percent` 继续用 cgroup。
        $hostCounter = $this->probe->hostCpuCounter();
        $cpu         = null;
        $hostCpu     = null;
        $stored      = true;
        try {
            if ($counter !== null) {
                $current = ['mode' => $counter['mode'], 'at' => $now, 'used' => $counter['used'], 'total' => $counter['total']];
                $prevRaw = $this->store->readPrev($nodeKey);
                /** @var array{mode: string, at: float|int, used: int, total: int|null}|null $prev */
                $prev = is_array($prevRaw) && is_array($prevRaw['cpu'] ?? null) ? $prevRaw['cpu'] : null;
                $cpu  = ResourceDelta::cpuPercent($prev, $current, $counter['cores']);
                $this->store->writePrev($nodeKey, ['cpu' => $current]);
            }
            if ($hostCounter !== null) {
                $hostCurrent = ['mode' => $hostCounter['mode'], 'at' => $now, 'used' => $hostCounter['used'], 'total' => $hostCounter['total']];
                // 基准键加 `hostcpu:` 前缀：与节点级 cgroup 基准分开存，互不覆盖。
                $prevHostRaw = $this->store->readPrev('hostcpu:' . $nodeKey);
                /** @var array{mode: string, at: float|int, used: int, total: int|null}|null $prevHost */
                $prevHost = is_array($prevHostRaw) && is_array($prevHostRaw['cpu'] ?? null) ? $prevHostRaw['cpu'] : null;
                $hostCpu  = ResourceDelta::cpuPercent($prevHost, $hostCurrent, null);
                $this->store->writePrev('hostcpu:' . $nodeKey, ['cpu' => $hostCurrent]);
            }
            $node['cpu']['percent'] = $cpu;
            $this->store->writeSnapshot($nodeKey, $node);
        } catch (ResourceStateUnavailableException $e) {
            $stored = false;
            Log::warning('资源采样：Valkey 不可用，本节点快照未写入：' . $e->getMessage());
        }

        if ($stored) {
            $this->writeNodeGauges($nodeKey, $node, $cpu);
            $collected = $this->v10->collect($hostCpu, $hostCounter !== null, $paths);
            $this->metrics->recordMany($collected['metrics']);
            $this->writeCapabilities($nodeKey, $collected['skipped']);
        }

        $leader = false;
        $served = [];
        if ($stored && !$this->store->isUnavailableThisRequest()) {
            try {
                $leader = $this->store->acquireServiceLeader($nodeKey);
            } catch (ResourceStateUnavailableException $e) {
                Log::warning('资源采样：抢主锁失败：' . $e->getMessage());
            }
            if ($leader) {
                $served = $this->sampleServices($now);
                try {
                    $this->biz->run();
                } catch (\Throwable $e) {
                    Log::warning('资源采样：biz 指标采集失败：' . $e->getMessage());
                }
            }
        }

        return ['enabled' => true, 'node' => $nodeKey, 'leader' => $leader, 'stored' => $stored, 'cpu_percent' => $cpu, 'services' => $served];
    }

    /** @param array<string, mixed> $node */
    private function writeNodeGauges(string $nodeKey, array $node, ?float $cpu): void
    {
        if ($cpu !== null) {
            $this->metrics->observeGauge(MetricsService::METRIC_HOST_CPU_PERCENT, $nodeKey, $cpu);
        }
        $memory = $node['memory']['percent'] ?? null;
        if (is_int($memory) || is_float($memory)) {
            $this->metrics->observeGauge(MetricsService::METRIC_HOST_MEM_PERCENT, $nodeKey, (float) $memory);
        }
        $worst = null;
        foreach ((array) ($node['disks'] ?? []) as $disk) {
            $percent = is_array($disk) ? ($disk['percent'] ?? null) : null;
            if ((is_int($percent) || is_float($percent)) && ($worst === null || $percent > $worst)) {
                $worst = (float) $percent;
            }
        }
        if ($worst !== null) {
            $this->metrics->observeGauge(MetricsService::METRIC_HOST_DISK_PERCENT, $nodeKey, $worst);
        }
    }

    /**
     * @return array<string, bool> 各服务本轮是否取到数据
     */
    private function sampleServices(float $now): array
    {
        $mysqlRaw  = $this->services->mysql();
        $valkeyRaw = $this->services->valkey();
        $this->writeV10Db($mysqlRaw);

        $prev = null;
        try {
            $prev = $this->store->readPrev('service');
        } catch (ResourceStateUnavailableException) {
            // 读不到基准只让 QPS 本轮为 null。
        }
        $mysql    = null;
        $baseline = [];
        if ($mysqlRaw !== null) {
            $questions = self::int($mysqlRaw['Questions'] ?? null);
            $uptime    = self::int($mysqlRaw['Uptime'] ?? null);
            $qps       = null;
            if ($questions !== null && $uptime !== null) {
                $current  = ['at' => $now, 'value' => $questions, 'uptime' => $uptime];
                $previous = is_array($prev['mysql'] ?? null) ? $prev['mysql'] : null;
                /** @var array{at: float|int, value: int, uptime: int}|null $previous */
                $qps      = ResourceDelta::rate($previous, $current);
                $baseline = ['mysql' => $current];
            }
            $reads    = self::int($mysqlRaw['Innodb_buffer_pool_reads'] ?? null);
            $requests = self::int($mysqlRaw['Innodb_buffer_pool_read_requests'] ?? null);
            $mysql    = [
                'threads_connected'    => self::int($mysqlRaw['Threads_connected'] ?? null),
                'threads_running'      => self::int($mysqlRaw['Threads_running'] ?? null),
                'max_connections'      => self::int($mysqlRaw['max_connections'] ?? null),
                'qps'                  => $qps,
                'slow_queries'         => self::int($mysqlRaw['Slow_queries'] ?? null),
                'buffer_pool_hit_rate' => $reads !== null && $requests !== null && $requests > 0 && $reads <= $requests
                    ? round((1 - $reads / $requests) * 100, 2) : null,
                'uptime_seconds' => $uptime,
                'scope'          => 'service',
            ];
        }

        $valkey = null;
        if ($valkeyRaw !== null) {
            $used   = self::int($valkeyRaw['used_memory'] ?? null);
            $max    = self::int($valkeyRaw['maxmemory'] ?? null);
            $valkey = [
                'used_bytes'   => $used,
                'max_bytes'    => $max !== null && $max > 0 ? $max : null,
                'clients'      => self::int($valkeyRaw['connected_clients'] ?? null),
                'ops_per_sec'  => self::int($valkeyRaw['instantaneous_ops_per_sec'] ?? null),
                'evicted_keys' => self::int($valkeyRaw['evicted_keys'] ?? null),
                'scope'        => 'service',
            ];
        }

        try {
            if ($baseline !== []) {
                $this->store->writePrev('service', $baseline);
            }
            $this->store->writeServiceSnapshot(['mysql' => $mysql, 'valkey' => $valkey, 'collected_at' => date('Y-m-d H:i:s', (int) $now)]);
        } catch (ResourceStateUnavailableException $e) {
            Log::warning('资源采样：服务类快照未写入：' . $e->getMessage());

            return ['mysql' => $mysql !== null, 'valkey' => $valkey !== null];
        }

        if ($mysql !== null) {
            if ($mysql['threads_running'] !== null) {
                $this->metrics->observeGauge(MetricsService::METRIC_MYSQL_THREADS_RUNNING, 'mysql', (float) $mysql['threads_running']);
            }
            if ($mysql['qps'] !== null) {
                $this->metrics->observeGauge(MetricsService::METRIC_MYSQL_QPS, 'mysql', $mysql['qps']);
            }
        }
        if ($valkey !== null && $valkey['used_bytes'] !== null && $valkey['max_bytes'] !== null) {
            $percent = $valkey['used_bytes'] / $valkey['max_bytes'] * 100;
            if (is_finite($percent) && $percent >= 0) {
                $this->metrics->observeGauge(MetricsService::METRIC_VALKEY_USED_MEMORY_PERCENT, 'valkey', round($percent, 2));
            }
        }

        return ['mysql' => $mysql !== null, 'valkey' => $valkey !== null];
    }

    /**
     * v10 `collectDb()`（`MonitorCollector.php:540-597`）：`db.threads_connected`/`db.threads_running` 为 gauge；`db.slow_queries`/
     * `db.questions` 为 counter，按与上一轮的增量写——首次或 MySQL 重启（`Uptime` 变小）记 0、重置基准，不制造假尖峰；增量为负记 0。
     * `db.slow_log_on`：慢查询日志开着为 1，否则 0（v10 据此提示「Slow_queries 恒为 0 不代表没有慢查询」）。基准存
     * `resource:prev:v10db`。读不到 `SHOW GLOBAL STATUS` 时整组跳过，原因记进 `service` 来源的能力表。
     *
     * @param array<string, string>|null $raw
     */
    private function writeV10Db(?array $raw): void
    {
        if ($raw === null || $raw === []) {
            $this->writeCapabilities('service', ['db' => 'SHOW GLOBAL STATUS returned nothing (insufficient privilege?)']);

            return;
        }
        $rows = [];
        foreach (['Threads_connected' => 'db.threads_connected', 'Threads_running' => 'db.threads_running'] as $src => $key) {
            $value = self::int($raw[$src] ?? null);
            if ($value !== null) {
                $rows[] = ['g', $key, '', $value];
            }
        }
        $current = [
            'uptime'       => (float) (self::int($raw['Uptime'] ?? null) ?? 0),
            'slow_queries' => (float) (self::int($raw['Slow_queries'] ?? null) ?? 0),
            'questions'    => (float) (self::int($raw['Questions'] ?? null) ?? 0),
        ];
        $prev = null;
        try {
            $prev = $this->store->readPrev('v10db');
            $this->store->writePrev('v10db', $current);
        } catch (ResourceStateUnavailableException) {
            // 读写不到基准：本轮按「首次」记 0。
        }
        $restarted = !is_array($prev) || !isset($prev['uptime']) || $current['uptime'] < (float) $prev['uptime'];
        foreach (['slow_queries' => 'db.slow_queries', 'questions' => 'db.questions'] as $field => $key) {
            $delta  = $restarted ? 0.0 : $current[$field] - (float) ($prev[$field] ?? 0);
            $rows[] = ['c', $key, '', (int) max(0.0, $delta)];
        }
        $rows[] = ['g', 'db.slow_log_on', '', strtoupper((string) ($raw['slow_query_log'] ?? '')) === 'ON' ? 1 : 0];
        $this->metrics->recordMany($rows);
        $this->writeCapabilities('service', []);
    }

    /** @param array<string, string> $skipped */
    private function writeCapabilities(string $source, array $skipped): void
    {
        try {
            $this->store->writeCapabilities($source, $skipped);
        } catch (ResourceStateUnavailableException $e) {
            Log::warning('资源采样：采集能力未写入：' . $e->getMessage());
        }
    }

    private static function int(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^\d{1,18}$/D', $value) === 1 ? (int) $value : null;
    }
}
