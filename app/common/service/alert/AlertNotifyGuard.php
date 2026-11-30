<?php

declare(strict_types=1);

namespace app\common\service\alert;

use app\common\service\ConfigService;
use Closure;
use think\Cache;
use think\facade\Log;
use Throwable;

/**
 * 告警风暴防护（，对齐总表 P2-10；v10 `application/common/util/AlertNotifier.php:14-113` 与 `PushCircuit.php`）。
 * 对**所有渠道含 mail** 生效。 起按 v10 分两级：本轮条数/耗时与每小时预算按**事件**判定与记账（{@see preflight()}、
 * {@see finishEvent()}，一条事件发往多个渠道只算一次），熔断按**渠道**（{@see circuitOpen()}、{@see recordChannel()}）。
 * 「按渠道测试」（`POST /admin/alert-channels/{channel}/test`）照 v10 先 {@see resetCircuit()} 再走同一条投递路径。四层：
 *
 * 1. **单次评估条数上限**（`monitor.notify_max_per_run`，默认 5，下限 1）：本轮已发出的事件数达到上限，剩余的 `skipped_run_cap`；
 * 2. **单次评估时间预算**（`monitor.notify_time_budget_ms`，默认 8000，下限 500）：本轮发送累计耗时达到预算，剩余的同样 `skipped_run_cap`
 *    （两者都是「本轮」维度的限制，同一个分类）；
 * 3. **每小时全局预算**（`monitor.notify_budget_hour`，默认 20，`0` 不限）：只约束**触发**通知，**恢复通知不占预算也不受它约束**；
 *    只有至少成功发出一条才扣减（失败不扣）；超出的触发通知 `skipped_budget`；
 * 4. **渠道熔断**：同一渠道连续失败 5 次熔断 1800 秒（`skipped_circuit`，传输层零调用）；冷却结束放行一次探测，成功即恢复（清零），
 *    失败立即重新熔断（失败计数仍在阈值上）。成功时只清零失败计数，不动 `open_until`：冷却结束后它已经是过去的时刻，判定天然不再生效，删它没有可观察的效果。
 *
 * 被防护跳过的事件照常写入 `alert_event`（`notify_result` 记 `skipped:<分类>`，不推进 `notify_ts`），与 v10「事件入库、只是不外发」一致。
 *
 * **状态全部在 Valkey**（无状态铁律；键前缀 `alert:notify:`）。**Valkey 不可用时 fail-open**：读取失败按「放行」、写入失败忽略，
 * 只记 warning——不能因为监控自己的依赖挂了就收不到告警；与全局中间件 `ThrottleService` / `IpBlockService` 的既有口径一致。
 * 同一进程内首次失败后，`TimeoutAwareRedis` 的请求内短路让后续触达不再各等一次读超时。
 *
 * 时间一律取 {@see self::now()} / {@see self::nowMs()}（可用 {@see self::setClock()} 注入，测试推进 1800 秒、模拟慢传输都靠它），
 * 熔断到期判定用存下来的绝对时间戳比较，不依赖 Valkey TTL（TTL 只是清理兜底）。
 */
final class AlertNotifyGuard
{
    public const SKIPPED_RUN_CAP = 'skipped_run_cap';
    public const SKIPPED_BUDGET  = 'skipped_budget';
    public const SKIPPED_CIRCUIT = 'skipped_circuit';

    public const CIRCUIT_FAIL_THRESHOLD = 5;
    public const CIRCUIT_OPEN_SECONDS   = 1800;

    private const KEY_PREFIX = 'alert:notify:';

    private int $sentThisRun = 0;

    private int $spentMsThisRun = 0;

    private ?Closure $clockMs = null;

