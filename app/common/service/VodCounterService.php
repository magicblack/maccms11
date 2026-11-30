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
 * 前台影片计数接入（阶段 2D「前台接口与计数」2D1「接入方 1/2」）：点击
 * 计数。业务逻辑只到「校验可见性 → 调用 `CounterBuffer::incr()`」为止，
 * 具体累加与落库延后到缓冲刷写（本类不直接碰 Valkey key、不直接改业务表）。
 *
 * 播放失败/切换上报（原 `reportPlayFail()`）已在阶段 12「后台管理全集」
 * 计划任务包 12C 独立审核裁定中整体搬到
 * `app\common\service\playfail\PlayFailReportService::report()`——`POST
 * /api/vods/{id}/play-fail`（本类原调用方 `app\api\controller\Vod::playFail()`）
 * 与 `POST /api/play-fails` 两个端点必须共享同一份限流与线路存在性校验，
 * 否则前者会成为绕过后者防滥用设计的后门（两扇门通向同一张 `vod_play_fail`
 * 表，只给一扇门装锁没有意义）。不保留这里的旧实现，避免出现两份可能
 * 分叉的判定逻辑。
 */
final class VodCounterService
{
    private const CACHE_TTL = 300;

    public function __construct(
        private readonly CounterBuffer $counterBuffer,
        private readonly CacheKey $cacheKey,
    ) {
    }

    /**
     * `POST /api/vods/{id}/hit`：只有可见影片（`status=1` 且未回收）才计数，
     * 不可见（含不存在）一律 404，不区分「存在但不可见」。
     *
     * @return array{hits: int, hits_day: int, hits_week: int, hits_month: int} 计数后的四个点击数（落库快照 + 本次）
     */
    public function hit(int $id): array
    {
        if (!$this->isVisible($id)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        // ：回显计数（v10 `ajax/hits`），快照必须在 incr 之前读，见 HitsRoller。
        $snapshot = HitsRoller::snapshot('vod', $id);
        $pending  = $this->counterBuffer->peek('vod_hits', (string) $id, 'hits');
        $this->counterBuffer->incr('vod_hits', (string) $id, 'hits');

        return HitsRoller::roll($snapshot, $snapshot['hits_at'], time(), $pending);
    }

    /**
     * 旧入口供应 `detail_inc_hits`：只给 `hits` 加 1，不动
     * `hits_day`/`hits_week`/`hits_month`/`hits_at`。v10 不看影片是否启用，也不会因影片不存在报错，
     * 所以这里**不做可见性判断、不抛 404**；不存在的 id 不入缓冲（避免任意 id 撑大缓冲 hash），
     * 存在性判定带缓存。
     */
    public function hitTotal(int $id): void
    {
        $key    = $this->cacheKey->make('vod', '_', 'hit-exists:' . $id);
        $cached = $this->cacheKey->get($key);
        if ($cached === null) {
            $cached = Db::name('vod')->where('id', $id)->value('id') !== null;
            $this->cacheKey->put($key, $cached, self::CACHE_TTL);
        }

        if ((bool) $cached) {
            $this->counterBuffer->incr('vod_hits_total', (string) $id, 'hits');
        }
    }

    private function isVisible(int $id): bool
    {
        $key    = $this->cacheKey->make('vod', '_', 'hit-visible:' . $id);
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return (bool) $cached;
        }

        $row = Db::name('vod')->where('id', $id)->field(['status', 'recycled_at'])->find();

        $visible = $row !== null && (int) $row['status'] === 1 && $row['recycled_at'] === null;

        $this->cacheKey->put($key, $visible, self::CACHE_TTL);

        return $visible;
    }
}
