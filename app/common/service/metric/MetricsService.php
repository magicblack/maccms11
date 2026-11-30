<?php

declare(strict_types=1);

namespace app\common\service\metric;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\util\Clock;
use Redis;
use think\Cache;
use think\facade\Log;
use Throwable;

/**
 * 指标采集的写入/读取端（阶段 17「监控与安全」计划任务包 17B，取舍 3：
 * 「指标采集不落节点本地磁盘。分钟级指标写 Valkey，定时汇成小时/日聚合
 * 落库；进程内计数器在 classic 模式下每请求都会重置，不能作为数据源」）。
 *
 * **本类是 17C（告警规则与事件）、17D（异常访问与封禁）的读取契约**：
 * 两者都要基于本类已经写入的指标做判定，`sumRecentMinutes()` 是它们
 * 唯一应该调用的"取最近 N 分钟的值"入口——不允许各自另起一套计数
 * （17D 计划原文明确写了"不引入独立的计数链路"，17C 亦同理）。
 * **读方法（`readMinuteBucket()`/`readHourBuckets()`/
 * `sumRecentMinutes()`）在 Valkey 不可达时抛 `MetricsUnavailableException`
 * ，不静默返回空结果/零值**——17C/17D 必须显式 catch 并跳过本轮判断，
 * 见该异常类文档与 `sumRecentMinutes()` 方法文档的完整论证（独立审核
 * 第二轮返工必修项）。
 *
 * **数据模型**：一个"指标"（`metric`，如 `http_request`）+ 一个"标签"
 * （`tag`，如路由 `GET admin/audits/:id`、队列名 `collect.fetch`）在
 * 某一分钟内的观测值，写进 Valkey 的一个哈希 key（一分钟一个 key，
 * `cmsai:metric:m:<分钟纪元>`），哈希字段是 `<metric>|<tag>|c`（计数）
 * 与 `<metric>|<tag>|s`（耗时类指标的总和，纯计数器不写这个字段）。
 * 一个分钟 key 的 TTL 固定 2 小时——`metric:rollup` 按 `hourly_at
 * minute 10` 每小时跑一次，只消费"上一个已经完整结束的小时"，同时保证
 * Valkey 里不会无限堆积旧分钟 key（无状态铁律：本类完全不写节点本地
 * 磁盘，状态只存在 Valkey，且自带过期，不需要额外清理）。
 *
 * **2 小时 TTL 不等于"自动补跑"**（独立审核 P1-5 返工点名此前的说法不实：
 * 曾经写"给到一次错过整点也能被下一次 rollup 补上的余量"，但
 * `MetricRollupService` 未传 `--at` 时永远只计算"当前时间 - 1 小时"，
 * 不会去检查更早的小时是否已经出现在 `metric_hour` 里——如果某一次
 * `metric:rollup` 因为部署窗口/主机重启等原因被跳过，那一个小时的数据
 * 会在 2 小时 TTL 到期后**永久静默丢失**，下一次 rollup 并不会自动回头
 * 补它）。2 小时留出的只是"运维发现漏跑之后，有 2 小时的手工补救窗口"：
 * 一旦监控发现 `metric:rollup` 有一次没跑成功，必须在分钟桶过期之前手动
 * 执行 `php think metric:rollup --at="<漏跑的那个整点>"` 补跑，过期之后
 * 原始分钟桶数据已经不在，重跑只会产生一份看起来正常、实际是空的
 * 误导性数据，不如不跑（本次返工评估过让默认路径自动往回找"最早未
 * 出现在 `metric_hour` 里的小时"来自愈，但简单的"只回看一步"实现有一个
 * 隐蔽 bug：一次漏跑会让"自愈目标"永远卡在比正常目标晚一步的位置，
 * 变成永久性的固定 1 小时滞后而不会真正追上——要做对需要一次 rollup
 * 循环处理窗口内所有缺失的小时，属于比"改一行默认值"更大的改动，超出
 * 本次返工范围，留给运维手动补跑）。
 *
 * `tag` 由调用方决定但必须是**有界基数**的值（路由要做数字段
 * 归一化，见 `app\common\middleware\RequestMetricsMiddleware`；队列名
 * 只会是 `config/queue.php` 里实际用到的那几个），不能是未经归一化的
 * 原始用户输入——否则一次路径扫描就能在一分钟内制造出海量哈希字段。
 *
 * **不使用进程内静态变量做任何累加**——FrankenPHP classic 模式下
 * 每个请求都是独立进程/生命周期，进程内状态在下一个请求到来前就可能
 * 被回收，会导致计数只增不减或直接丢失（取舍 3、验收标准 9）。每次
 * `incrementCounter()`/`observeDuration()` 调用都直接对 Valkey 做一次
 * `HINCRBY`/`HINCRBYFLOAT`，不做任何进程内缓冲合并。
 *
 * **写入方法绝不向调用方抛异常**（独立审核 P0-1 返工：`RequestMetricsMiddleware`
 * 曾经在 `incrementCounter()` 外层不包 try/catch，`hIncrBy`/`expire` 抛出的
 * `RedisException`（Valkey 不可达/超时）会直接顺着中间件往上冒，把一个本来
 * 完全不碰 Valkey 就能正确返回的请求（如未登录访问 `/admin/auth/me`）变成
 * 500——监控系统自己变成了第二个故障源，与计划取舍 4「告警/采集不能放大
 * 故障」直接冲突）。`incrementCounter()`/`observeDuration()` 内部统一
 * try/catch 住所有 Redis 异常，失败时只记一条 `Log::error()`、直接返回，
 * 绝不向上抛；调用方（`RequestMetricsMiddleware`、`CollectRunService`、
 * `AiJobService` 等）永远不需要、也不应该为了保护自己再包一层——包了也是
 * 重复劳动，本类才是唯一该兜底的地方。`hIncrBy` 返回 `false`（如分钟桶 key
 * 被写脏成非 hash 类型触发 `WRONGTYPE`，phpredis 对这种情况不抛异常而是
 * 返回 `false`）同样记一条 `Log::error()`（读 `getLastError()`）后放弃本次
 * 写入——否则这类数据静默丢失且没有任何排障痕迹。
 */
