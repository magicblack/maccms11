<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\cache\RawRedis;
use app\common\command\BufferFlushAll;
use app\common\service\alert\AlertEvaluateService;
use app\common\service\ConfigService;
use app\common\service\metric\MetricPruneService;
use app\common\service\metric\MetricRollupService;
use app\common\service\security\AnomalyDetector;
use app\common\service\security\SecurityPruneService;
use app\Request;
use Closure;
use RuntimeException;
use think\console\Input;
use think\console\Output;
use think\facade\Cache;
use think\facade\Log;
use think\Response;
use Throwable;

/**
 * `api.php/monitor/cron` 旧入口（阶段 19L 批次三立的入口， 照 v10 `application/common/util/MonitorCron.php:34-175` 重写）。
 *
 * 站长用外部 cron 每分钟调一次。照 v10：
 * - **55 秒闸门**（`due.cron`）：同一窗口内再调用返回 `msg=skipped`、`stages=['locked']`，执行完不释放（v10「这是闸门不是锁」）。
 *   v10 存在 `monitor_state` 表，v11 用 Valkey `SET NX EX`（多节点共享）。Valkey 不可用时放行并在 `errors.gate` 记录——之后的
 *   阶段本身依赖 Valkey，会各自报错，拦下反而让站长看不到原因。
 * - **阶段顺序** `flush → collect → biz → heartbeat → access → alert → anomaly → rollup → purge → ping`，每阶段独立
 *   try/catch：异常记进 `errors[阶段名]`，后续阶段照常执行（{@see stage()}）。
 * - 阶段返回 `null`（未到期、未启用、未配置）时**不记入** `stages`；`stages` 是「阶段名 => 计数」。
 * - 各阶段自己的到期闸门同 v10：`access`/`alert` 60 秒、`anomaly`/`rollup` 3600 秒、`purge` 86400 秒。
 *
 * | v10 阶段 | v11 |
 * |---|---|
 * | `flush`（请求桶落库） | `buffer:flush-all`（v11 计数缓冲，v10 没有）+ {@see MetricRollupService::flushRecentMinutes()}；计数为写入 `metric_minute` 的行数 |
 * | `collect`（系统资源采样） | {@see ResourceSampler::run()}；`monitor.resource_sample_enabled=false` 时不记；Valkey 写不进记 error |
 * | `biz`（在线人数、pv5m） | {@see MonitorBizSampler::run()}，计数为写入的指标数 2（同 v10 `upsertMany()` 的返回）；
 *    另写两个未知身份诊断指标，不在 v10 `stages` 计数里 |
 * | `heartbeat` | {@see MonitorHeartbeatService::recordCron()}（与 scheduler 心跳分开记录来源，后台任一来源新鲜即为正常） |
 * | `access`（异常访问检测） | {@see AnomalyDetector::run()} 与 {@see AbnormalAccessDetector::run()}，`security.anomaly_track_enabled` 关闭时不记（v10 `access_track_enabled`）；计数为五类命中与可疑 IP 数之和 |
 * | `alert` | {@see AlertEvaluateService::evaluateAll()} 评估 `metric` 规则，计数 `触发/恢复/通知`（同 v10 `fired/resolved/notified`） |
 * | `anomaly`（运营数据异常，`rule_source=analytics`） | 同上评估 `analytics` 规则 |
 * | `rollup` | {@see MetricRollupService::rollupHour()} + `rollupDay()`，计数为聚合组数 |
 * | `purge` | 指标小时/分钟 + 异常访问/封禁清理（天数同 `metric:prune`、`security:prune` 不带参数时），计数为删除行数 |
 * | `ping`（外部心跳 URL） | {@see MonitorHeartbeatPinger::ping()}：成功 1、失败 0，未配置不记 |
 *
 * 各阶段幂等（与 scheduler 同时触发也不会重复计数或重复通知），见各服务类文档。鉴权照 v10 `Monitor::cron()`：`legacy.monitor_cron_token`
 * 未配置或短于 16 字符一律 403，`hash_equals()` 比较。
 */
final class LegacyMonitorCronService
{
    public const GATE_SECONDS = 55;

    /** v10 各阶段的到期间隔（秒）。 */
    private const STAGE_DUE = ['access' => 60, 'alert' => 60, 'anomaly' => 3600, 'rollup' => 3600, 'purge' => 86400];

    /**
     * @param (Closure(string, Closure(): mixed): mixed)|null $stageOverride 仅供测试：按阶段名替换执行体（第二个参数是原执行体），
     *                                                                       验证「某阶段抛异常时其余阶段照常执行」；生产路径为空
     */
    public function __construct(
        private readonly ConfigService $configService,
        private readonly MonitorHeartbeatPinger $heartbeatPinger,
        private readonly MonitorHeartbeatService $heartbeatService,
        private readonly ?Closure $stageOverride = null,
    ) {
    }

    public function handle(Request $request): Response
    {
        $cfg   = $this->configService->get('legacy');
        $token = (string) $cfg['monitor_cron_token'];

        if ($token === '' || strlen($token) < 16) {
            return $this->json(['code' => 0, 'msg' => 'monitor cron_token not configured'], 403);
        }

        $given = (string) ($request->param('token') ?? '');
        if (!hash_equals($token, $given)) {
            return $this->json(['code' => 0, 'msg' => 'forbidden'], 403);
        }

        // ：v10 `api/controller/Monitor.php:39`——鉴权通过后，监控总开关关闭时直接回 `monitor disabled`，一个阶段都不跑。
        if (!(bool) ($this->configService->get('monitor')['enabled'] ?? true)) {
            return $this->json(['code' => 1, 'msg' => MonitorSwitch::DISABLED_MESSAGE, 'data' => []]);
        }

        return $this->json($this->run(time()));
    }

