<?php

declare(strict_types=1);

namespace app\common\service\dashboard;

use app\common\util\Clock;
use think\Cache;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 欢迎页趋势聚合。快照口径与
 * {@see \app\common\service\dashboard\DashboardSummaryService} 完全一致：
 *
 * - `refresh()` 才真正查库，只被 `php think dashboard:refresh`
 *   （{@see \app\common\command\DashboardRefresh}）调用——与 summary 同一个
 *   命令、同一次调度，**不新增定时任务**（`ScheduleRegistry` 条目数与
 *   `schedule_lock` 不变）；
 * - `trends()` 只读 Valkey 快照并按 `days` 截取，**不在请求路径内做任何
 *   统计计算**；两份快照都未命中时返回明确的"尚无数据"占位（各块
 *   `available=false`、`generated_at=null`、`stale=true`）；Valkey 故障
 *   （不可达/读超时/类型污染）一律吞掉返回占位，不抛错、不挂起——共享
 *   连接的读超时与请求内短路由 `TimeoutAwareRedis` 保障，本类不做第二次
 *   触达。
 *
 * 快照固定保存**最近 31 天**逐日序列（含今天，零填充），`days` 只影响
 * 响应截取（取最后 N 天）。窗口按"今天 00:00:00 往前推 30 天"取整日，
 * 不受 refresh 执行时刻在一天内的位置影响（同一天内多次刷新结果一致，
 * 幂等）。
 *
 * **按块隔离降级**：`users`/`registrations`/`payments`/`content_added`/
 * `traffic`/`resource_peaks` 六块各自 try/catch，某块失败只影响该块
 * （`available=false`、数值字段 `null`/空序列），记一条 `Log::error()`，
 * 不影响其它块、也不让整个刷新失败——同 `DashboardSummaryService` 的
 * 既定"旁路降级"范式。
 *
 * **口径（v10 依据见 docs/contracts/admin-dashboard.md「趋势聚合」）**：
 * - `users.active` = `user.status=1`（v10 `user_active_count`）；
 * - `payments` 按 `created_at`（下单时间）且 `status=1`，金额字符串两位
 *   小数（v10 `today_money_get` 用 `number_format(..., 2)`）；
 * - `registrations.today_change_percent` 分母**严格按昨天**，昨日为 0 时
 *   恒为 0——v10 用"序列前一行"做分母是自身瑕疵，不照搬；
 * - `content_added` 仅 vod/art/manga（actor/topic/website/live 无
 *   `created_at` 索引，不统计）；
 * - `traffic`/`resource_peaks` 读 `metric_day`（17B/HM-2 产物），当日无
 *   汇总行的值为 `null`（缺汇总与真的零请求不同）。
 */
final class DashboardTrendsService
{
    public const FRESH_KEY = 'dashboard:trends:fresh';

    public const LAST_KEY = 'dashboard:trends:last';

    /** 与 DashboardSummaryService::FRESH_TTL 相同：3 倍刷新周期。 */
    private const FRESH_TTL = 10800;

    /** 快照与查询窗口的固定天数（含今天）。 */
    public const WINDOW_DAYS = 31;

    private const TRAFFIC_METRICS = ['http_request', 'http_error', 'queue_job_duration'];

    private const GAUGE_METRICS = ['host_cpu_percent', 'host_mem_percent', 'host_disk_percent'];

    /** @var array<string, string> 内容类型 => 主表名（仅这三张有 idx_created）。 */
    private const CONTENT_TABLES = ['vod' => 'vod', 'art' => 'art', 'manga' => 'manga'];

    public function __construct(
        private readonly Cache $cache,
        private readonly Clock $clock,
    ) {
    }

    /**
     * `GET /admin/dashboard/trends` 的数据来源：只读 Valkey、按 `days`
     * 截取，不查库。调用方（控制器）已保证 1 <= days <= 31。
     *
     * @return array<string, mixed>
     */
    public function trends(int $days): array
    {
        try {
            $raw = $this->store()->get(self::FRESH_KEY);
            if (is_string($raw)) {
                return $this->slice($this->decode($raw), $days, stale: false);
            }

            $raw = $this->store()->get(self::LAST_KEY);
            if (is_string($raw)) {
                return $this->slice($this->decode($raw), $days, stale: true);
            }
        } catch (Throwable) {
            // Valkey 不可达/读超时/类型污染：返回占位，不抛、不重试。
            // 请求内短路（TimeoutAwareRedis）保证不会在第二次 get 上再等满
            // 一次读超时。
            return $this->placeholder($days);
        }

        return $this->placeholder($days);
    }