final class MetricsService
{
    /** 首批指标名（计划任务包 17B 正文）。 */
    public const METRIC_HTTP_REQUEST        = 'http_request';
    public const METRIC_HTTP_ERROR          = 'http_error';
    public const METRIC_COLLECT_RUN_SUCCESS = 'collect_run_success';
    public const METRIC_COLLECT_RUN_FAILURE = 'collect_run_failure';
    public const METRIC_AI_CALL             = 'ai_call';
    public const METRIC_AI_CALL_FAILURE     = 'ai_call_failure';

    /**
     * 队列任务处理耗时（独立审核 P1-3 返工补齐：计划原文「队列各 queue
     * 积压与处理耗时」里"处理耗时"那一半，见
     * `app\common\listener\metric\QueueJobDurationListener` 类文档的
     * 完整推理）。`tag` 是队列名（如 `collect.fetch`），与
     * `QueueBacklogProbe` 的积压统计口径一致。
     *
     * 阶段 18 收尾任务包 18I（I2）：17C 返工曾把它整个从
     * `AlertRuleService::ALLOWED_METRICS` 里排除（选它做告警只能比
     * `count`，看起来在监控耗时实际只是数次数，容易误导配置者）。
     * `AlertRuleService` 加了 `aggregate` 字段后重新放开——但只允许
     * `aggregate=sum`，不允许 `aggregate=count`，见该类
     * `EXCLUDED_METRICS`/`buildAttributes()` 文档。
     */
    public const METRIC_QUEUE_JOB_DURATION = 'queue_job_duration';

    /**
     * 限流拒绝计数（独立审核 P1-4 返工补齐）：`docs/contracts/
     * admin-metrics.md` 早前对 17D 承诺"可以复用既有限流器的拒绝计数"，
     * 但排查发现全仓库约 20 处 429 拒绝实现从未调用过
     * `MetricsService::incrementCounter()`，这个数据当时并不存在，是一句
     * 不实的文档。修复方式不是逐个改造 20 处调用点，而是复用已经全局
     * 挂载、已经在读每个请求最终状态码的
     * `app\common\middleware\RequestMetricsMiddleware`——它已经对
     * `status >= 500` 记 `http_error`，同样的地方对 `status === 429`
     * 记这个指标，覆盖全部现有与未来的限流实现，不需要新增任何调用点，
     * 见该中间件类文档。`tag` 与 `http_request`/`http_error` 同一套
     * 归一化路径。
     */
    public const METRIC_HTTP_RATE_LIMITED = 'http_rate_limited';

