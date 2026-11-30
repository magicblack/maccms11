<?php

declare(strict_types=1);

namespace plugin\socialws;

use app\common\plugin\PluginInterface;
use app\common\plugin\PluginRegistry;
use app\common\service\ConfigService;
use app\common\service\social\SocialRateLimiter;
use app\common\service\sse\SseRegistry;

/**
 * 阶段 18「插件体系」计划任务包 18E：实时社交推送插件（v10 `socialws` 的
 * v11 重写）。
 *
 * v10 的 `socialws` 自带一个独立 WebSocket 常驻进程（`server/`），与 v11
 * 「无状态、单套实时通道」的部署形态冲突（`docs/contracts/plugin.md` 第 1
 * 节）。v11 的重写**不新建任何 WebSocket 服务端或常驻进程**，也**不引入
 * 第二条实时通道**——聊天室/私信/站内通知三类社交事件早在阶段 9A/9E/10A
 * 就已经经由唯一的发布入口 `EventPublisher::publish()` 推送到 9A 的
 * SSE + Valkey Pub/Sub 通道（见 `SseRegistry::EVENT_TYPE_CHAT_MESSAGE_CREATED`
 * / `EVENT_TYPE_PM_RECEIVED` / `EVENT_TYPE_NOTIFY_CREATED`），本插件只监听
 * `PluginRegistry::HOOK_SSE_BEFORE_PUBLISH`（该发布入口内唯一的埋点），
 * 不自建任何连接层（计划取舍 7）。
 *
 * 本插件在这一个钩子点上只做两件事：
 *
 * 1. **事件到节流域的映射**（`throttleDomainFor()`）：SSE 事件类型是"发生
 *    了什么"，节流策略要按"这属于哪一类社交推送"分别计数——评论区/弹幕
 *    目前没有接入 SSE（阶段 9D 的既定取舍：弹幕不走 SSE，只有聊天室），
 *    因此当前能映射到的只有聊天室/私信/站内通知三类，未落入映射表的事件
 *    类型（如 9A 自身的诊断/降级系统事件）一律原样放行，不属于本插件的
 *    节流范围。这个映射是纯函数，不碰任何 I/O，可脱离容器/数据库单测。
 * 2. **节流策略**：按上一步映射到的域，对该事件所属的 SSE 频道（聊天室是
 *    `room:vod:<id>`，私信/通知是 `user:<id>`）做固定窗口计数，超过阈值时
 *    整体返回 `false`——`HOOK_SSE_BEFORE_PUBLISH` 是七个钩子点里唯一支持
 *    「丢弃事件」语义的（`PluginInterface::handle()` 文档、
 *    `HookDispatcher::filter()`），丢弃后事件不会写入重放窗口、也不会被
 *    广播（见 `EventPublisher::publish()`），但仍然消耗一个单调 id。
 *
 * 计数器直接复用阶段 9B 的 `SocialRateLimiter`（v11 取舍第 14 条：「全部
 * 上行写入/推送限频统一走这一份 Valkey 固定窗口实现」），且用的是它对外
 * 暴露的 `incrementFixedWindow()` 原语而不是 `assert()`——`assert()` 命中
 * 阈值时抛 `ApiException`，会被 `HookDispatcher` 当成"本插件这次调用失败"
 * 隔离掉（只记日志、按未贡献处理），事件反而会被放行，与"节流命中就丢弃"
 * 的语义相反；`incrementFixedWindow()` 只做原子计数、把阈值比较交还给
 * 调用方，本插件借它自己实现比较后返回 `false`，不必另起一套计数实现。
 *
 * 三个域各自的阈值/窗口都走 `configFields()`（scope `plugin.socialws`），
 * 值为 0（阈值或窗口任一为 0）表示关闭该域的节流——与 `SocialRateLimiter::
 * assert()` 自己文档化的"配置为 0 视为不限制"同一约定，不是本插件另起的
 * 特例。
 */
