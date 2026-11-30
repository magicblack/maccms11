<?php

declare(strict_types=1);

namespace app\common\service\sse;

/**
 * SSE 频道命名规则与事件类型的集中注册表（阶段 9 任务包 9A「SSE 基础设施」，
 * 计划正文「事件类型与频道注册表」）。后续任务包（9D 弹幕/聊天室、9E 关注/
 * 私信）往里加频道 kind 与事件类型常量，不允许在各自的 Service 里直接拼
 * 字符串——频道名/事件类型只有这一处权威定义，校验逻辑也只有这一处。
 *
 * 频道命名两种形状：
 * - 个人频道 `user:<id>`：`id` 是本站 `user.id`，只有本人能订阅（见
 *   `SseHub::authorizeChannels()`）。9E「私信」的到达提醒发到这里。
 * - 公共房间频道 `room:<kind>:<id>`：`kind` 必须在 `ROOM_KINDS` 白名单内，
 *   游客也可订阅。v10 事实「房间维度就是影片」——9D 弹幕/聊天室的房间
 *   kind 固定是 `vod`，`id` 是 `vod.id`。
 *
 * 白名单格式校验是安全要求（计划正文「频道鉴权」）：不允许客户端塞任意字符串
 * 当频道名去订阅 Valkey Pub/Sub 频道（频道名注入）。
 */
final class SseRegistry
{
    /**
     * 单条频道名的长度上限（含前缀），防止客户端塞超长字符串。
     */
    public const MAX_CHANNEL_LENGTH = 64;

    /**
     * 单次连接允许订阅的频道数量上限，防止一条连接靠订阅大量频道放大服务端
     * 每次心跳/续传要做的 Valkey 查询次数（本任务包新引入的防御性上限，无
     * v10 先例，实现者裁定）。
     */
    public const MAX_CHANNELS_PER_CONNECTION = 16;

    /**
     * 公共房间频道 `room:<kind>:<id>` 的 `kind` 白名单。9D「弹幕 + 聊天室」
     * 复用同一个 `vod` 维度（v10 事实：两者房间都是按影片分的），暂不新增
     * kind；9E 等后续任务包按需在此追加，不在各自 Service 里另起白名单。
     *
     * @var array<int, string>
     */
    public const ROOM_KINDS = ['vod'];

    /**
     * 事件类型：`resync_required`——窗口已滚出、无法完整续传时，服务端在
     * 补发帧末尾追加的降级标记事件（`docs/contracts/sse.md` 「降级约定」）。
     * 客户端监听到这个 `event:` 值即回落到对应频道的兜底全量拉取端点。
     * 这是本任务包唯一声明的系统级事件类型；业务事件类型（评论/弹幕/聊天/
     * 私信……）由 9B-9E 在各自计划里追加到 `EVENT_TYPES`。
     */
    public const EVENT_TYPE_RESYNC_REQUIRED = 'system.resync_required';

    /**
     * 诊断事件类型：不代表任何真实业务动作，仅供 9A 自身的自动化测试
     * （`EventWindow` 续传、扇出）发布占位事件，验证基础设施本身的管线
     * （分配 id、写窗口、Pub/Sub 广播）而不需要绑定某个具体业务域。9B-9E
     * 的业务事件类型不应该复用它，应各自在此追加新的常量。
     */
    public const EVENT_TYPE_DIAGNOSTIC_TICK = 'system.diagnostic_tick';

    /**
     * 私信到达提醒（阶段 9 任务包 9E「关注 + 私信 + 动态流」）：
     * `PmService::send()` 发送成功后发到收件人的个人频道 `user:<to_uid>`，
     * `data` 形状 `{"pm_id":...,"from_uid":...,"created_at":"..."}`（不含
     * 正文——个人频道的推送只做"有新私信到达"的提醒，具体内容由客户端另行
     * 调用会话消息端点拉取）。
     */
    public const EVENT_TYPE_PM_RECEIVED = 'pm.received';

    /**
     * 阶段 9 任务包 9D「弹幕 + 聊天室」新增：`POST /api/chatroom/messages`
     * 发送成功后，`app\common\service\social\ChatroomService::send()` 往
     * `room:vod:<vod_id>` 频道发布本事件类型（弹幕不走 SSE，只有聊天室，
     * 见该任务包计划正文）。`data` 形状同 `GET /api/chatroom/messages`
     * 兜底拉取端点返回的单条消息。
     */
    public const EVENT_TYPE_CHAT_MESSAGE_CREATED = 'chat.message_created';

    /**
     * 阶段 10「通知体系」计划任务包 10A「站内通知 + 已读记录」新增：
     * `app\common\service\notify\NotifyService::send()` 给某个会员新建一条
     * 定向通知后，往 `user:<user_id>` 频道发布本事件类型，只是"有新通知"的
     * 提醒（`data` 形状 `{id,type,title,link,created_at}`），客户端收到后应
     * 回落到 `GET /api/notifications` 拉取权威数据——通知本体的权威来源
     * 恒是 `notify` 表，SSE 只做提醒，不承载完整内容（同弹幕/聊天室既有
     * 「窗口滚出即回落全量拉取」的取舍思路）。**广播（`user_id=0`）不产生
     * 本事件**——广播没有单一收件人频道，10A 计划正文「v11 取舍 4」明确
     * 离线用户不补发提醒，在线用户下次拉取列表时自然看到。
     */
    public const EVENT_TYPE_NOTIFY_CREATED = 'notify.created';