    /**
     * 慢请求：请求耗时不小于 `monitor.slow_ms` 时由
     * `RequestMetricsMiddleware` 记一次（抽样时加权），`tag` 与 `http_request` 同一套归一化路径。
     */
    public const METRIC_HTTP_SLOW = 'http_slow';

    /**
     * 插件钩子单次调用耗时（阶段 18「插件体系」计划任务包 18A，取舍 4：
     * 「钩子总耗时要有上限并计入 17B 的指标」）。`tag` 是
     * `<钩子点>:<插件slug>`，与 `queue_job_duration` 同一套耗时类直方图
     * 语义（`count`=调用次数，`sum`=耗时总和）。
     *
     * 阶段 18I（I2）**没有**把它一并放回告警规则可选白名单——18I 的
     * `aggregate` 字段只对 `queue_job_duration` 开放（见
     * `AlertRuleService::EXCLUDED_METRICS`/`buildAttributes()`
     * 文档），本指标继续保留在排除名单里，留给需要它的下一个任务包
     * 决定是否同样放开，本次不顺手扩大范围。
     */
    public const METRIC_PLUGIN_HOOK_DURATION = 'plugin_hook_duration';

    /**
     * 站长自定义定时任务执行失败计数（阶段 19「自定义定时任务」设计
     * 文档第 7 节）。`app\common\job\CustomSchedule\RunJob` 在任务执行
     * 失败时写两条：`tag=''`（全局聚合，供"任意自定义任务失败就告警"）
     * 与 `tag=(string)$taskId`（该任务专属，供"这一条关键任务失败就
     * 告警"）。命名含 `.` 而非本类其它指标的下划线风格——直接沿用设计
     * 文档已定稿的指标名，不额外改写。
     */
    public const METRIC_CUSTOM_SCHEDULE_TASK_FAILED = 'custom_schedule.task_failed';

    /**
     * 主机与容器资源 gauge 指标。
     * 与计数类、耗时类相对：**瞬时值**，每分钟采样一次，分钟桶记次数 `c`、总和 `s`（求均值）与最大值 `m`，
     * 小时/日汇总落 `max_value`。`tag` 是节点标识（`<主机名>[#<容器 ID 前 8 位>]/<角色>`），
     * 服务类固定 `mysql`/`valkey`；值为 `null`（读不到、首次采样、计数倒退）时**不写**，不写 0 冒充。
     */
    public const METRIC_HOST_CPU_PERCENT           = 'host_cpu_percent';
    public const METRIC_HOST_MEM_PERCENT           = 'host_mem_percent';
    public const METRIC_HOST_DISK_PERCENT          = 'host_disk_percent';
    public const METRIC_MYSQL_THREADS_RUNNING      = 'mysql_threads_running';
    public const METRIC_MYSQL_QPS                  = 'mysql_qps';
    public const METRIC_VALKEY_USED_MEMORY_PERCENT = 'valkey_used_memory_percent';

    /**
     * 首批计数类指标的显式白名单（`GET /admin/metrics/timeseries` 的
     * `metric` 查询参数按这份清单校验，未登记的一律 422）。
     *
     * @var array<int, string>
     */
    public const KNOWN_METRICS = [
        self::METRIC_HTTP_REQUEST,
        self::METRIC_HTTP_ERROR,
        self::METRIC_COLLECT_RUN_SUCCESS,
        self::METRIC_COLLECT_RUN_FAILURE,
        self::METRIC_AI_CALL,
        self::METRIC_AI_CALL_FAILURE,
        self::METRIC_QUEUE_JOB_DURATION,
        self::METRIC_HTTP_RATE_LIMITED,
        self::METRIC_HTTP_SLOW,
        self::METRIC_PLUGIN_HOOK_DURATION,
        self::METRIC_CUSTOM_SCHEDULE_TASK_FAILED,
        self::METRIC_HOST_CPU_PERCENT,
        self::METRIC_HOST_MEM_PERCENT,
        self::METRIC_HOST_DISK_PERCENT,
        self::METRIC_MYSQL_THREADS_RUNNING,
        self::METRIC_MYSQL_QPS,
        self::METRIC_VALKEY_USED_MEMORY_PERCENT,
    ];

