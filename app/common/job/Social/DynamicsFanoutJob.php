<?php

declare(strict_types=1);

namespace app\common\job\Social;

use app\common\service\social\SocialBroadcaster;
use app\common\service\sse\SseRegistry;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 队列 `social.dynamics_fanout`：把一条公开类型动态逐个发布到发布者每个粉丝的 `user:<粉丝>` 频道
 * （v10 `Socialws::targetRooms()` 的 dynamics 扇出，`Follow::getFansIds()`）。粉丝按 `user_id` 游标分批读取，
 * 每批 {@see self::BATCH} 个，不一次性把全部粉丝读进内存。
 *
 * 单个发布失败由 `SocialBroadcaster` 吞掉；任务整体异常也只记日志并删除，不重试——重试会给已收到的粉丝重复推送。
 */
final class DynamicsFanoutJob
{
    public const BATCH = 500;

    public function __construct(private readonly SocialBroadcaster $broadcaster)
    {
    }

    /**
     * @param array{user_id?: mixed, data?: mixed} $data
     */
    public function fire(Job $job, array $data): void
    {
        try {
            $userId  = (int) ($data['user_id'] ?? 0);
            $payload = is_array($data['data'] ?? null) ? $data['data'] : [];
            if ($userId > 0) {
                $this->fanout($userId, $payload);
            }
        } catch (Throwable $e) {
            Log::record('social.dynamics_fanout user_id=' . (int) ($data['user_id'] ?? 0) . ' 扇出异常：' . $e->getMessage(), 'error');
        }

        $job->delete();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function fanout(int $userId, array $payload): void
    {
        $cursor = 0;
        do {
            /** @var array<int, int|string> $fans */
            $fans = Db::name('user_follow')
                ->where(['follow_uid' => $userId, 'status' => 1])
                ->where('user_id', '>', $cursor)
                ->order('user_id', 'asc')
                ->limit(self::BATCH)
                ->column('user_id');

            foreach ($fans as $fanId) {
                $this->broadcaster->publish('user:' . (int) $fanId, SseRegistry::EVENT_TYPE_DYNAMICS_CREATED, $payload);
                $cursor = (int) $fanId;
            }
        } while (count($fans) === self::BATCH);
    }
}