final class SocialWsPlugin implements PluginInterface
{
    /**
     * 事件类型 => 节流域名（"事件到频道的映射"）。域名只是
     * `SocialRateLimiter` key 里的 `<域>` 段，与 SSE 频道名（`channel`）
     * 是两个不同的字符串——真正区分"哪个聊天室/哪个用户"的是作为 identity
     * 传入的 `channel`，域名只用来把三类社交推送的计数互相隔离，不会共用
     * 同一个计数器。
     *
     * @var array<string, string>
     */
    private const THROTTLE_DOMAINS = [
        SseRegistry::EVENT_TYPE_CHAT_MESSAGE_CREATED => 'socialws_chat',
        SseRegistry::EVENT_TYPE_PM_RECEIVED          => 'socialws_pm',
        SseRegistry::EVENT_TYPE_NOTIFY_CREATED       => 'socialws_notify',
    ];

    /**
     * 事件类型到节流域的映射查询——纯函数，不依赖容器/数据库/Valkey，可
     * 独立单测。不在 `THROTTLE_DOMAINS` 内的事件类型（当前是 9A 的两个
     * 系统事件类型 `system.resync_required`/`system.diagnostic_tick`，
     * 以及未来可能新增但本插件尚未适配的类型）返回 `null`，调用方按
     * "不属于本插件负责节流的范围，原样放行"处理——这一条判断本身就是
     * 白名单式的防线：如果误把它改成"给个默认域"，不该被节流的事件类型
     * 会被并入某个域的计数器，超额后被错误丢弃。
     */
    public static function throttleDomainFor(string $eventType): ?string
    {
        return self::THROTTLE_DOMAINS[$eventType] ?? null;
    }

    public function slug(): string
    {
        return 'socialws';
    }

    public function name(): string
    {
        return '实时社交推送（socialws）';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function author(): string
    {
        return 'cmsai';
    }

    public function hooks(): array
    {
        return [PluginRegistry::HOOK_SSE_BEFORE_PUBLISH];
    }

    public function configFields(): array
    {
        return [
            'chat_max'      => ['type' => 'int', 'default' => 30, 'public' => false, 'min' => 0, 'max' => 100000],
            'chat_window'   => ['type' => 'int', 'default' => 10, 'public' => false, 'min' => 0, 'max' => 3600],
            'pm_max'        => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 0, 'max' => 100000],
            'pm_window'     => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 0, 'max' => 3600],
            'notify_max'    => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 0, 'max' => 100000],
            'notify_window' => ['type' => 'int', 'default' => 60, 'public' => false, 'min' => 0, 'max' => 3600],
        ];
    }

    public function migrationsPath(): string
    {
        return __DIR__ . '/migrations';
    }

    public function handle(string $hookPoint, array $payload): false|null
    {
        $eventType = is_string($payload['event_type'] ?? null) ? $payload['event_type'] : '';
        $channel   = is_string($payload['channel'] ?? null) ? $payload['channel'] : '';

        $domain = self::throttleDomainFor($eventType);
        if ($domain === null || $channel === '') {
            return null;
        }

        [$max, $windowSeconds] = $this->limitsFor($domain);
        if ($max <= 0 || $windowSeconds <= 0) {
            // 阈值/窗口任一为 0 视为关闭该域的节流，同 SocialRateLimiter::
            // assert() 自己的既有约定——不做进一步计数比较。
            return null;
        }

        $count = app(SocialRateLimiter::class)->incrementFixedWindow($domain, $channel, $windowSeconds);

        return $count > $max ? false : null;
    }

    /**
     * @return array{0: int, 1: int} [阈值, 窗口秒数]
     */
    private function limitsFor(string $domain): array
    {
        /** @var array<string, mixed> $config */
        $config = app(ConfigService::class)->get('plugin.' . $this->slug());

        return match ($domain) {
            'socialws_chat'   => [(int) $config['chat_max'], (int) $config['chat_window']],
            'socialws_pm'     => [(int) $config['pm_max'], (int) $config['pm_window']],
            'socialws_notify' => [(int) $config['notify_max'], (int) $config['notify_window']],
            default           => [0, 0],
        };
    }
}