    /**
     * gauge 指标的**单一权威来源**：调用 `observeGauge()` 写入的指标都在这里。
     * `tests/Unit/Metric/ObserveGaugeScanTest.php` 静态扫描 `app/` 下全部 `observeGauge()` 调用点，断言指标常量都登记在此。
     * 这是「是不是 gauge」的事实陈述，不代表能被选作告警指标：`AlertRuleService::EXCLUDED_METRICS` 把它们全部排除
     * （`count`/`sum` 语义对瞬时值是错的，告警接线是设计文档明确的后续小包）。
     *
     * @var array<int, string>
     */
    public const GAUGE_METRICS = [
        self::METRIC_HOST_CPU_PERCENT,
        self::METRIC_HOST_MEM_PERCENT,
        self::METRIC_HOST_DISK_PERCENT,
        self::METRIC_MYSQL_THREADS_RUNNING,
        self::METRIC_MYSQL_QPS,
        self::METRIC_VALKEY_USED_MEMORY_PERCENT,
    ];

    /**
     * 耗时类直方图指标的**单一权威来源**（阶段 18 收尾任务包 18I / I2
     * 返工）：调用 `observeDuration()` 写入的指标都属于这一类（同时有
     * `count`/`sum` 两个字段），与只调用 `incrementCounter()` 的纯计数
     * 类指标相对。这是一个纯粹的"这个指标是不是耗时类"的事实陈述，
     * **不代表"能不能被选做告警指标"**——后者是
     * `AlertRuleService::EXCLUDED_METRICS` 的独立决定（当前只放开
     * `queue_job_duration`，`plugin_hook_duration` 仍被排除，见该常量
     * 文档）。
     *
     * `AlertRuleService::buildAttributes()` 的 `aggregate=sum` 绑定校验
     * 从这里判断"这个指标是不是耗时类"，不要在别处硬编码具体指标名
     * 字面量（如 `$metric === MetricsService::METRIC_QUEUE_JOB_DURATION`）
     * ——那样写只在"当前恰好只有一个耗时类指标被放开"时等价，未来任何
     * 新增的耗时类指标（无论有没有被放开做告警指标）都会被这条判断
     * 判反：真正耗时类的新指标配 `sum` 会被误拒，配 `count` 反而会被
     * 误放行——正是本字段当初要堵住的那个误导性配置。
     * `tests/Unit/Metric/ObserveDurationScanTest.php` 静态扫描
     * `app/` 下全部 `observeDuration()` 调用点，断言每个指标字面量都在
     * 这份清单里，防止两者漂移。
     *
     * @var array<int, string>
     */
    public const DURATION_METRICS = [
        self::METRIC_QUEUE_JOB_DURATION,
        self::METRIC_PLUGIN_HOOK_DURATION,
    ];

    private const KEY_PREFIX = 'metric:m:';

    /** 分钟桶 TTL（秒）：2 小时，见类文档「数据模型」一节。 */
    private const MINUTE_TTL_SEC = 7200;

    public function __construct(private readonly Cache $cache, private readonly Clock $clock)
    {
    }

    /**
     * 计数器 +1（或 `$by`）。`$tag` 为空字符串表示不区分标签的全局计数。
     * **绝不抛异常**（见类文档「写入方法绝不向调用方抛异常」）——失败只记
     * 日志、本次写入放弃，调用方（含全局中间件）不受影响地继续处理请求。
     */
    public function incrementCounter(string $metric, string $tag = '', int $by = 1): void
    {
        $minute = self::minuteEpoch($this->clock->now());
        $key    = $this->minuteKey($minute);

        try {
            RawRedis::run($this->store(), static function (Redis $redis) use ($key, $metric, $tag, $by): void {
                if ($redis->hIncrBy($key, self::field($metric, $tag, 'c'), $by) === false) {
                    throw new RedisCommandException('指标计数写入失败');
                }
                if ($redis->expire($key, self::MINUTE_TTL_SEC) === false) {
                    throw new RedisCommandException('指标分钟桶设置过期失败');
                }
            });
        } catch (Throwable $e) {
            $this->logWriteFailure('incrementCounter', $metric, $tag, $e->getMessage());
        }
    }

