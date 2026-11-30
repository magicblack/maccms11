<?php

declare(strict_types=1);

namespace app\common\service\oauth;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use RedisException;
use think\Cache;
use think\cache\Driver;

/**
 * OAuth `state` 的 Valkey 存取（阶段 13「系统设置与外部整合」计划任务包
 * 13D「社交登录」，v11 取舍 8：`state` 存 Valkey 带 TTL 且一次性消费，
 * 回调必须校验；`state` 不进 cookie——多域名部署下 cookie 域不一致会
 * 静默失败，且 `state` 本身经标准 OAuth2 查询串往返，不依赖 cookie 也能
 * 正确工作）。
 *
 * `consume()` 用一次 EVAL 原子完成"读出 → 若存在则删除"（GET+DEL 不拆成
 * 两次独立命令），保证并发下同一个 `state` 只可能被恰好一个请求消费
 * 成功——「重放」（同一个合法 `state` 用第二次）必须被拒绝，如果拆成
 * 两次命令，两个几乎同时到达的请求都可能在对方 DEL 之前完成 GET，
 * 都会读到同一份有效数据，一次性消费就形同虚设。
 *
 * key 只关联 `provider`，不关联"回调后跳去哪里"（Q2 设计判断，见
 * `OAuthLoginService` 类文档）——本类的存储内容天生不包含任何客户端可
 * 控制的重定向目标，从根上不存在开放重定向面。
 */
final class OAuthStateStore
{
    /** state 有效期：5 分钟，覆盖真实用户在第三方授权页上操作的耗时。 */
    private const TTL = 300;

    private const KEY_PREFIX = 'oauth:state:';

    /**
     * 一次 EVAL 原子完成"读出 → 若存在则删除"。KEYS[1] = 已带缓存前缀的
     * key。返回值存在时是原始 JSON 字符串，不存在时是 false（Lua nil 经
     * phpredis 转换后的值）。
     */
    private const CONSUME_LUA = <<<'LUA'
        local value = redis.call('GET', KEYS[1])
        if value then
            redis.call('DEL', KEYS[1])
        end
        return value
        LUA;

    public function __construct(private readonly Cache $cache)
    {
    }

    /**
     * 生成一个新 state 并把 `provider` 写入 Valkey（TTL 5 分钟）。
     *
     * 直接用 raw handler 的 `SETEX` 写原始 JSON 字符串，不走
     * `think\cache\Driver::set()`——后者的 `serialize()` 只对
     * `is_numeric()` 的值原样直传，其余一律再套一层 PHP `serialize()`，
     * 会和 `consume()`（用 raw handler 的 `EVAL`/`GET` 读回、直接
     * `json_decode()`，见下）的解码方式对不上，导致刚写入就读不回来。
     * `create()`/`consume()` 必须共用同一套"裸 JSON 字符串"编码约定。
     */
    public function create(string $provider): string
    {
        $state = bin2hex(random_bytes(32));

        try {
            $store       = $this->store();
            $prefixedKey = $store->getCacheKey(self::key($state));
            $payload     = (string) json_encode(['provider' => $provider], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            RawRedis::run($store, function (\Redis $handler) use ($prefixedKey, $payload): void {
                if ($handler->setex($prefixedKey, self::TTL, $payload) === false) {
                    throw new RedisCommandException('OAuth state 写入失败');
                }
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }

        return $state;
    }

    /**
     * 一次性消费：命中且未过期返回 `{provider: string}`，否则返回
     * null——伪造/过期/已被消费过一次（重放）三种情形在这里归一，调用方
     * 据此统一抛 `oauth_state_invalid`，不区分具体原因（避免向攻击者
     * 泄露可用于探测的信息）。
     *
     * @return array{provider: string}|null
     */
    public function consume(string $state): ?array
    {
        if ($state === '') {
            return null;
        }

        try {
            $store       = $this->store();
            $prefixedKey = $store->getCacheKey(self::key($state));

            /** @var string|false $raw */
            $raw = RawRedis::run($store, function (\Redis $handler) use ($prefixedKey) {
                $handler->clearLastError();
                $result = $handler->eval(self::CONSUME_LUA, [$prefixedKey], 1);
                if ($result === false && $handler->getLastError() !== null) {
                    throw new RedisCommandException('OAuth state 消费失败');
                }

                return $result;
            });
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !is_string($decoded['provider'] ?? null)) {
            return null;
        }

        return ['provider' => $decoded['provider']];
    }

    private static function key(string $state): string
    {
        return self::KEY_PREFIX . hash('sha256', $state);
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
