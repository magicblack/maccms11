<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\CacheKey;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * `site` 表整表缓存读（阶段 18W「多站（站群）能力」计划任务包 18W-3
 * 「请求识别与站点模板落地」，设计见
 *  第 5 节）。
 *
 * 结构照抄 `DomainResolver::loadWhitelist()`「整表缓存一份、写操作后
 * `bumpDomain()` 整体失效」的既有写法——`site` 表与 `domain` 表一样是运营
 * 量级的小表，不需要按行开 key。只缓存 `status=1`（启用）的行：`find()`
 * 对禁用或不存在的 `id` 一律返回 `null`，调用方（`SitePresentationResolver`）
 * 据此把"站点被禁用"与"站点不存在"统一处理成"回落默认站点"，与
 * `domain.status=0` 的既有语义对齐（设计文档第 1.4 节）。
 *
 * ## Valkey/MySQL 降级语义（与 `DomainResolver` 同一取舍）
 *
 * Valkey 不可达时降级为直接查库；查库也失败时返回空表——`find()` 对任意
 * `id` 都返回 `null`，等价于"这个站点当前查不到"，调用方按既有的"禁用/
 * 不存在"分支处理，回落默认站点的全局配置，不拒绝请求、不向上抛异常。
 * 这正是设计文档第 4 节「`site_id` 解析降级」要求的"退回默认站点，不是
 * 拒绝请求"在 `site` 表这一侧的对应实现。
 */
final class SiteResolver
{
    private const CACHE_TTL = 300;

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    /**
     * @return array{id: int, name: string, keywords: string, description: string, template_dir: string, mob_template_dir: string, html_dir: string, ads_dir: string, status: int}|null
     */
    public function find(int $id): ?array
    {
        return $this->loadCatalog()[$id] ?? null;
    }

    /**
     * 全部启用状态的站点 id（阶段 18W「多站（站群）能力」计划任务包
     * 18W-5「多站 SEO 集成、预热与推送按站点扇出」新增）：预热任务/SEO
     * 推送按站点扇出时，用它枚举"除默认站点外，还有哪些启用中的具体
     * 站点"，不重新查库、复用同一份整表缓存。升序返回，保证扇出顺序
     * 稳定可复现（同一次任务多次登记/重试时目标顺序一致）。
     *
     * @return array<int, int>
     */
    public function allEnabledIds(): array
    {
        $ids = array_keys($this->loadCatalog());
        sort($ids);

        return $ids;
    }

    /**
     * `site` 表任一写入点（`SiteService` 的 create/update/delete/updateStatus）
     * 之后必须调用，使整表缓存立即失效。
     */
    public function invalidate(): void
    {
        $this->cacheKey->bumpDomain('site_resolve');
    }

    /**
     * @return array<int, array{id: int, name: string, keywords: string, description: string, template_dir: string, mob_template_dir: string, html_dir: string, ads_dir: string, status: int}>
     */
    private function loadCatalog(): array
    {
        $key = null;

        try {
            $key = $this->cacheKey->make('site_resolve', '_', 'catalog:ads_dir');

            $cached = Cache::store('redis')->get($key);
            if ($cached !== null) {
                /** @var array<int, array{id: int, name: string, keywords: string, description: string, template_dir: string, mob_template_dir: string, html_dir: string, ads_dir: string, status: int}> $cached */
                return $cached;
            }
        } catch (Throwable $e) {
            Log::warning('SiteResolver::loadCatalog() 读取 Valkey 缓存失败，降级为直接查库：' . $e->getMessage());
        }

        try {
            $rows = Db::name('site')->where('status', 1)->select()->toArray();
        } catch (Throwable $e) {
            Log::error('SiteResolver::loadCatalog() 查库也失败，本次按不存在任何站点处理（回落默认站点）：' . $e->getMessage());

            return [];
        }

        $map = [];
        foreach ($rows as $row) {
            $id       = (int) $row['id'];
            $map[$id] = [
                'id'               => $id,
                'name'             => (string) $row['name'],
                'keywords'         => (string) $row['keywords'],
                'description'      => (string) $row['description'],
                'template_dir'     => (string) $row['template_dir'],
                'mob_template_dir' => (string) $row['mob_template_dir'],
                'html_dir'         => (string) $row['html_dir'],
                'ads_dir'          => (string) $row['ads_dir'],
                'status'           => (int) $row['status'],
            ];
        }

        if ($key !== null) {
            try {
                Cache::store('redis')->set($key, $map, self::CACHE_TTL);
            } catch (Throwable $e) {
                Log::warning('SiteResolver::loadCatalog() 写回 Valkey 缓存失败，不影响本次返回结果：' . $e->getMessage());
            }
        }

        return $map;
    }
}
