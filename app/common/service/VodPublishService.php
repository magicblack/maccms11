<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\util\CacheKey;
use Redis;
use think\facade\Cache;
use think\facade\Db;

/**
 * `php think vod:publish-due`（阶段 2B「影片核心」计划做法：v10
 * `VodPublishService::publishDue()`）：取 `status IN (3,4) AND published_at
 * <= NOW()` 按 `published_at, id` 升序，逐行条件更新为已审，防并发重复上架。
 */
final class VodPublishService
{
    private const LOCK_TTL_MS = 30000;

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    /**
     * Valkey `SET NX PX` 互斥锁：另一个实例正在跑时本次直接返回 0，不做任何
     * 处理（防多实例同时跑）——真正的「每条只上架一次」保证来自下面按
     * `id + status IN (3,4) + published_at <= NOW()` 的条件 `UPDATE`，这把锁
     * 只是避免多个 worker/scheduler 同时重复扫描同一批到期行。
     */
    public function publishDue(int $limit): int
    {
        $store   = Cache::store('redis');
        $lockKey = $store->getCacheKey('lock:vod:publish-due');

        $acquired = RawRedis::run($store, static function (Redis $handler) use ($lockKey) {
            $handler->clearLastError();
            $result = $handler->set($lockKey, '1', ['nx', 'px' => self::LOCK_TTL_MS]);
            if ($result === false && $handler->getLastError() !== null) {
                throw new RedisCommandException('定时发布锁获取失败：' . $handler->getLastError());
            }

            return $result;
        });
        if ($acquired === false) {
            return 0;
        }

        try {
            return RawRedis::run($store, fn (Redis $handler): int => $this->publishDueLocked($limit));
        } finally {
            RawRedis::run($store, static function (Redis $handler) use ($lockKey): void {
                if ($handler->del($lockKey) === false) {
                    throw new RedisCommandException('定时发布锁释放失败');
                }
            });
        }
    }

    private function publishDueLocked(int $limit): int
    {
        $now = date('Y-m-d H:i:s');

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('vod')
            ->whereIn('status', [3, 4])
            ->where('published_at', '<=', $now)
            ->order('published_at', 'asc')->order('id', 'asc')
            ->limit($limit)
            ->field('id')
            ->select()->toArray();

        $count = 0;
        foreach ($rows as $row) {
            $affected = Db::name('vod')
                ->where('id', (int) $row['id'])
                ->whereIn('status', [3, 4])
                ->where('published_at', '<=', date('Y-m-d H:i:s'))
                ->update([
                    'status'       => 1,
                    'audit_remark' => '',
                    'published_at' => null,
                    'updated_at'   => date('Y-m-d H:i:s'),
                ]);

            if ($affected > 0) {
                $count++;
            }
        }

        if ($count > 0) {
            $this->cacheKey->bumpDomain('vod');
        }

        return $count;
    }
}