    /**
     * ：新弹幕入库（且无需审核）后发到按集房间 `room:dm:<vod>:<sid>:<nid>`，data 照 v10
     * `Danmaku::saveData()` 的推送字段 `{danmaku_id,time,type,color,author,text}`（`Danmaku.php:172-184`）。
     */
    public const EVENT_TYPE_DANMAKU_CREATED = 'danmaku.created';

    /**
     * ：会员产生公开类型动态后，按粉丝逐个发到 `user:<粉丝>`（v10 `Socialws::targetRooms()` 的 dynamics 扇出）。
     */
    public const EVENT_TYPE_DYNAMICS_CREATED = 'dynamics.created';

    /**
     * ：每次关注（含重复点击）发到被关注人 `user:<id>`，data `{from_uid,to_uid,mutual}`（v10 `Follow::_fireBroadcast()`）。
     */
    public const EVENT_TYPE_FOLLOW_CREATED = 'follow.created';

    /**
     * 合法事件类型全集，`EventPublisher::publish()` 据此校验，防止业务代码
     * 拼错事件类型字符串却在运行期悄悄发布出去。
     *
     * @var array<int, string>
     */
    public const EVENT_TYPES = [
        self::EVENT_TYPE_RESYNC_REQUIRED,
        self::EVENT_TYPE_DIAGNOSTIC_TICK,
        self::EVENT_TYPE_PM_RECEIVED,
        self::EVENT_TYPE_CHAT_MESSAGE_CREATED,
        self::EVENT_TYPE_NOTIFY_CREATED,
        self::EVENT_TYPE_DANMAKU_CREATED,
        self::EVENT_TYPE_DYNAMICS_CREATED,
        self::EVENT_TYPE_FOLLOW_CREATED,
    ];

    // 独立审核 P3-1：`<id>` 上限收紧到 18 位十进制数字（`[1-9]\d{0,17}`）。
    // 原先的 19 位上限（`\d{0,18}`）能表示的最大值
    // 999,999,999,999,999,999（19 个 9）超过 PHP_INT_MAX
    // （9,223,372,036,854,775,807，同样 19 位但首位是 9 之后紧跟 2），
    // 部分合法匹配这条正则的 19 位数字字符串转 int 时会饱和截断成
    // PHP_INT_MAX（鉴权照常按截断后的值走，不构成安全问题，但语义不干净：
    // 字符串与转换后的整数不再一一对应）。18 位数字的最大值
    // 999,999,999,999,999,999 仍然远小于 PHP_INT_MAX，任何合法匹配这条
    // 正则的字符串转 int 后都不会溢出，不需要再单独判断数值范围。
    private const CHANNEL_PATTERN = '/^(?:user:([1-9]\d{0,17})|room:([a-z][a-z0-9_]{0,23}):([1-9]\d{0,17}))$/D';

    // ：弹幕按集房间 `room:dm:<vod>:<sid>:<nid>`（v10 `dm_<vod>_<sid>_<nid>`）。`sid`/`nid` 与弹幕入参同为非负整数
    // （`DanmakuCreateValidate` `egt:0`），9 位以内；`vod` 同其它 id 的 18 位上限。与上面的通用形状分开，`dm` 不进 `ROOM_KINDS`
    // ——`room:dm:<id>` 这种单段形状不合法。
    private const DANMAKU_CHANNEL_PATTERN = '/^room:dm:[1-9]\d{0,17}:(?:0|[1-9]\d{0,8}):(?:0|[1-9]\d{0,8})$/D';

    private function __construct()
    {
    }

    /**
     * 频道名是否满足白名单格式（不校验个人频道的归属，那是鉴权层的事，见
     * `SseHub::authorizeChannels()`）。
     */
    public static function isValidChannelFormat(string $channel): bool
    {
        if ($channel === '' || strlen($channel) > self::MAX_CHANNEL_LENGTH) {
            return false;
        }

        if (preg_match(self::DANMAKU_CHANNEL_PATTERN, $channel) === 1) {
            return true;
        }

        if (preg_match(self::CHANNEL_PATTERN, $channel, $matches) !== 1) {
            return false;
        }

        // room:<kind>:<id> 还需要 kind 落在白名单内；user:<id> 没有 kind 段
        // （正则要求 kind 至少 1 个字符，isset() 为真时必然是非空字符串）。
        if (isset($matches[2]) && !in_array($matches[2], self::ROOM_KINDS, true)) {
            return false;
        }

        return true;
    }

    public static function isPersonalChannel(string $channel): bool
    {
        return str_starts_with($channel, 'user:');
    }

    /**
     * 个人频道 `user:<id>` 的 `<id>`；调用前必须先过
     * `isValidChannelFormat()`，格式不对返回 null。
     */
    public static function personalChannelOwnerId(string $channel): ?int
    {
        // 位数上限与 CHANNEL_PATTERN 保持一致，见该常量处的注释（P3-1）。
        if (preg_match('/^user:([1-9]\d{0,17})$/D', $channel, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    public static function danmakuChannel(int $vodId, int $sid, int $nid): string
    {
        return 'room:dm:' . $vodId . ':' . $sid . ':' . $nid;
    }

    public static function isValidEventType(string $type): bool
    {
        return in_array($type, self::EVENT_TYPES, true);
    }
}
