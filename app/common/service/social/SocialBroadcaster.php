<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\job\Social\DynamicsFanoutJob;
use app\common\service\ConfigService;
use app\common\service\sse\EventPublisher;
use app\common\service\sse\SseRegistry;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;
use Throwable;

/**
 * 业务侧发布实时事件的入口。
 *
 * - **插件启停决定推送**：v10 socialws 推送的种类（聊天、弹幕、动态、私信、关注）在 socialws 插件未启用时
 *   不发布（v10 插件停用即没有 `social_broadcast` 监听者）。`notify.created` 不是 v10 socialws 的推送种类，不受开关影响。
 * - **绝不抛出**：写库成功后才调用，发布失败（Valkey 不可达/超时、频道或类型非法）吞掉并记一条 error 日志，只带事件类型、
 *   频道与异常信息，不带 data（私信、聊天正文不落日志）。`EventPublisher::publish()` 自身仍会抛，其它调用方照旧可感知失败。
 */
final class SocialBroadcaster
{
    public const FANOUT_QUEUE = 'social.dynamics_fanout';

    /** v10 socialws 推送的种类（`Socialws::roomKey()`/`targetRooms()`）。 */
    private const PLUGIN_GATED_TYPES = [
        SseRegistry::EVENT_TYPE_CHAT_MESSAGE_CREATED,
        SseRegistry::EVENT_TYPE_PM_RECEIVED,
        SseRegistry::EVENT_TYPE_DANMAKU_CREATED,
        SseRegistry::EVENT_TYPE_DYNAMICS_CREATED,
        SseRegistry::EVENT_TYPE_FOLLOW_CREATED,
    ];

    private const SSE_URL = '/api/sse/stream';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function publish(string $channel, string $eventType, array $data): void
    {
        try {
            if (in_array($eventType, self::PLUGIN_GATED_TYPES, true) && !$this->pluginEnabled()) {
                return;
            }

            $this->eventPublisher->publish($channel, $eventType, $data);
        } catch (Throwable $e) {
            Log::record(sprintf('social.broadcast 发布失败 type=%s channel=%s %s: %s', $eventType, $channel, $e::class, $e->getMessage()), 'error');
        }
    }

    /**
     * 公开类型动态的粉丝扇出入队（v10 粉丝逐个 `sendToGroup`；v11 放进队列，发布请求只多一次入队）。
     *
     * @param array<string, mixed> $data `dynamics.created` 的 data
     */
    public function enqueueDynamicsFanout(int $userId, array $data): void
    {
        try {
            if (!$this->pluginEnabled()) {
                return;
            }

            Queue::push(DynamicsFanoutJob::class, ['user_id' => $userId, 'data' => $data], self::FANOUT_QUEUE);
        } catch (Throwable $e) {
            Log::record(sprintf('social.broadcast 动态扇出入队失败 user_id=%d %s: %s', $userId, $e::class, $e->getMessage()), 'error');
        }
    }

    /**
     * `GET /api/social/realtime-config`：照 v10 `addons/socialws/controller/Index.php::config()`——未启用只给 `enabled=false`，
     * 前端继续轮询；启用时给连接地址与心跳秒数（v10 `ws_url`/`heartbeat`，v11 是 SSE 地址与 `sse.heartbeat_sec`）。
     *
     * @return array{enabled: bool, sse_url?: string, heartbeat?: int}
     */
    public function realtimeConfig(): array
    {
        $sse = $this->configService->get('sse');
        if (!(bool) $sse['enabled'] || !$this->pluginEnabled()) {
            return ['enabled' => false];
        }

        return ['enabled' => true, 'sse_url' => self::SSE_URL, 'heartbeat' => (int) $sse['heartbeat_sec']];
    }

    private function pluginEnabled(): bool
    {
        /** @var int|string|null $status */
        $status = Db::name('plugin')->where('slug', 'socialws')->value('status');

        return $status !== null && (int) $status === 2;
    }
}
