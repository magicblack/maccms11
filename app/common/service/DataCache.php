<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\CacheKey;

/**
 * 内容数据缓存。
 *
 * v10 各模型的 `listCacheData()`/`infoData()`（`Vod.php:622-698` 等）在 `cache_core==0` 时不读也不写缓存、每次查库，
 * `==1` 时按 `cache_time` 秒缓存（`Init.php:124-127`：`intval < 1` 时取 60）。v11 对应这些读取点的 service
 * （逐点对照见 ）把 `CacheKey::get()`/`put()` 换成本类：
 * key 仍由 `CacheKey::make()` 拼（带版本号，后台写操作 `bumpDomain()` 后立即失效），开关与 TTL 统一读 `page_cache` scope。
 */
final class DataCache
{
    /**
     * ：影片公开数据（列表、详情、标签列表、含影片的搜索结果）的缓存寿命**上限**（秒）。
     *
     * 作者 2026-11-09 定的取舍：采集入库不再 `bumpDomain('vod')`，采到的新片/新集数最多晚 10 分钟
     * 出现（后台保存、下架、回收站、批量修改仍然立即作废）。所以影片的公开数据缓存必须有硬上限：
     * `page_cache.data_ttl_seconds` 或标签 `cachetime` 比它更大时按 600，配置只能更短、不能更长。
     */
    public const VOD_PUBLIC_MAX_TTL_SECONDS = 600;

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly ConfigService $configService,
    ) {
    }

    public function enabled(): bool
    {
        return (bool) ($this->configService->get('page_cache')['core_enabled'] ?? true);
    }

    public function ttl(): int
    {
        $seconds = (int) ($this->configService->get('page_cache')['data_ttl_seconds'] ?? 3600);

        return $seconds < 1 ? 60 : $seconds;
    }

    /** 开关关闭时恒为未命中（`null`），调用方走既有的「未命中 → 查库」分支。 */
    public function get(string $key): mixed
    {
        return $this->enabled() ? $this->cacheKey->get($key) : null;
    }

    /**
     * 读缓存并绕过 L0 请求内备忘：单飞等待方用它观察赢家刚写入的结果，
     * 详见 {@see CacheKey::getFresh()}。开关关闭时仍返回 `null`。
     */
    public function getFresh(string $key): mixed
    {
        return $this->enabled() ? $this->cacheKey->getFresh($key) : null;
    }

    /**
     * @param int|null $ttl 秒；null 取全站数据缓存时长（v10 标签的 `cachetime` 由调用方传入，）
     */
    public function put(string $key, mixed $value, ?int $ttl = null): void
    {
        if ($this->enabled()) {
            $this->cacheKey->put($key, $value, $ttl ?? $this->ttl());
        }
    }
}
