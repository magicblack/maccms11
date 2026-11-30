<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\RawRedis;
use think\facade\Cache;
use Throwable;

/**
 * 后台「测试缓存连接」：对已部署的 Valkey（`cache.stores.redis`）执行一次 `PING`。
 * v10 按表单里的 host/port 现连一台任意主机；v11 不在后台配置缓存主机，也不接受任何主机参数（不开 SSRF 面，偏离类别 2）。
 * 读超时由 `TimeoutAwareRedis` 的 `OPT_READ_TIMEOUT` 兜住，Valkey 建连后不响应时在超时内返回失败。
 */
final class CacheHealthService
{
    /**
     * @return array{ok: bool, latency_ms: int, reason: string}
     */
    public function ping(): array
    {
        $start = hrtime(true);

        try {
            $reply = RawRedis::run(Cache::store('redis'), static fn (\Redis $redis): mixed => $redis->ping());
            $ok    = $reply === true || (is_string($reply) && stripos($reply, 'PONG') !== false);
            $error = $ok ? '' : 'unexpected reply';
        } catch (Throwable $e) {
            $ok    = false;
            $error = $e->getMessage();
        }

        return [
            'ok'         => $ok,
            'latency_ms' => (int) round((hrtime(true) - $start) / 1_000_000),
            'reason'     => $error === '' ? '' : mb_substr($error, 0, 200),
        ];
    }
}
