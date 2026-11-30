<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\CacheClearService;
use app\common\service\PageCacheInvalidator;

/**
 * `action_type=cache_purge`（对应 v10 `timming.php` 的 `cache`：清空模板
 * 缓存）。v11 无本地模板缓存文件（无状态铁律下不存在这类需要定时清空的
 * 本地产物），最接近的等价物是页面缓存（阶段 14B，`PageCacheInvalidator`，
 * `POST /admin/page-cache/purge` 同一套 Service），本类清的是这个。
 *
 * 参数形状照抄 `app\admin\controller\PageCache::purge()` 的二选一约束：
 * `mode=all`（全量清除）或 `mode=tags` + 非空字符串数组 `tags`。
 *
 * `mode=full`：v10 `Timming::cache()`（`application/api/controller/Timming.php:131-136`）不读参数，
 * 直接调后台 `admin/index->clear()`——定时清缓存与后台「清除缓存」效果完全相同。这里调同一个
 * `CacheClearService::clearAll()`（`POST /admin/cache/clear` 用的那个，不另写一份）：`config` 与全部已登记缓存域
 * 版本号 +1、页面缓存全清、过期搜索缓存清理。v10 迁来的 `cache` 任务一律映射成 `full`。
 *
 * **`assertParam()` 的返回值必须能被再次原样喂给 `assertParam()` 而不
 * 出错（幂等/round-trip 安全）**：`CustomScheduleTaskService` 每次保存
 * 都会把库里已存的规范化 `param` 解码后重新跑一遍 `assertParam()`（哪怕
 * 本次提交完全没碰 `param`/`action_type`，见该类文档「有效值」校验策略）。
 * `mode=all` 时**不要**在返回值里带一个 `tags` 键（哪怕是空数组）——那
 * 会在下一次保存时被上面的"`mode=all` 不许出现 `tags` 键"这条规则拒绝，
 * 相当于任务一旦以 `mode=all` 保存过，第二次保存（哪怕只改了 `description`
 * 这种无关字段）就会 422，是一个真实踩到的缺陷，不是假设。
 */
final class CachePurgeAction implements CustomScheduleActionInterface
{
    private const MODES = ['all', 'full', 'tags'];

    public function __construct(
        private readonly PageCacheInvalidator $pageCacheInvalidator,
        private readonly CacheClearService $cacheClearService,
    ) {
    }

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, ['mode', 'tags'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $mode = $raw['mode'] ?? null;
        if (!is_string($mode) || !in_array($mode, self::MODES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($mode === 'all' || $mode === 'full') {
            if (array_key_exists('tags', $raw)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            return ['mode' => $mode];
        }

        $tags = $raw['tags'] ?? null;
        if (!is_array($tags) || $tags === [] || !array_is_list($tags)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($tags as $tag) {
            if (!is_string($tag) || trim($tag) === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return ['mode' => 'tags', 'tags' => $tags];
    }

    public function execute(array $param): array
    {
        if ($param['mode'] === 'full') {
            return ['mode' => 'full', ...$this->cacheClearService->clearAll()];
        }

        $purged = $param['mode'] === 'all'
            ? $this->pageCacheInvalidator->purgeAll()
            : $this->pageCacheInvalidator->purgeByTags($param['tags'] ?? []);

        return ['mode' => $param['mode'], 'purged' => $purged];
    }
}
