<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\CacheKey;
use app\common\util\HitsRoller;
use think\facade\Db;

/**
 * 前台漫画点击计数接入（阶段 3C「文章漫画前台」计划，口径同 2D1
 * `VodCounterService::hit()`）：`POST /api/mangas/{id}/hit`。业务逻辑只到
 * 「校验可见性 → 调用 `CounterBuffer::incr()`」为止，具体累加与落库延后到
 * 缓冲刷写（`MangaHitsFlusher`）。v10 没有漫画点击计数接口，本端点是 v11
 * 新增（阶段计划「已知差异」）。
 */
final class MangaCounterService
{
    private const CACHE_TTL = 300;

    public function __construct(
        private readonly CounterBuffer $counterBuffer,
        private readonly CacheKey $cacheKey,
    ) {
    }

    /**
     * 只有可见漫画（`status=1` 且未回收）才计数，不可见（含不存在）一律
     * 404，不区分「存在但不可见」。
     *
     * @return array{hits: int, hits_day: int, hits_week: int, hits_month: int} 计数后的四个点击数（落库快照 + 本次）
     */
    public function hit(int $id): array
    {
        if (!$this->isVisible($id)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        // ：回显计数（v10 `ajax/hits`），快照必须在 incr 之前读，见 HitsRoller。
        $snapshot = HitsRoller::snapshot('manga', $id);
        $pending  = $this->counterBuffer->peek('manga_hits', (string) $id, 'hits');
        $this->counterBuffer->incr('manga_hits', (string) $id, 'hits');

        return HitsRoller::roll($snapshot, $snapshot['hits_at'], time(), $pending);
    }

    private function isVisible(int $id): bool
    {
        $key    = $this->cacheKey->make('manga', '_', 'hit-visible:' . $id);
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return (bool) $cached;
        }

        $row = Db::name('manga')->where('id', $id)->field(['status', 'recycled_at'])->find();

        $visible = $row !== null && (int) $row['status'] === 1 && $row['recycled_at'] === null;

        $this->cacheKey->put($key, $visible, self::CACHE_TTL);

        return $visible;
    }
}