    /**
     * 耗时类直方图观测一次：观测次数 +1，总和累加 `$milliseconds`——
     * 只留均值所需的两个量，本批指标不需要分位数（简单先行，见计划
     * 「简化优先」）。**绝不抛异常**，同 `incrementCounter()`。
     *
     * `$metric` 只应该传 `DURATION_METRICS` 里登记过的指标名——那份
     * 常量就是"哪些指标是耗时类"的单一权威来源，全部调用点由
     * `tests/Unit/Metric/ObserveDurationScanTest.php` 静态扫描核对
     * （阶段 18I / I2）。
     */
    public function observeDuration(string $metric, string $tag, float $milliseconds): void
    {
        $minute = self::minuteEpoch($this->clock->now());
        $key    = $this->minuteKey($minute);

        try {
            RawRedis::run($this->store(), static function (Redis $redis) use ($key, $metric, $tag, $milliseconds): void {
                if ($redis->hIncrBy($key, self::field($metric, $tag, 'c'), 1) === false) {
                    throw new RedisCommandException('指标计数写入失败');
                }
                if ($redis->hIncrByFloat($key, self::field($metric, $tag, 's'), $milliseconds) === false) {
                    throw new RedisCommandException('指标耗时写入失败');
                }
                if ($redis->expire($key, self::MINUTE_TTL_SEC) === false) {
                    throw new RedisCommandException('指标分钟桶设置过期失败');
                }
            });
        } catch (Throwable $e) {
            $this->logWriteFailure('observeDuration', $metric, $tag, $e->getMessage());
        }
    }

    /**
     * gauge 观测一次：次数 `c` +1、总和 `s` 累加 `$value`、最大值 `m` 取较大者、最小值 `n` 取较小者——放进**一条 Lua**，
     * 同一分钟并发写入时最大值也不会被后写的较小值覆盖（`HGET` 比较再 `HSET` 若分两条命令会丢更新）。
     * **绝不抛异常**，同 `incrementCounter()`。非有限数（NaN/INF）直接丢弃，不写脏数据。
     * `$metric` 只应该传 `GAUGE_METRICS` 里登记过的指标名（静态扫描核对）。
     */
    public function observeGauge(string $metric, string $tag, float $value): void
    {
        if (!is_finite($value)) {
            return;
        }
        $key = $this->minuteKey(self::minuteEpoch($this->clock->now()));

        try {
            RawRedis::run($this->store(), static function (Redis $redis) use ($key, $metric, $tag, $value): void {
                $script = <<<'LUA'
                    redis.call('HINCRBY', KEYS[1], ARGV[1], 1)
                    redis.call('HINCRBYFLOAT', KEYS[1], ARGV[2], ARGV[4])
                    local current = redis.call('HGET', KEYS[1], ARGV[3])
                    if (not current) or (tonumber(current) < tonumber(ARGV[4])) then
                        redis.call('HSET', KEYS[1], ARGV[3], ARGV[4])
                    end
                    local low = redis.call('HGET', KEYS[1], ARGV[6])
                    if (not low) or (tonumber(low) > tonumber(ARGV[4])) then
                        redis.call('HSET', KEYS[1], ARGV[6], ARGV[4])
                    end
                    redis.call('EXPIRE', KEYS[1], ARGV[5])
                    return 1
                    LUA;
                $result = $redis->eval($script, [
                    $key,
                    self::field($metric, $tag, 'c'),
                    self::field($metric, $tag, 's'),
                    self::field($metric, $tag, 'm'),
                    sprintf('%.6F', $value),
                    (string) self::MINUTE_TTL_SEC,
                    self::field($metric, $tag, 'n'),
                ], 1);
                if ($result !== 1) {
                    throw new RedisCommandException('指标 gauge 写入失败');
                }
            });
        } catch (Throwable $e) {
            $this->logWriteFailure('observeGauge', $metric, $tag, $e->getMessage());
        }
    }

