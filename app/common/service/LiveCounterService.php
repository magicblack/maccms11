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
 * 前台直播频道点击计数接入（阶段 4D「前台与计数」计划，口径同 3C
 * `ArtCounterService`）：`POST /api/lives/{id}/hit`。业务逻辑只到
 * 「校验可见性 → 调用 `CounterBuffer::incr()`」为止，具体累加与落库延后到
 * 缓冲刷写（`LiveHitsFlusher`）。可见性口径同 `LivePublicService`：
 * 只看 `status=1`，不看所属分类是否停用、无分类（`cate_id=0`）同样计数，
 * 不判 `recycled_at`（`live` 没有这一列）。
 */
final class LiveCounterService
{
    private const CACHE_TTL = 300;

    public function __construct(
        private readonly CounterBuffer $counterBuffer,
        private readonly CacheKey $cacheKey,
    ) {
    }

    /**
     * 只有可见频道才计数，不可见（含不存在）一律 404，不区分「存在但不可见」。
     *
     * @return array{hits: int, hits_day: int, hits_week: int, hits_month: int} 计数后的四个点击数（落库快照 + 本次）
     */
    public function hit(int $id): array
    {
        if (!$this->isVisible($id)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        // ：回显计数（v10 `ajax/hits`），快照必须在 incr 之前读，见 HitsRoller。
        $snapshot = HitsRoller::snapshot('live', $id);
        $pending  = $this->counterBuffer->peek('live_hits', (string) $id, 'hits');
        $this->counterBuffer->incr('live_hits', (string) $id, 'hits');

        return HitsRoller::roll($snapshot, $snapshot['hits_at'], time(), $pending);
    }

    private function isVisible(int $id): bool
    {
        $key    = $this->cacheKey->make('live', '_', 'hit-visible:' . $id);
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return (bool) $cached;
        }

        $row = Db::name('live')->where('id', $id)->field(['status'])->find();

        $visible = $row !== null && (int) $row['status'] === 1;

        $this->cacheKey->put($key, $visible, self::CACHE_TTL);

        return $visible;
    }
}