    /**
     * @return array{code: int, msg: string, data: array{took_ms: int, stages: array<int|string, mixed>, errors: array<string, string>}}
     */
    public function run(int $now): array
    {
        $t0     = microtime(true);
        $stages = [];
        $errors = [];

        try {
            $open = $this->due('cron', self::GATE_SECONDS, $now);
        } catch (Throwable $e) {
            $open           = true;
            $errors['gate'] = $e->getMessage();
        }
        if (!$open) {
            return ['code' => 1, 'msg' => 'skipped', 'data' => ['took_ms' => self::tookMs($t0), 'stages' => ['locked'], 'errors' => []]];
        }

        $this->stage($stages, $errors, 'flush', function (): int {
            app(BufferFlushAll::class)->run(new Input([]), new Output('buffer'));

            return app(MetricRollupService::class)->flushRecentMinutes()['rows'];
        });
        $this->stage($stages, $errors, 'collect', static function (): ?int {
            $result = app(ResourceSampler::class)->run();
            if (!$result['enabled']) {
                return null;
            }
            if (!$result['stored']) {
                throw new RuntimeException('Valkey 不可用，本节点资源快照未写入');
            }

            return 1;
        });
        $this->stage($stages, $errors, 'biz', static function (): int {
            app(MonitorBizSampler::class)->run();

            return 2;
        });
        $this->stage($stages, $errors, 'heartbeat', function () use ($now): int {
            $this->heartbeatService->recordCron($now);

            return 1;
        });
        $this->stage($stages, $errors, 'access', function () use ($now): ?int {
            if (($this->configService->get('security')['anomaly_track_enabled'] ?? false) !== true || !$this->due('access', self::STAGE_DUE['access'], $now)) {
                return null;
            }

            // ：另跑 IP×分钟聚合（v10 本阶段就是它），计数加上本轮落库的可疑 IP 数；须排在 alert 之前（sec.* 指标）
            return (int) array_sum(app(AnomalyDetector::class)->run()) + app(AbnormalAccessDetector::class)->run()['suspicious'];
        });
        $this->stage($stages, $errors, 'alert', function () use ($now): ?string {
            if (!$this->due('alert', self::STAGE_DUE['alert'], $now)) {
                return null;
            }
            $r = app(AlertEvaluateService::class)->evaluateAll('metric', $now);

            return $r['triggered'] . '/' . $r['recovered'] . '/' . $r['notified'];
        });
        $this->stage($stages, $errors, 'anomaly', function () use ($now): ?string {
            if (!$this->due('anomaly', self::STAGE_DUE['anomaly'], $now)) {
                return null;
            }
            $r = app(AlertEvaluateService::class)->evaluateAll('analytics', $now);

            return $r['triggered'] . '/' . $r['recovered'] . '/' . $r['notified'];
        });
        $this->stage($stages, $errors, 'rollup', function () use ($now): ?int {
            if (!$this->due('rollup', self::STAGE_DUE['rollup'], $now)) {
                return null;
            }
            $service = app(MetricRollupService::class);
            $hour    = $service->rollupHour(null);

            return $hour['groups'] + $service->rollupDay(substr($hour['bucket_start'], 0, 10) . ' 00:00')['groups'];
        });
        $this->stage($stages, $errors, 'purge', function () use ($now): ?int {
            if (!$this->due('purge', self::STAGE_DUE['purge'], $now)) {
                return null;
            }
            $monitor = $this->configService->get('monitor');
            $metric  = app(MetricPruneService::class);
            $deleted = $metric->prune((int) $monitor['metric_retain_days'])['metric_hour'] + $metric->pruneMinutes((int) $monitor['retain_min_days']);
            $access  = app(SecurityPruneService::class)->prune(SecurityPruneService::DEFAULT_DAYS, (int) ($this->configService->get('security')['anomaly_retain_days'] ?? 30));

            return $deleted + $access['access_anomaly'] + $access['ip_block'] + $access['monitor_abnormal_access'];
        });
        $this->stage($stages, $errors, 'ping', function (): ?int {
            $ok = $this->heartbeatPinger->ping();

            return $ok === null ? null : (int) $ok;
        });

        return ['code' => 1, 'msg' => 'ok', 'data' => ['took_ms' => self::tookMs($t0), 'stages' => $stages, 'errors' => $errors]];
    }

    /**
     * 照 v10 `MonitorCron::stage()`：执行一个阶段，`null` 不记入 `stages`，任何异常记进 `errors` 并记日志，不中断后续阶段。
     *
     * @param array<int|string, mixed> $stages
     * @param array<string, string>    $errors
     * @param Closure(): mixed          $fn
     */
    private function stage(array &$stages, array &$errors, string $name, Closure $fn): void
    {
        try {
            $res = $this->stageOverride !== null ? ($this->stageOverride)($name, $fn) : $fn();
            if ($res !== null) {
                $stages[$name] = $res;
            }
        } catch (Throwable $e) {
            $errors[$name] = $e->getMessage();
            Log::error('[monitor] stage ' . $name . ' failed: ' . $e->getMessage());
        }
    }

    /**
     * 到期闸门（v10 `MonitorState::due()`）：`SET NX EX`，抢到即到期，键到期前再调用都不到期；不释放。
     */
    private function due(string $key, int $seconds, int $now): bool
    {
        $store = Cache::store('redis');
        $name  = $store->getCacheKey('monitor:cron:due:' . $key);

        return RawRedis::run($store, static fn (\Redis $redis) => $redis->set($name, (string) $now, ['nx', 'ex' => $seconds])) !== false;
    }

    private static function tookMs(float $t0): int
    {
        return (int) round((microtime(true) - $t0) * 1000);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload, int $code = 200): Response
    {
        return Response::create($payload, 'json')->code($code);
    }
}
