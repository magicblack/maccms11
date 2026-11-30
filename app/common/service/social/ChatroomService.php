<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\sse\SseRegistry;
use app\common\util\BatchDeleteTarget;
use app\common\util\ClientIp;
use app\common\util\FormatCharGuard;
use app\common\util\GbookText;
use think\Cache;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 聊天室（阶段 9「互动与社交」计划任务包 9D「弹幕 + 聊天室」）：前台发送
 * （经 9A 的 SSE 通道推送）/ `after_id` 兜底拉取 / 举报，后台列表/审核/
 * 屏蔽/删除/禁言的业务逻辑全部在本类。房间维度=影片（v10 事实第 6 条），
 * 频道复用 9A 既有白名单 `room:vod:<vod_id>`（`SseRegistry::ROOM_KINDS`
 * 已预留 `vod` 供本任务包使用，不新增频道种类）。
 *
 * **v11 取舍第 1 条**：下行改 SSE，不再照 v10 轮询；`after_id` 增量拉取
 * 保留为兜底端点（SSE 不可用/客户端不支持时降级），不再是主路径，v10
 * 那套"读取也限频"对原生端点默认关闭（P2b U7：`config.chatroom.read_timespan`
 * 出厂 0，可选打开；v10 旧入口显式传 v10 的 2/3 秒窗口，见 `pull()`）。
 *
 * **不做审核**（区别于 `DanmakuService`/`CommentService`）：聊天室消息发出
 * 即通过 SSE 实时推给全部在线连接，"先审后放"与"实时"矛盾——`config.chatroom`
 * 没有 `audit` 字段，发送成功即 `status=1`。事后审核只能通过后台"屏蔽"把
 * 已经推送出去的消息标记不可见（不能撤回已经推给客户端的 SSE 事件本身，
 * 只能让兜底拉取端点与后续查询不再返回它，同已知限制见
 * `docs/contracts/admin-chatroom.md`）。
 *
 * **游客可见性**（同 `DanmakuService` 文档，9C 独立审核教训）：`pull()`
 * 恒只返回 `status=1` 的行，不做任何基于 IP 的"这是不是我自己发的待审
 * 消息"判断——聊天室本身没有待审状态，屏蔽后的消息对所有人（含发送者
 * 本人）一视同仁地不可见。
 *
 * **禁言**（v11 派单口径：只做聊天室内禁言，不做全站封禁——阶段 17 才有
 * 全站审核规则）：判断"当前是否被禁言"走 Valkey 带 TTL 的 key（无状态
 * 铁律，到期自动失效），`chat_mute` 表只是留痕供后台查询（见 `mute()`
 * 文档）。只对登录会员生效——游客没有稳定的 `user_id` 可供封禁，站长如需
 * 完全阻止游客发言，通过 `config.chatroom.login=true` 关闭游客发言即可，
 * 见 `docs/contracts/admin-chatroom.md`「已知限制」。
 *
 * **手动解禁**（9D 独立审核 P2-1 返工新增）：`minutes` 上限 43200 分钟
 * （30 天）意味着打错 `user_id` 最长要等 30 天才自动解除，`unmute()`
 * 提供立即撤销的手段——删 Valkey key + 按阶段 17「审计只追加」口径追加一条
 * `action='unmute'` 记录，不改写/删除原有 `action='mute'` 行。
 */
final class ChatroomService
{
    private const GUEST_NAME_MAX_LEN = 30;

    private const MUTE_KEY_PREFIX = 'chatroom:mute:';

