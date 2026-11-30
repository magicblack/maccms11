<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\CacheKey;
use app\common\util\CacheShapeDomainRegistry;

/**
 * 后台「清除缓存」：v10 清运行缓存
 * （`_cache_clear()`）再强制清搜索结果缓存（`VodSearch::clearOldResult(true)`）。
 *
 * v11 的对应动作，等价于依次执行四条运维命令的效果（供改库后的兜底 / 站长手工清缓存）：
 *
 * 1. `config:cache-bump`：`config` 域版本号 +1；
 * 2. `cache:bump-shapes`：`CacheShapeDomainRegistry` 登记的每个缓存域版本号 +1；
 * 3. 页面缓存全量清除（同 `POST /admin/page-cache/purge {"all":true}`，SCAN + DEL，不 FLUSHDB）；
 * 4. 搜索结果缓存清理（同 `search:cache-clear`，即 v10 `clearOldResult()`：只删已过 `cache_minutes` 窗口的行，
 *    v10 `force` 只是取消了对 `vod_actor` 字段行的豁免，v11 没有这条豁免）。
 *
 * 全部是版本号提升 / 按前缀 SCAN 删除，**不对 Valkey 做 FLUSHDB/FLUSHALL**（仓库铁律）。
 */
final class CacheClearService
{
    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
        private readonly SearchService $searchService,
    ) {
    }

    /**
     * @return array{domains: array<string, int>, page_cache_purged: int, search_cache_cleared: int}
     */
    public function clearAll(): array
    {
        $domains = [];
        foreach (['config', ...CacheShapeDomainRegistry::domains()] as $domain) {
            $domains[$domain] = $this->cacheKey->bumpDomain($domain);
        }

        return [
            'domains'              => $domains,
            'page_cache_purged'    => $this->pageCacheInvalidator->purgeAll(),
            'search_cache_cleared' => $this->searchService->clearExpiredCache(),
        ];
    }
}