    /**
     * 一次往返写一批观测：`$observations` 每项 `[kind, metric, tag, value]`，`kind='c'` 为计数（`c` 累加
     * `(int) value`），`kind='g'` 为 gauge（同 `observeGauge()`：`c`+1、`s`+=、`m`=max、`n`=min）。全部放进**一条 Lua**——
     * 全局请求中间件每个请求要写十来个计数，逐个 `HINCRBY` 是十来次往返。**绝不抛异常**，同 `incrementCounter()`；
     * 非有限数的 gauge 丢弃。`metric`/`tag` 不得含 `|`（字段分隔符），含 `|` 的项丢弃——否则读端按三段拆不开，静默丢数据。
     * `$minuteEpoch`：写进指定分钟的桶（派生指标按其统计的那一分钟写），缺省为当前分钟。
     *
     * @param list<array{0: string, 1: string, 2: string, 3: int|float}> $observations
     */
    public function recordMany(array $observations, ?int $minuteEpoch = null): void
    {
        $args = [];
        $n    = 0;
        foreach ($observations as [$kind, $metric, $tag, $value]) {
            if (str_contains($metric, '|') || str_contains($tag, '|')) {
                continue;
            }
            if ($kind === 'g') {
                if (!is_finite((float) $value)) {
                    continue;
                }
                array_push($args, 'g', $metric . '|' . $tag, sprintf('%.6F', (float) $value));
            } else {
                array_push($args, 'c', $metric . '|' . $tag, (string) (int) $value);
            }
            ++$n;
        }
        if ($n === 0) {
            return;
        }
        $key = $this->minuteKey($minuteEpoch ?? self::minuteEpoch($this->clock->now()));

        try {
            RawRedis::run($this->store(), static function (Redis $redis) use ($key, $args): void {
                $script = <<<'LUA'
                    for i = 2, #ARGV, 3 do
                        local kind, group, value = ARGV[i], ARGV[i + 1], ARGV[i + 2]
                        if kind == 'c' then
                            redis.call('HINCRBY', KEYS[1], group .. '|c', value)
                        else
                            redis.call('HINCRBY', KEYS[1], group .. '|c', 1)
                            redis.call('HINCRBYFLOAT', KEYS[1], group .. '|s', value)
                            local high = redis.call('HGET', KEYS[1], group .. '|m')
                            if (not high) or (tonumber(high) < tonumber(value)) then
                                redis.call('HSET', KEYS[1], group .. '|m', value)
                            end
                            local low = redis.call('HGET', KEYS[1], group .. '|n')
                            if (not low) or (tonumber(low) > tonumber(value)) then
                                redis.call('HSET', KEYS[1], group .. '|n', value)
                            end
                        end
                    end
                    redis.call('EXPIRE', KEYS[1], ARGV[1])
                    return 1
                    LUA;
                $result = $redis->eval($script, [$key, (string) self::MINUTE_TTL_SEC, ...$args], 1);
                if ($result !== 1) {
                    throw new RedisCommandException('指标批量写入失败');
                }
            });
        } catch (Throwable $e) {
            $this->logWriteFailure('recordMany', (string) $n . ' 项', '', $e->getMessage());
        }
    }

    /**
     * 写入失败统一记录点（Redis 异常，或 `hIncrBy` 因 key 被写脏成非 hash
     * 类型触发 `WRONGTYPE` 而返回 `false` 且不抛异常的情况）——不这样做的话
     * 这类数据会静默丢失、完全没有排障痕迹（独立审核 P0-1 返工点名）。
     */
    private function logWriteFailure(string $method, string $metric, string $tag, mixed $reason): void
    {
        Log::error(sprintf(
            'MetricsService::%s 写入失败，本次观测已丢弃：metric=%s tag=%s reason=%s',
            $method,
            $metric,
            $tag,
            is_string($reason) ? $reason : json_encode($reason)
        ));
    }

