<?php

declare(strict_types=1);

namespace app\common\buffer;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\job\Buffer\FlushJob;
use app\common\service\ConfigService;
use Redis;
use think\facade\Cache;
use think\facade\Log;
use think\facade\Queue;
use Throwable;

/**
 * 累加计数缓冲的写入端（2026-09-11 计划「异步批量写入」/「阶段 2D」2D1）。
 *
 * 业务代码只调 `incr()`，不直接碰 Valkey key（无状态铁律 + 计划「设计」
 * 公共约定）。`name`/`field` 必须已在 `config/buffer.php` 登记，否则视为
 * 编码错误直接抛异常（不吞）；只有真正的 Valkey 连接/命令异常才按计划
 * 「降级」策略吞掉并记 warning。
 *
 * 原始命令统一经 `RawRedis::run()`，与共享驱动方法共用请求内短路标记。
 * 命令失败在回调内抛 `RedisCommandException`，由既有 `catch (Throwable)`
 * 降级并记 warning，不阻塞业务请求。
 */
final class CounterBuffer
{
    public function __construct(
        private readonly BufferRegistry $registry,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * 读尚未 flush 的增量。`driver=sync` 时增量已在库里，恒返回 0。
     * Valkey 故障与 `incr()` 同样降级为 0，不阻断详情渲染。
     */
    public function peek(string $name, string $member, string $field): int
    {
        $this->registry->assertKnownField($name, $field);

        try {
            $cfg = $this->configService->get('buffer');
            if ($cfg['driver'] === 'sync') {
                return 0;
            }

            $store = Cache::store('redis');

            return (int) RawRedis::run($store, static function (Redis $redis) use ($store, $name, $field, $member): int {
                $raw = $redis->hGet($store->getCacheKey(BufferKeys::counter($name, $field)), $member);
                if ($raw === false) {
                    return 0;
                }

                return (int) $raw;
            });
        } catch (Throwable $e) {
            Log::record(
                sprintf('buffer counter peek 失败 name=%s member=%s field=%s: %s', $name, $member, $field, $e->getMessage()),
                'warning',
            );

            return 0;
        }
    }

    public function incr(string $name, string $member, string $field, int $by = 1): void
    {
        $this->registry->assertKnownField($name, $field);

        // 独立审核 P0-1 返工：`try` 必须把 `configService->get('buffer')` 也
        // 包进来，不能只包 Redis 那几行——`ConfigService::get()` 内部直接裸调
        // `Cache::store('redis')->get()`（见该类文档），本身完全没有异常
        // 保护。此前 `try` 只从 `Cache::store('redis')` 那行开始，`get('buffer')`
        // 抛出的 Valkey 连接异常会直接冒穿 `incr()`——本类是全局中间件
        // `AccessLogSampler` 唯一的写入路径，等于让"未登录 401"这种最基础的
        // 请求也会在 Valkey 不可达时变成 500（审核方用真实 HTTP 服务器基线
        // 对照实测：`/admin/auth/me` 未登录，Valkey stopped 时 3/3 复现 500）。
        // 保护做在这里（`incr()` 内部）而不是调用方（如 `AccessLogSampler`），
        // 理由同 17B 的既定做法：单点保证「本方法永不抛」，不靠每个调用点
        // 自觉重复 try/catch。
        try {
            $cfg = $this->configService->get('buffer');

            if ($cfg['driver'] === 'sync') {
                $this->registry->flusher($name)->upsertChunk([$member => [$field => $by]]);

                return;
            }

            $store = Cache::store('redis');
            $write = function (Redis $redis) use ($store, $name, $field, $member, $by, $cfg): void {
                if ($redis->hIncrBy($store->getCacheKey(BufferKeys::counter($name, $field)), $member, $by) === false) {
                    throw new RedisCommandException('缓冲计数写入失败');
                }

                $pending = $redis->incr($store->getCacheKey(BufferKeys::pending($name)));
                if ($pending === false) {
                    throw new RedisCommandException('缓冲待刷计数写入失败');
                }

                $threshold = ((int) $cfg['batch_size']) * ((int) $cfg['backlog_multiplier']);
                if ($pending >= $threshold) {
                    $this->maybeDispatchFlush($redis, $store, $name, (int) $cfg['interval']);
                }
            };
            RawRedis::run($store, $write);
        } catch (Throwable $e) {
            // 计划「降级」：计数类吞掉异常，记 warning 日志（含 name、member），
            // 请求照常成功——一次点击/上报丢失比因为 Valkey 抖动就整条请求 500
            // 划算得多。
            Log::record(
                sprintf('buffer counter incr 失败 name=%s member=%s field=%s: %s', $name, $member, $field, $e->getMessage()),
                'warning',
            );
        }
    }

    /**
     * @param \think\cache\Driver $store
     */
    private function maybeDispatchFlush(Redis $redis, $store, string $name, int $intervalSeconds): void
    {
        $triggerKey = $store->getCacheKey(BufferKeys::trigger($name));
        $intervalMs = max($intervalSeconds, 1) * 1000;

        $redis->clearLastError();
        $acquired = $redis->set($triggerKey, '1', ['nx', 'px' => $intervalMs]);
        if ($acquired === false && $redis->getLastError() !== null) {
            throw new RedisCommandException('缓冲刷新触发标记写入失败');
        }
        if ($acquired === true) {
            Queue::push(FlushJob::class, ['name' => $name], 'buffer.flush');
        }
    }
}