    /** v10 举报去重窗口：24 小时（`Cache::set($key, 1, 86400)`）。 */
    private const REPORT_DEDUP_TTL = 86400;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly WordFilterService $wordFilter,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly CounterBuffer $counterBuffer,
        private readonly DynamicService $dynamicService,
        private readonly SocialBroadcaster $broadcaster,
        private readonly Cache $cache,
    ) {
    }

    /**
     * `GET /api/chatroom/messages`：`after_id` 增量拉取兜底端点（SSE 断线或
     * 客户端不支持时的降级路径，v11 取舍第 1 条）。
     *
     * **读取限流**（P2b U7）：v10 `get_list` 有「登录用户 2 秒 / 匿名用户 3 秒
     * 一次」的轮询限流（`api/Chatroom.php:44-50`），原生端点因为改走 SSE
     * 默认不限（`config.chatroom.read_timespan` 出厂 0 = 关闭，可选打开）；
     * v10 旧入口显式传 `$readWindow`（2/3 秒）保持 v10 行为——限流实现只此一份，
     * 旧入口不再自带。`$identity` 为空串时不限流。
     *
     * @param array<string, mixed> $query 已经过 `ChatroomPullValidate` 的查询参数
     * @param string               $identity 限流身份（`ClientIdentity` 口径：会员 `u:<id>`、游客 `ip:<bucket>`）
     * @param int|null             $readWindow 限流窗口秒数；null 取 `config.chatroom.read_timespan`
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws ApiException chatroom_disabled / too_many_requests
     */
    public function pull(array $query, string $identity = '', ?int $readWindow = null): array
    {
        $cfg = $this->assertEnabled();

        $window = $readWindow ?? (int) ($cfg['read_timespan'] ?? 0);
        if ($identity !== '' && $window > 0) {
            $this->rateLimiter->assert('chatroom_read', $identity, 1, $window);
        }

        $vodId   = (int) $query['vod_id'];
        $afterId = array_key_exists('after_id', $query) ? (int) $query['after_id'] : 0;

        $limit = array_key_exists('limit', $query) ? (int) $query['limit'] : (int) $cfg['history_limit_default'];
        $limit = max(1, min($limit, (int) $cfg['history_limit_max']));

        $query = Db::name('chat_message')->where(['vod_id' => $vodId, 'status' => 1]);
        if ($afterId > 0) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $query->where('id', '>', $afterId)->order('id', 'asc')->limit($limit)->select()->toArray();
        } else {
            // 首次加载（after_id=0）取**最新** N 条再翻成升序，照 v10 `Chatroom::getNewMessages()`（`common/model/Chatroom.php:83-95`，
            // ）；按 ASC 取会拿到房间里最早的 N 条，消息一多新进来的人就看不到最近的聊天。
            /** @var array<int, array<string, mixed>> $rows */
            $rows = array_reverse($query->order('id', 'desc')->limit($limit)->select()->toArray());
        }

        return array_map(self::formatPublic(...), $rows);
    }

    /**
     * `POST /api/chatroom/messages`：发送消息，成功后经 `SocialBroadcaster`
     * 往 `room:vod:<vod_id>` 频道发布 `SseRegistry::EVENT_TYPE_CHAT_MESSAGE_CREATED`
     * 事件（数据形状同本方法返回值）。
     *
     * @param array<string, mixed> $data 已经过 `ChatroomSendValidate` 的请求体
     *
     * @return array<string, mixed> 新建消息的对外表示
     *
     * @throws ApiException chatroom_disabled / validation_failed / unauthenticated /
     *                       chatroom_muted / word_filter_rejected / too_many_requests
     */
    public function send(?User $user, string $ip, string $identity, array $data): array
    {
        $cfg = $this->assertEnabled();

        if ($user === null && (bool) $cfg['login']) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        if ($user !== null && $this->isMuted($user->id)) {
            throw new ApiException(ErrorCode::ChatroomMuted);
        }

        $guestName = '';
        if ($user === null) {
            $guestName = trim((string) ($data['name'] ?? ''));
            if ($guestName === '' || mb_strlen($guestName) > self::GUEST_NAME_MAX_LEN || FormatCharGuard::hasDisallowedChar($guestName)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $timespan = (int) $cfg['timespan'];
        if ($timespan > 0) {
            // U8：v10 `chatroom_rate_<uid>_<vod_id>`——限流键含 vod_id，同一身份对不同房间互不限流。
            $this->rateLimiter->assert('chatroom_send', $identity . ':v' . (int) $data['vod_id'], 1, $timespan);
        }

        $content = (string) $data['content'];
        if (mb_strlen($content) > (int) $cfg['max_length']) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $filtered = $this->wordFilter->filter($content);
        if (!$filtered->allowed) {
            throw new ApiException(ErrorCode::WordFilterRejected);
        }
        // ：黑名单关键字，照 v10 `common/model/Chatroom.php:148-157` 查 `mac_filter_xss` 后的正文。
        if ($this->wordFilter->hitsBlackKeyword(GbookText::filterXss($content))) {
            throw new ApiException(ErrorCode::WordFilterRejected);
        }

        $vodId = (int) $data['vod_id'];
        $now   = date('Y-m-d H:i:s');

        $displayName = $user !== null
            ? ((string) $user->nick_name !== '' ? (string) $user->nick_name : (string) $user->name)
            : $guestName;

        $row = [
            'vod_id'     => $vodId,
            'user_id'    => $user !== null ? $user->id : 0,
            'user_name'  => $displayName,
            'content'    => $filtered->text,
            'ip'         => $ip,
            'status'     => 1,
            'report'     => 0,
            'created_at' => $now,
        ];

        $id = Db::name('chat_message')->insertGetId($row);

        $message = self::formatPublic(['id' => $id] + $row);

        // ：消息已入库，推送走 SocialBroadcaster（socialws 停用不推；失败吞掉，不让已写入的请求返回 503）。
        $this->broadcaster->publish('room:vod:' . $vodId, SseRegistry::EVENT_TYPE_CHAT_MESSAGE_CREATED, $message);

        // ：会员发聊天消息后写 `chat` 动态（v10 `common/model/Chatroom.php:184-196`，游客不写）。
        if ($user !== null) {
            $this->recordDynamic($user->id, 'chat', $vodId, $filtered->text, (int) $id);
        }

        return $message;
    }

    /**
     * `POST /api/chatroom/messages/{id}/report`：照 v10 `Chatroom::report()`
     * （P2b D46/D48）——要求登录（未登录 `unauthenticated`）；消息不存在
     * `not_found`；存在但 `status!=1` 返回 {@see ReportOutcome::Closed}（v10 1003）；
     * 同一用户对同一消息 24 小时内只计一次，重复返回
     * {@see ReportOutcome::Duplicate}（v10 键 `chatroom_report_<uid>_<chat_id>`
     * TTL 86400）；其余累加举报计数（异步缓冲）。判定顺序同 v10。
     *
     * v11 额外的「按来源 IP 举报限频」保留为可选配置：`config.chatroom.report_max`
     * 出厂 0（= 关闭 = v10 无此限流），>0 时生效。
     *
     * @throws ApiException chatroom_disabled / unauthenticated / not_found / too_many_requests
     */
    public function report(int $id, ?User $user, string $ip): ReportOutcome
    {
        $cfg = $this->assertEnabled();

        if ($user === null) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        $this->rateLimiter->assert('chatroom_report', 'ip:' . ClientIp::rateLimitBucket($ip), (int) $cfg['report_max'], (int) $cfg['report_window']);

        $row = Db::name('chat_message')->where('id', $id)->field(['id', 'status'])->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }
        if ((int) $row['status'] !== 1) {
            return ReportOutcome::Closed;
        }

        if (!$this->rateLimiter->claimOnce('chatroom_report_once', 'u:' . $user->id . ':' . $id, self::REPORT_DEDUP_TTL)) {
            return ReportOutcome::Duplicate;
        }

        $this->counterBuffer->incr('chat_message_report', (string) $id, 'report', 1);

        return ReportOutcome::Counted;
    }

    /**
     * `POST /admin/chatroom/mute`：禁言一名会员。判断"当前是否被禁言"的
     * 权威状态是 Valkey key（`chatroom:mute:<user_id>`，TTL=`minutes*60`
     * 秒，到期自动失效），`chat_mute` 表只是留痕供后台查询（`action='mute'`
     * 行），即使这行插入失败 Valkey key 仍独立生效。误禁言可用
     * `DELETE /admin/chatroom/mutes/{userId}`（见 `unmute()`）立即撤销，
     * 不需要等 TTL 自然过期。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function mute(int $userId, ?int $minutesOverride, int $adminId): array
    {
        $exists = Db::name('user')->where('id', $userId)->field(['id'])->find();
        if ($exists === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $cfg     = $this->configService->get('chatroom');
        $minutes = $minutesOverride ?? (int) $cfg['mute_default_minutes'];
        $ttlSec  = $minutes * 60;

        $this->cache->store('redis')->set(self::muteKey($userId), '1', $ttlSec);

        $now       = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', time() + $ttlSec);

        $id = Db::name('chat_mute')->insertGetId([
            'user_id'    => $userId,
            'action'     => 'mute',
            'admin_id'   => $adminId,
            'minutes'    => $minutes,
            'expires_at' => $expiresAt,
            'created_at' => $now,
        ]);

        return [
            'id'         => (int) $id,
            'user_id'    => $userId,
            'minutes'    => $minutes,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * `DELETE /admin/chatroom/mutes/{userId}`：手动解除一名会员的禁言（9D
     * 独立审核 P2-1 返工新增）。权威状态仍是 Valkey key——直接删除该 key
     * 即刻生效，不等最长 43200 分钟（30 天）的 TTL 自然过期。
     *
     * `chat_mute` 是审计台账，阶段 17 计划口径「审计日志只追加，不提供任何
     * 修改与单条删除接口」在此同样适用：**不 UPDATE 原有 `action='mute'`
     * 行、不物理删除任何行**，只追加一条 `action='unmute'` 的新记录，
     * 供后台完整还原"谁在何时被谁禁言、又在何时被谁解除"的时间线。即使这行
     * 插入失败，Valkey key 已经删除、解禁已经生效（同 `mute()` 的"表只是
     * 留痕"口径，见类文档）。
     *
     * 幂等：对当前未被禁言的会员重复调用同样返回成功（`DEL` 一个不存在的
     * key 是无操作），仍追加一条 `unmute` 记录——审计台账如实记录"管理员
     * 确实执行过这次解禁操作"，不因为目标状态已经满足就跳过留痕。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function unmute(int $userId, int $adminId): array
    {
        $exists = Db::name('user')->where('id', $userId)->field(['id'])->find();
        if ($exists === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $this->cache->store('redis')->delete(self::muteKey($userId));

        $now = date('Y-m-d H:i:s');

        $id = Db::name('chat_mute')->insertGetId([
            'user_id'    => $userId,
            'action'     => 'unmute',
            'admin_id'   => $adminId,
            'minutes'    => 0,
            'expires_at' => $now,
            'created_at' => $now,
        ]);

        return [
            'id'      => (int) $id,
            'user_id' => $userId,
        ];
    }

    /**
     * `GET /admin/chatroom/messages`：不受 `config.chatroom.status` 影响。
     *
     * @param array<string, mixed> $query 已经过 `ChatroomAdminListValidate` 的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function adminList(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('chat_message');

        foreach (['vod_id', 'status', 'user_id'] as $key) {
            if (array_key_exists($key, $query)) {
                $builder->where($key, (int) $query[$key]);
            }
        }

        if (array_key_exists('report', $query)) {
            if ((int) $query['report'] === 0) {
                $builder->where('report', 0);
            } else {
                $builder->where('report', '>', 0);
            }
        }

        if (array_key_exists('keyword', $query) && (string) $query['keyword'] !== '') {
            $like = '%' . addcslashes((string) $query['keyword'], '%_\\') . '%';
            // ：v10 `admin/controller/Chatroom.php:38-46`——带 vod_id 或 user_id 前置过滤时同时匹配发言人昵称与内容，
            // 否则只匹配内容（单字段 LIKE，避免无前置过滤时两列一起全表扫）。
            if (array_key_exists('vod_id', $query) || array_key_exists('user_id', $query)) {
                $builder->where(static function ($q) use ($like): void {
                    $q->whereLike('user_name', $like)->whereLike('content', $like, 'OR');
                });
            } else {
                $builder->where('content', 'like', $like);
            }
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        return [
            'items'    => array_map(self::formatAdmin(...), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `POST /admin/chatroom/audit`：批量把待处理（`status=0`）消息改回
     * `status=1`。聊天室本身不做提交前审核（见类文档），此端点用途是"撤销
     * 一次误屏蔽"，同 `CommentService::audit()` 的存储层语义。
     *
     * @param array<int, int> $ids
     */
    public function audit(array $ids): int
    {
        return (int) Db::name('chat_message')->whereIn('id', $ids)->where('status', 0)->update(['status' => 1]);
    }

    /**
     * `POST /admin/chatroom/block`：批量屏蔽（`status=1` -> `0`）。
     *
     * @param array<int, int> $ids
     */
    public function block(array $ids): int
    {
        return (int) Db::name('chat_message')->whereIn('id', $ids)->where('status', 1)->update(['status' => 0]);
    }

    /**
     * `DELETE /admin/chatroom/messages`：物理删除；`$ids === null` 即一键清空整表。
     *
     * @param array<int, int>|null $ids
     */
    public function delete(?array $ids): int
    {
        return BatchDeleteTarget::delete('chat_message', $ids);
    }

    private function isMuted(int $userId): bool
    {
        return $this->cache->store('redis')->get(self::muteKey($userId)) !== null;
    }

    private static function muteKey(int $userId): string
    {
        return self::MUTE_KEY_PREFIX . $userId;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException chatroom_disabled
     */
    private function assertEnabled(): array
    {
        $cfg = $this->configService->get('chatroom');

        if (!(bool) $cfg['status']) {
            throw new ApiException(ErrorCode::ChatroomDisabled);
        }

        return $cfg;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatPublic(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'vod_id'     => (int) $row['vod_id'],
            'user_id'    => (int) $row['user_id'],
            'user_name'  => (string) $row['user_name'],
            'content'    => (string) $row['content'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatAdmin(array $row): array
    {
        $data           = self::formatPublic($row);
        $data['ip']     = (string) $row['ip'];
        $data['status'] = (int) $row['status'];
        $data['report'] = (int) $row['report'];

        return $data;
    }

    /**
     * 写会员动态：正文取前 200 字（v10 `mb_substr(..., 0, 200)`）；写入失败照 v10 吞掉异常
     * （`catch (\Exception $e) {}`），只记日志，不影响发送结果。
     */
    private function recordDynamic(int $userId, string $type, int $vodId, string $text, int $sourceId): void
    {
        try {
            $this->dynamicService->record($userId, $type, 1, $vodId, 0, mb_substr($text, 0, 200), ['source_id' => $sourceId]);
        } catch (Throwable $e) {
            Log::record(sprintf('%s 动态写入失败 user=%d source=%d: %s', $type, $userId, $sourceId, $e->getMessage()), 'error');
        }
    }
}