    /**
     * 读取单个分钟桶的全部字段，按 `<metric>|<tag>` 分组还原成
     * `{count, sum}`。`sum` 为 `null` 表示这个分组在这个分钟内**从未**
     * 调用过 `observeDuration()`（纯计数器指标，或直方图指标恰好这一
     * 分钟没有观测）——与"观测过但总和恰好是 0"（`sum === 0.0`）是两种
     * 不同的状态，写 `metric_hour.sum_value` 时要保留这个区分（见该
     * 迁移类文档）。`metric:rollup` 用本方法把一个小时内的 60 个分钟桶
     * 累加成 `metric_hour` 一行。
     *
     * **Valkey 不可达/超时时抛 `MetricsUnavailableException`，不静默
     * 返回空数组**（独立审核第二轮返工必修项：审核实测 Valkey 断网后
     * `php think metric:rollup` 会因未捕获的 `RedisException` 崩溃退出，
     * 且本类类文档明确写着"本类是 17C/17D 的读取契约"——如果这里静默
     * 返回 `[]`，17C 的 `alert:evaluate`/17D 的 `AnomalyDetector` 会把
     * "读失败"误判成"这一分钟真的没有任何观测"，可能触发错误的"异常
     * 骤降"告警，或者反过来永远不告警，是取舍 4"告警/采集不能放大
     * 故障"的另一面——见 `MetricsUnavailableException` 类文档的完整
     * 论证）。调用方必须显式 `catch (MetricsUnavailableException)` 并
     * 把本轮判断标记为"跳过"，不能当成"读到了 0"处理。
     *
     * @throws MetricsUnavailableException
     *
     * `max`/`min`：只有 gauge 指标写过 `m`/`n` 字段，其余为 `null`。
     *
     * @return array<string, array{count: int, sum: ?float, max: ?float, min: ?float}>
     */
    public function readMinuteBucket(int $minuteEpoch): array
    {
        try {
            /** @var array<string, string> $raw */
            $raw = RawRedis::run($this->store(), function (Redis $redis) use ($minuteEpoch): array {
                /** @var array<string, string>|false $raw */
                $raw = $redis->hGetAll($this->minuteKey($minuteEpoch));
                if ($raw === false) {
                    throw new RedisCommandException('读取指标分钟桶失败');
                }

                return $raw;
            });
        } catch (Throwable $e) {
            throw new MetricsUnavailableException(
                sprintf('读取指标分钟桶失败（minuteEpoch=%d）：%s', $minuteEpoch, $e->getMessage()),
                $e
            );
        }

        $result = [];
        foreach ($raw as $field => $value) {
            $parts = explode('|', $field);
            if (count($parts) !== 3) {
                continue;
            }
            [$metric, $tag, $kind] = $parts;
            $groupKey              = $metric . '|' . $tag;
            $result[$groupKey] ??= ['count' => 0, 'sum' => null, 'max' => null, 'min' => null];

            if ($kind === 'c') {
                $result[$groupKey]['count'] = (int) $value;
            } elseif ($kind === 's') {
                $result[$groupKey]['sum'] = (float) $value;
            } elseif ($kind === 'm') {
                $result[$groupKey]['max'] = (float) $value;
            } elseif ($kind === 'n') {
                $result[$groupKey]['min'] = (float) $value;
            }
        }

        return $result;
    }

