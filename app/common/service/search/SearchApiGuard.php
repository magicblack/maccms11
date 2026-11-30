<?php

declare(strict_types=1);

namespace app\common\service\search;

use app\common\cache\RawRedis;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\util\ClientIp;
use Redis;
use RedisException;
use think\facade\Cache;

/**
 * `GET /api/search` 的按身份限频与同参数短锁。
 *
 * 计数和短锁都在 Valkey，不写节点本地磁盘。`api_rate_max = 0` 不限次数，
 * `api_dedupe_sec = 0` 不去重；两项都关闭时不访问 Valkey。
 * 连接失败、超时、命令返回 false（WRONGTYPE 等）一律放行，避免限频组件故障把搜索变成 500 或挂死。
 */
final class SearchApiGuard
{
    private const string LUA = <<<'LUA'
local dedupeTtl = tonumber(ARGV[1])
local window = tonumber(ARGV[2])
local limit = tonumber(ARGV[3])
if dedupeTtl > 0 and KEYS[1] ~= '' then
  local ok = redis.call('SET', KEYS[1], '1', 'NX', 'EX', dedupeTtl)
  if not ok then
    local ttl = redis.call('TTL', KEYS[1])
    if ttl < 1 then ttl = 1 end
    return {1, ttl}
  end
end
if KEYS[2] ~= '' then
  local n = redis.call('INCR', KEYS[2])
  if n == 1 then redis.call('EXPIRE', KEYS[2], window) end
  if n > limit then
    local ttl = redis.call('TTL', KEYS[2])
    if ttl < 1 then ttl = 1 end
    return {2, ttl}
  end
end
return {0, 0}
LUA;

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @throws ApiException 超限或短锁命中：429 too_many_requests，带 Retry-After
     */
    public function assertAllowed(int $userId, string $ip, array $query, string $lang): void
    {
        $config = $this->configService->get('search');
        // 读侧下界。删掉 clamp、负数原样进入 Lua 时，第一次请求就会 429。
        $max    = $this->clamp((int) ($config['api_rate_max'] ?? 120), 0, 100000);
        $window = $this->clamp((int) ($config['api_rate_window_sec'] ?? 60), 1, 86400);
        $dedupe = $this->clamp((int) ($config['api_dedupe_sec'] ?? 1), 0, 60);

        // 0 = 不限。删掉这句后，上限 0 会按「超过 0 次」拒绝，用例 5 变红。
        $rateKey   = $max    === 0 ? '' : $this->rateKey($this->identity($userId, $ip), $window);
        $dedupeKey = $dedupe === 0 ? '' : $this->dedupeKey($this->identity($userId, $ip), $query, $lang);
        if ($rateKey === '' && $dedupeKey === '') {
            return;
        }

        $store = Cache::store('redis');
        try {
            $raw = RawRedis::run($store, fn (Redis $handler): mixed => $handler->eval(
                self::LUA,
                [
                    $dedupeKey === '' ? '' : $store->getCacheKey($dedupeKey),
                    $rateKey   === '' ? '' : $store->getCacheKey($rateKey),
                    (string) $dedupe,
                    (string) $window,
                    (string) $max,
                ],
                2,
            ));
        } catch (RedisException) {
            return;
        }

        if (!is_array($raw) || !isset($raw[0]) || (int) $raw[0] === 0) {
            return;
        }

        $retry = max(1, (int) ($raw[1] ?? 1));
        throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $retry]);
    }

    /**
     * 已登录用会员 id。游客只按 IP（IPv6 /64），不拼访客标识：Cookie 和 UA 由客户端控制，拼进键里可以每次换一个就换配额。
     */
    private function identity(int $userId, string $ip): string
    {
        if ($userId > 0) {
            return 'u:' . $userId;
        }

        return 'ip:' . ClientIp::rateLimitBucket($ip);
    }

    private function rateKey(string $identity, int $window): string
    {
        return 'search-api-rate:' . hash('sha256', $identity) . ':' . intdiv(time(), $window);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function dedupeKey(string $identity, array $query, string $lang): string
    {
        $parts = [
            'lang'     => $lang,
            'module'   => (string) ($query['module'] ?? ''),
            'page'     => (string) ($query['page'] ?? ''),
            'per_page' => (string) ($query['per_page'] ?? ''),
            'wd'       => (string) ($query['wd'] ?? ''),
        ];
        ksort($parts);

        return 'search-api-dedupe:' . hash('sha256', $identity . '|' . http_build_query($parts));
    }

    private function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }
}
