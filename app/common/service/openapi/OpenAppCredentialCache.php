<?php

declare(strict_types=1);

namespace app\common\service\openapi;

use RedisException;
use think\facade\Cache;
use think\facade\Log;

/**
 * 应用凭据缓存（阶段 15「API 平台」计划任务包 15A，v11 取舍 7：「禁用应用
 * 必须立即生效，不等缓存过期：凭据缓存以应用 id 为键，状态变更时精确
 * 失效」）。
 *
 * 与 `app\common\util\CacheKey` 的整域版本号失效（`bumpDomain()`）刻意
 * 不同：那一套失效粒度是"域"，任何一个应用状态变化都会连带打掉全部应用的
 * 缓存条目，不是取舍 7 要求的"精确"。这里直接对单个应用 id 的 key 做
 * `delete()`，只影响这一个应用，其它应用的缓存条目不受影响。
 *
 * key 只用 `open_app.id`（不用 `app_key`）：`GET/PUT/DELETE
 * /admin/open-apps/:id` 等后台管理端点天然按 id 操作；15B 的鉴权中间件
 * 收到的是 `X-App-Key` 请求头，按 `app_key` 的唯一索引查一次 `open_app`
 * 拿到 `id` 后即可复用同一份缓存——这一步是索引命中的单行查询，成本很低，
 * 不需要为它另建一层 `app_key -> id` 缓存（本包不为 15B 尚不存在的消费方
 * speculative 地建一层用不上的索引缓存）。
 */
final class OpenAppCredentialCache
{
    private const TTL = 300;

    private function key(int $id): string
    {
        return 'open_app:cred:' . $id;
    }

    /**
     * Valkey 不可达时按「未命中」处理（返回 `null`）——`OpenAppService::
     * getEffective()` 据此直接查库，拿到的是当下真实的 `status`/`scope`，
     * 不会比命中一份陈旧缓存更不安全（阶段 19V-2）。
     *
     * @return array<string, mixed>|null
     */
    public function get(int $id): ?array
    {
        try {
            /** @var array<string, mixed>|null $cached */
            $cached = Cache::store('redis')->get($this->key($id));

            return $cached;
        } catch (RedisException $e) {
            Log::warning("OpenAppCredentialCache::get() 读取 Valkey 失败，按未命中处理：id={$id}，" . $e->getMessage());

            return null;
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function put(int $id, array $payload): void
    {
        try {
            Cache::store('redis')->set($this->key($id), $payload, self::TTL);
        } catch (RedisException $e) {
            Log::warning("OpenAppCredentialCache::put() 写入 Valkey 失败，放弃回写：id={$id}，" . $e->getMessage());
        }
    }

    /** 精确失效：只删这一个应用的缓存条目，不等 TTL 自然过期。 */
    public function forget(int $id): void
    {
        Cache::store('redis')->delete($this->key($id));
    }
}