    /**
     * 把 `[hourStartTimestamp, hourStartTimestamp+3600)` 覆盖的 60 个
     * 分钟桶累加成 `{count, sum}`，按 `<metric>|<tag>` 分组——
     * `MetricRollupService::rollupHour()` 据此写 `metric_hour`。`sum`
     * 为 `null` 的口径同 `readMinuteBucket()`：60 个分钟桶里一次
     * `observeDuration()` 都没发生过才是 `null`。
     *
     * 内部循环调用 60 次 `readMinuteBucket()`，任意一次抛
     * `MetricsUnavailableException` 都会让本方法整体抛出（不在这里
     * 单独 catch）——一旦 Valkey 不可达，后面 59 次大概率同样失败，
     * 提前中止比拿着一份只覆盖部分分钟的残缺聚合继续跑更诚实，见
     * `readMinuteBucket()`/`MetricsUnavailableException` 类文档的完整
     * 论证。`MetricRollupService::rollupHour()` 目前不捕获，直接让它
     * 继续往上冒到 `MetricRollup` 命令的 `execute()`。
     *
     * `minutes`：该组在这一小时里有数据的分钟数（v10 `sample_cnt`）；`min` 取各分钟最小值的最小。
     *
     * @throws MetricsUnavailableException
     *
     * @return array<string, array{count: int, sum: ?float, max: ?float, min: ?float, minutes: int}>
     */
    public function readHourBuckets(int $hourStartTimestamp): array
    {
        $startMinute = self::minuteEpoch((float) $hourStartTimestamp);
        $result      = [];

        for ($i = 0; $i < 60; ++$i) {
            foreach ($this->readMinuteBucket($startMinute + $i) as $groupKey => $value) {
                $result[$groupKey] ??= ['count' => 0, 'sum' => null, 'max' => null, 'min' => null, 'minutes' => 0];
                $result[$groupKey]['count'] += $value['count'];
                ++$result[$groupKey]['minutes'];
                if ($value['min'] !== null) {
                    $result[$groupKey]['min'] = min($result[$groupKey]['min'] ?? $value['min'], $value['min']);
                }
                if ($value['sum'] !== null) {
                    $result[$groupKey]['sum'] = ($result[$groupKey]['sum'] ?? 0.0) + $value['sum'];
                }
                if ($value['max'] !== null) {
                    $result[$groupKey]['max'] = max($result[$groupKey]['max'] ?? $value['max'], $value['max']);
                }
            }
        }

        return $result;
    }

    /**
     * 供 17C/17D 使用的实时读取入口：最近 `$minutes` 分钟（含当前正在
     * 写入、尚未跑完整分钟的这一桶）某个 `metric`+`tag` 的
     * `{count, sum}` 之和。**不经过 `metric_hour`/`metric_day`**——那两张
     * 表要等 `metric:rollup` 每小时跑一次才会有数据，告警/异常检测需要
     * 的是分钟级新鲜度，直接读 Valkey 分钟桶。`sum` 恒为 `float`
     * （无观测时是 0.0）——本方法面向阈值比较场景，调用方不需要区分
     * "无观测"与"观测总和为 0"。
     *
     * `$tag` 传空字符串只汇总恰好 `tag===''` 的观测值，不是"忽略标签、
     * 汇总全部标签"——调用方如果要跨标签汇总，需要自己枚举已知标签分别
     * 调用后再相加（本类不替调用方猜测"全部标签"是哪些）。
     *
     * **17C/17D 必须显式 `catch (MetricsUnavailableException)`**（本方法
     * 内部循环调用 `readMinuteBucket()`，Valkey 不可达时会原样往上抛，
     * 不在这里吞掉）：本方法名义上返回 `float`（"无观测"与"观测总和为
     * 0"本来就不区分），如果读失败时也返回一个正常形状的 `{count: 0,
     * sum: 0.0}`，调用方**没有任何办法**分辨这是"真的没有任何请求/事件"
     * 还是"根本没读到数据"——对告警/异常检测这两者含义截然相反（前者
     * 可能就是需要告警的信号，后者应该跳过本轮判断），见
     * `MetricsUnavailableException` 类文档「为什么读端不能像写端那样
     * 静默吞掉」一节的完整论证。
     *
     * @throws MetricsUnavailableException
     *
     * @return array{count: int, sum: float}
     */
    public function sumRecentMinutes(string $metric, string $tag, int $minutes): array
    {
        $nowMinute = self::minuteEpoch($this->clock->now());
        $count     = 0;
        $sum       = 0.0;

        for ($i = 0; $i < max(1, $minutes); ++$i) {
            $bucket = $this->readMinuteBucket($nowMinute - $i);
            $value  = $bucket[$metric . '|' . $tag] ?? null;
            if ($value !== null) {
                $count += $value['count'];
                $sum   += $value['sum'] ?? 0.0;
            }
        }

        return ['count' => $count, 'sum' => $sum];
    }

    public static function minuteEpoch(float $timestamp): int
    {
        return intdiv((int) floor($timestamp), 60);
    }

    private static function field(string $metric, string $tag, string $kind): string
    {
        return $metric . '|' . $tag . '|' . $kind;
    }

    private function minuteKey(int $minuteEpoch): string
    {
        return $this->store()->getCacheKey(self::KEY_PREFIX . $minuteEpoch);
    }

    private function store(): \think\cache\Driver
    {
        return $this->cache->store('redis');
    }
}