    public function __construct(
        private readonly Cache $cache,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * 注入时钟（毫秒）；`null` 恢复真实时钟。仅供测试。
     */
    public function setClock(?Closure $clockMs): void
    {
        $this->clockMs = $clockMs;
    }

    public function nowMs(): int
    {
        return $this->clockMs !== null ? ($this->clockMs)() : (int) (microtime(true) * 1000);
    }

    public function now(): int
    {
        return intdiv($this->nowMs(), 1000);
    }

    /**
     * 一轮 `alert:evaluate` 开始：重置本轮计数。
     */
    public function beginRun(): void
    {
        $this->sentThisRun    = 0;
        $this->spentMsThisRun = 0;
    }

    /**
     * 一条事件发送前的判定（v10 `AlertNotifier::notify()` :79-105，按「事件」计，不按渠道）：本轮条数、本轮耗时、每小时预算（只约束触发通知）。
     * 返回 `null` 放行，否则返回跳过原因（`SKIPPED_*`）；渠道熔断另见 {@see circuitOpen()}。
     */
    public function preflight(bool $isTrigger): ?string
    {
        $config = $this->configService->get('monitor');

        if ($this->sentThisRun >= max(1, (int) $config['notify_max_per_run'])) {
            return self::SKIPPED_RUN_CAP;
        }

        if ($this->spentMsThisRun >= max(500, (int) $config['notify_time_budget_ms'])) {
            return self::SKIPPED_RUN_CAP;
        }

        $limit = (int) $config['notify_budget_hour'];
        if ($isTrigger && $limit > 0 && $this->hourlyUsed() >= $limit) {
            return self::SKIPPED_BUDGET;
        }

        return null;
    }

    /**
     * 一条事件的各渠道发完后记账（v10 :125-131）：耗时总是累计；至少发出一条才计入本轮条数，触发通知再扣一个每小时预算
     * （失败不扣：否则一个坏渠道在几十分钟内就能耗尽额度、饿死健康告警）。
     */
    public function finishEvent(bool $isTrigger, bool $anySent, int $elapsedMs): void
    {
        $this->spentMsThisRun += max(0, $elapsedMs);
        if (!$anySent) {
            return;
        }
        ++$this->sentThisRun;
        if ($isTrigger) {
            $this->safely(function (): void {
                $this->cache->store('redis')->set($this->budgetKey(), $this->hourlyUsed() + 1, 7200);
            });
        }
    }

    /**
     * 单个渠道一次发送的熔断记账（v10 `PushCircuit::record()`）：成功清零失败计数，失败累计、到阈值熔断。
     */
    public function recordChannel(string $channel, bool $ok): void
    {
        $this->safely(function () use ($channel, $ok): void {
            $store = $this->cache->store('redis');
            if ($ok) {
                $store->delete($this->failsKey($channel));

                return;
            }

            $fails = $this->intValue($store->get($this->failsKey($channel))) + 1;
            $store->set($this->failsKey($channel), $fails, 86400);
            if ($fails >= self::CIRCUIT_FAIL_THRESHOLD) {
                $store->set($this->openKey($channel), $this->now() + self::CIRCUIT_OPEN_SECONDS, self::CIRCUIT_OPEN_SECONDS * 2);
            }
        });
    }

    /** 清掉渠道的熔断状态（v10 `PushCircuit::reset()`，按渠道测试前调用：站长正是要靠测试确认「修好了没有」）。 */
    public function resetCircuit(string $channel): void
    {
        $this->safely(function () use ($channel): void {
            $store = $this->cache->store('redis');
            $store->delete($this->failsKey($channel));
            $store->delete($this->openKey($channel));
        });
    }

    public function circuitOpen(string $channel): bool
    {
        return (bool) $this->safely(function () use ($channel): bool {
            $until = $this->intValue($this->cache->store('redis')->get($this->openKey($channel)));

            return $until > $this->now();
        }, false);
    }

    private function hourlyUsed(): int
    {
        return (int) $this->safely(fn (): int => $this->intValue($this->cache->store('redis')->get($this->budgetKey())), 0);
    }

    private function budgetKey(): string
    {
        return self::KEY_PREFIX . 'budget:' . date('YmdH', $this->now());
    }

    private function failsKey(string $channel): string
    {
        return self::KEY_PREFIX . 'circuit:' . $channel . ':fails';
    }

    private function openKey(string $channel): string
    {
        return self::KEY_PREFIX . 'circuit:' . $channel . ':open_until';
    }

    private function intValue(mixed $value): int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : 0;
    }

    /**
     * Valkey 不可用 / 返回异常数据时 fail-open：返回 `$fallback`（默认 null），只记 warning，绝不抛。
     */
    private function safely(callable $fn, mixed $fallback = null): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            Log::warning('AlertNotifyGuard：Valkey 不可用或数据异常，防护按放行处理（fail-open）：' . $e->getMessage());

            return $fallback;
        }
    }
}
