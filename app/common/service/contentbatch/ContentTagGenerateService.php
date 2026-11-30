<?php

declare(strict_types=1);

namespace app\common\service\contentbatch;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AutoTagService;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSyncService;
use app\common\service\TagService;
use app\common\util\CacheKey;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;

/**
 * 批量生成标签：按选中 ids 逐条用云服务关键词
 * （{@see AutoTagService::fetch()}，v10 `mac_get_tag(name, content)`）覆盖标签，返回成功 / 失败数；不存在的 id 不计数（同 v10）。
 * 云服务失败计入失败并保持原标签（v10 把 `false` 写进标签，类别 3 偏离，同 AutoTagService 既有口径）。
 */
final class ContentTagGenerateService
{
    use ConcernsStrictIntegers;

    private const MAX_IDS = 1000;

    /** mid => [表, 缓存域, Meili 索引] */
    private const TARGETS = [
        1  => ['vod', 'vod', MeiliMid::VOD],
        2  => ['art', 'art', MeiliMid::ART],
        12 => ['manga', 'manga', MeiliMid::MANGA],
    ];

    public function __construct(
        private readonly AutoTagService $autoTagService,
        private readonly TagService $tagService,
        private readonly CacheKey $cacheKey,
        private readonly MeiliSyncService $meiliSyncService,
    ) {
    }

    /**
     * @return array{success: int, failed: int}
     */
    public function generate(int $mid, mixed $ids): array
    {
        [$table, $domain, $meiliMid] = self::TARGETS[$mid] ?? throw new ApiException(ErrorCode::ValidationFailed);
        if (!is_array($ids) || !array_is_list($ids) || $ids === [] || count($ids) > self::MAX_IDS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($ids as $id) {
            if (!$this->strictPosInt($id)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $success = 0;
        $failed  = 0;
        $touched = [];
        foreach (array_values(array_unique(array_map('intval', $ids))) as $id) {
            $row = Db::name($table)->where('id', $id)->field(['id', 'name', 'content'])->find();
            if ($row === null) {
                continue;
            }
            $tags = $this->autoTagService->fetch((string) $row['name'], (string) $row['content']);
            if ($tags === null) {
                ++$failed;

                continue;
            }
            $this->tagService->attachIds($mid, $id, $this->tagService->resolveIds($tags));
            $touched[] = $id;
            ++$success;
        }

        if ($touched !== []) {
            $this->cacheKey->bumpDomain($domain);
            $this->meiliSyncService->syncMany($meiliMid, $touched);
        }

        return ['success' => $success, 'failed' => $failed];
    }
}