    /**
     * `php think dashboard:refresh` 中趋势部分的真正实现：重新计算全部
     * 趋势块并整体覆盖写两份快照。返回值供命令行输出摘要、测试断言用。
     *
     * @return array<string, mixed>
     */
    public function refresh(): array
    {
        $dates = $this->windowDates();

        $data = [
            'generated_at'   => date('Y-m-d H:i:s'),
            'window_days'    => self::WINDOW_DAYS,
            'users'          => $this->block(fn (): array => $this->collectUsers()),
            'registrations'  => $this->block(fn (): array => $this->collectRegistrations($dates)),
            'payments'       => $this->block(fn (): array => $this->collectPayments($dates)),
            'content_added'  => $this->block(fn (): array => $this->collectContentAdded($dates)),
            'traffic'        => $this->block(fn (): array => $this->collectMetricSeries(self::TRAFFIC_METRICS, $dates)),
            'resource_peaks' => $this->block(fn (): array => $this->collectMetricMaxima(self::GAUGE_METRICS, $dates)),
        ];

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        // 两个 key 各自一次原子 SET、整体覆盖，不做部分字段更新——并发
        // 执行两次 refresh() 安全（同 DashboardSummaryService 的论证）。
        $this->store()->set(self::FRESH_KEY, $json, self::FRESH_TTL);
        $this->store()->set(self::LAST_KEY, $json);

        return $data;
    }

    /**
     * 窗口内的全部日期（'Y-m-d'），升序，末项是今天。
     *
     * @return array<int, string>
     */
    private function windowDates(): array
    {
        $today = date('Y-m-d', (int) $this->clock->now());
        $start = strtotime($today . ' 00:00:00') - (self::WINDOW_DAYS - 1) * 86400;

        $dates = [];
        for ($ts = $start; $ts <= strtotime($today . ' 00:00:00'); $ts += 86400) {
            $dates[] = date('Y-m-d', $ts);
        }

        return $dates;
    }

    /**
     * @param callable(): array<string, mixed> $collect
     *
     * @return array<string, mixed>
     */
    private function block(callable $collect): array
    {
        try {
            return ['available' => true, ...$collect()];
        } catch (Throwable $e) {
            Log::error('dashboard:refresh 趋势块统计失败，本次结果标记不可用: ' . $e->getMessage());

            return ['available' => false];
        }
    }

    /**
     * @return array{total: int, active: int}
     */
    private function collectUsers(): array
    {
        return [
            // v10 user_count / user_active_count（user_status=1）。
            'total'  => (int) Db::name('user')->count(),
            'active' => (int) Db::name('user')->where('status', 1)->count(),
        ];
    }

    /**
     * @param array<int, string> $dates
     *
     * @return array{today_change_percent: float, daily: array<int, array<string, int|float|string>>}
     */
    private function collectRegistrations(array $dates): array
    {
        [$start, $end] = $this->windowBounds($dates);

        // Db::name() 静态返回类型是 BaseQuery（group() 在 Query 上），照
        // MangaService::collectChapterCounts() 的既有惯例加标注收窄。
        /** @var \think\db\Query $query */
        $query = Db::name('user');
        $rows  = $query
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->field('DATE(created_at) AS d, COUNT(*) AS c')
            ->group('d')
            ->select()
            ->toArray();

        $daily     = $this->zeroFilled($dates, $this->groupByDate($rows, 'c'), 0);
        $today     = (int) ($daily[count($daily) - 1]['count']);
        $yesterday = (int) ($daily[count($daily) - 2]['count']);

        return [
            // 严格按昨天：昨日为 0（含"昨日无注册但前天有"）时恒为 0，
            // 不复刻 v10 用"序列前一行"做分母的瑕疵。
            'today_change_percent' => $yesterday === 0 ? 0.0 : round(($today - $yesterday) / $yesterday * 100, 2),
            'daily'                => $daily,
        ];
    }

    /**
     * @param array<int, string> $dates
     *
     * @return array{today_amount: string, daily: array<int, array<string, int|float|string>>}
     */
    private function collectPayments(array $dates): array
    {
        [$start, $end] = $this->windowBounds($dates);

        // v10 today_money_get 口径：按下单时间（order_time）、已支付
        // （order_status=1）求和 order_price，number_format 两位小数。
        /** @var \think\db\Query $query */
        $query = Db::name('payment_order');
        $rows  = $query
            ->where('status', 1)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end)
            ->field('DATE(created_at) AS d, SUM(price) AS s')
            ->group('d')
            ->select()
            ->toArray();

        $daily = $this->zeroFilled(
            $dates,
            $this->groupByDate($rows, 's'),
            '0.00',
            'amount',
            fn (int|float|string $v): string => $this->moneyString($v)
        );
        $today = (string) $daily[count($daily) - 1]['amount'];

        return ['today_amount' => $today, 'daily' => $daily];
    }

    /**
     * @param array<int, string> $dates
     *
     * @return array<string, array<int, array<string, int|float|string>>>
     */
    private function collectContentAdded(array $dates): array
    {
        [$start, $end] = $this->windowBounds($dates);

        $result = [];
        foreach (self::CONTENT_TABLES as $key => $table) {
            /** @var \think\db\Query $query */
            $query = Db::name($table);
            $rows  = $query
                ->whereNull('recycled_at')
                ->where('created_at', '>=', $start)
                ->where('created_at', '<', $end)
                ->field('DATE(created_at) AS d, COUNT(*) AS c')
                ->group('d')
                ->select()
                ->toArray();

            $result[$key] = $this->zeroFilled($dates, $this->groupByDate($rows, 'c'), 0);
        }

        return $result;
    }

    /**
     * `traffic`：逐日对全部 tag 的 `event_count` 求和；`queue_job` 即
     * `queue_job_duration` 的观测次数（不取耗时和）。
     *
     * @param array<int, string> $metrics
     * @param array<int, string> $dates
     *
     * @return array{daily: array<int, array{date: string, http_request: int|null, http_error: int|null, queue_job: int|null}>}
     */
    private function collectMetricSeries(array $metrics, array $dates): array
    {
        [$start, $end] = $this->windowBounds($dates);

        /** @var \think\db\Query $query */
        $query = Db::name('metric_day');
        $rows  = $query
            ->where('bucket_date', '>=', $start)
            ->where('bucket_date', '<=', $end)
            ->whereIn('metric', $metrics)
            ->field('metric, bucket_date, SUM(event_count) AS s')
            ->group('metric, bucket_date')
            ->select()
            ->toArray();

        $byMetric = [];
        foreach ($rows as $row) {
            $byMetric[(string) $row['metric']][(string) $row['bucket_date']] = (int) $row['s'];
        }

        $daily = [];
        foreach ($dates as $date) {
            $daily[] = [
                'date'         => $date,
                'http_request' => $byMetric['http_request'][$date]       ?? null,
                'http_error'   => $byMetric['http_error'][$date]         ?? null,
                'queue_job'    => $byMetric['queue_job_duration'][$date] ?? null,
            ];
        }

        return ['daily' => $daily];
    }

    /**
     * `resource_peaks`：逐日取跨全部节点 tag 的 `MAX(max_value)`
     * （#34 的 gauge 列；用 `MAX(sum_value)` 之类计数/求和口径是错的）。
     *
     * @param array<int, string> $metrics
     * @param array<int, string> $dates
     *
     * @return array{daily: array<int, array{date: string, host_cpu_percent: float|null, host_mem_percent: float|null, host_disk_percent: float|null}>}
     */
    private function collectMetricMaxima(array $metrics, array $dates): array
    {
        [$start, $end] = $this->windowBounds($dates);

        /** @var \think\db\Query $query */
        $query = Db::name('metric_day');
        $rows  = $query
            ->where('bucket_date', '>=', $start)
            ->where('bucket_date', '<=', $end)
            ->whereIn('metric', $metrics)
            ->field('metric, bucket_date, MAX(max_value) AS m')
            ->group('metric, bucket_date')
            ->select()
            ->toArray();

        $byMetric = [];
        foreach ($rows as $row) {
            $byMetric[(string) $row['metric']][(string) $row['bucket_date']] = $row['m'] === null ? null : (float) $row['m'];
        }

        $daily = [];
        foreach ($dates as $date) {
            $daily[] = [
                'date'              => $date,
                'host_cpu_percent'  => $byMetric['host_cpu_percent'][$date]  ?? null,
                'host_mem_percent'  => $byMetric['host_mem_percent'][$date]  ?? null,
                'host_disk_percent' => $byMetric['host_disk_percent'][$date] ?? null,
            ];
        }

        return ['daily' => $daily];
    }

    /**
     * @param array<int, string> $dates
     *
     * @return array{0: string, 1: string} [窗口起始 00:00:00, 今天+1天 00:00:00)
     */
    private function windowBounds(array $dates): array
    {
        $start = $dates[0] . ' 00:00:00';
        $end   = date('Y-m-d 00:00:00', strtotime($dates[count($dates) - 1] . ' 00:00:00') + 86400);

        return [$start, $end];
    }

    /**
     * 把按日期分组的查询结果零填充成完整逐日序列。
     *
     * @param array<int, string>              $dates
     * @param array<string, int|float|string> $byDate
     * @param int|float|string                $empty
     * @param string                          $valueKey 序列条目里数值字段的键名（计数块为 count，金额块为 amount）
     * @param callable(int|float|string): (int|string|float)|null $format 非空日的值格式化器（金额块转两位小数字符串）
     *
     * @return array<int, array<string, int|float|string>>
     */
    private function zeroFilled(array $dates, array $byDate, int|float|string $empty, string $valueKey = 'count', ?callable $format = null): array
    {
        $daily = [];
        foreach ($dates as $date) {
            $value = array_key_exists($date, $byDate) ? $byDate[$date] : $empty;
            if ($format !== null) {
                $value = $format($value);
            }

            $daily[] = ['date' => $date, $valueKey => $value];
        }

        return $daily;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param string                           $valueKey
     *
     * @return array<string, int|float>
     */
    private function groupByDate(array $rows, string $valueKey): array
    {
        $byDate = [];
        foreach ($rows as $row) {
            $byDate[(string) $row['d']] = $row[$valueKey];
        }

        return $byDate;
    }

    /**
     * SUM(price)（decimal）经 PDO 可能回成字符串——统一转成两位小数
     * 字符串（v10 `number_format(..., 2)` 的等价物）。
     */
    private function moneyString(int|float|string $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /**
     * 按 `days` 截取快照：各逐日序列取最后 N 天，`window.days` 回显实际
     * 天数，并写入 `stale`。
     *
     * @param array<string, mixed> $snapshot
     *
     * @return array<string, mixed>
     */
    private function slice(array $snapshot, int $days, bool $stale): array
    {
        $snapshot['window'] = ['days' => $days];
        $snapshot['stale']  = $stale;

        foreach (['registrations', 'payments'] as $block) {
            if (isset($snapshot[$block]['daily']) && is_array($snapshot[$block]['daily'])) {
                $snapshot[$block]['daily'] = array_slice($snapshot[$block]['daily'], -$days);
            }
        }

        if (isset($snapshot['content_added']) && is_array($snapshot['content_added'])) {
            foreach (['vod', 'art', 'manga'] as $key) {
                if (isset($snapshot['content_added'][$key]) && is_array($snapshot['content_added'][$key])) {
                    $snapshot['content_added'][$key] = array_slice($snapshot['content_added'][$key], -$days);
                }
            }
        }

        foreach (['traffic', 'resource_peaks'] as $block) {
            if (isset($snapshot[$block]['daily']) && is_array($snapshot[$block]['daily'])) {
                $snapshot[$block]['daily'] = array_slice($snapshot[$block]['daily'], -$days);
            }
        }

        return $snapshot;
    }

    /**
     * 两份快照都未命中（从未成功刷新过，或 Valkey 数据被整体清空）时的
     * "尚无数据"占位——形状与 summary 的占位对齐：每个数值字段 `null`、
     * 每块 `available=false`，`generated_at=null`、`stale=true`。
     *
     * @return array<string, mixed>
     */
    private function placeholder(int $days): array
    {
        $emptyDays = [];
        $today     = date('Y-m-d', (int) $this->clock->now());
        for ($i = $days - 1; $i >= 0; $i--) {
            $emptyDays[] = date('Y-m-d', strtotime($today) - $i * 86400);
        }

        $daily = array_map(
            static fn (string $date): array => ['date' => $date, 'count' => null],
            $emptyDays,
        );
        $amountDaily = array_map(
            static fn (string $date): array => ['date' => $date, 'amount' => null],
            $emptyDays,
        );
        $trafficDaily = array_map(
            static fn (string $date): array => ['date' => $date, 'http_request' => null, 'http_error' => null, 'queue_job' => null],
            $emptyDays,
        );
        $peakDaily = array_map(
            static fn (string $date): array => ['date' => $date, 'host_cpu_percent' => null, 'host_mem_percent' => null, 'host_disk_percent' => null],
            $emptyDays,
        );

        return [
            'generated_at'   => null,
            'stale'          => true,
            'window'         => ['days' => $days],
            'users'          => ['available' => false, 'total' => null, 'active' => null],
            'registrations'  => ['available' => false, 'today_change_percent' => null, 'daily' => $daily],
            'payments'       => ['available' => false, 'today_amount' => null, 'daily' => $amountDaily],
            'content_added'  => ['available' => false, 'vod' => $daily, 'art' => $daily, 'manga' => $daily],
            'traffic'        => ['available' => false, 'daily' => $trafficDaily],
            'resource_peaks' => ['available' => false, 'daily' => $peakDaily],
        ];
    }

    /**
     * @param string $json
     *
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }

    private function store(): \think\cache\Driver
    {
        return $this->cache->store('redis');
    }
}
