<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\notify\NotifyService;
use app\common\service\notify\NotifyTypeRegistry;
use app\common\service\sse\SseRegistry;
use app\common\service\user\AdminUserDisplay;
use app\common\util\GbookText;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 私信（阶段 9「互动与社交」计划任务包 9E「关注 + 私信 + 动态流」）：发送、
 * 会话列表、会话消息、标记已读、删除，均要求登录（v11 取舍第 13 条：私信
 * 一律要求登录，不存在游客身份）。
 *
 * **软删除**（`user_pm.deleted_by_from`/`deleted_by_to`）：删除是"删除我
 * 这一侧看到的会话"，只对操作方生效——A 删除与 B 的会话后，A 侧看不到这些
 * 消息，B 侧完全不受影响，仍能看到全部消息（既有 `status` 列语义是"正常/
 * 管理员屏蔽"，不能复用来表达单方删除，见迁移
 * `20260917000003_add_stage9e_social_columns.php`）。
 *
 * **互关**：站点配置 `pm.allow_stranger` 为假（出厂）时，
 * 发信人与收件人必须互相关注（`user_follow` 发信人→收件人 `status=1 且 mutual=1`，同 v10 `Follow::isMutual()`），
 * 否则 `pm_mutual_required`；这一步在收件人存在性之前（v10 同序，不存在的收件人同样落在这里）。站长打开
 * `pm.allow_stranger` 才沿用 v11 原有的放宽规则：收件人关闭陌生人私信（`user.pm_allow_stranger=0`）且双方无任何关注
 * 关系才拒绝（`pm_stranger_blocked`）。收件人拉黑发信人（`user_block`）一律拒绝（`pm_blocked`）。
 *
 * **会员只看得到 `status=1`**：后台屏蔽的私信从会话、会话列表、未读数里消失。
 *
 * **站内通知**：发送成功给收件人发 `pm.new`，标题「会话」、内容「<发信人昵称>: <前 100 字>」（v10 `Notify::send($to,'pm',…)`）。
 *
 * **敏感词/限频**：内容经 `WordFilterService::filter()`（`strategy=reject`
 * 时 422 `word_filter_rejected`）；发送限频经 `SocialRateLimiter::assert()`
 * （域 `pm_send`，身份固定按发信人 `user_id`——私信恒要求登录）。
 * `max<=0||window<=0` 时 `SocialRateLimiter` 视为"不限制"（该类
 * docblock 既有语义，9C/9D/9E 接入方各自在契约里复述一遍，见
 * `docs/contracts/api-pm.md`）。
 *
 * **SSE 提醒**：发送成功后经 `SocialBroadcaster::publish()`把
 * `SseRegistry::EVENT_TYPE_PM_RECEIVED` 事件发到收件人个人频道
 * `user:<to_uid>`，不另造推送通道。
 *
 * **内容转义**：入库存过滤后的原始文本，不做 HTML 转义；渲染进 HTML 前
 * 前端必须自行转义（同 `api-comment.md` 既有安全提醒，9B 返工 P2-3 教训）。
 */
final class PmService
{
    private const CONVERSATION_LIST_QUERY_KEYS = ['page', 'per_page'];
    private const MESSAGE_LIST_QUERY_KEYS      = ['page', 'per_page'];
    private const BLOCK_LIST_QUERY_KEYS        = ['page', 'per_page'];

    /** v10 `UserPm::saveData()` 截断长度，也是 `user_pm.content` 列宽。 */
    private const CONTENT_MAX_LEN = 500;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly WordFilterService $wordFilter,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly SocialBroadcaster $broadcaster,
        private readonly NotifyService $notifyService,
        private readonly FollowService $followService,
    ) {
    }

    /**
     * `POST /api/pm/messages`：发送私信。
     *
     * @return array<string, mixed>
     *
     * 内容截断到 {@see self::CONTENT_MAX_LEN} 字（v10 `saveData()`）。
     *
     * @throws ApiException pm_disabled / validation_failed / pm_mutual_required / not_found /
     *                       pm_blocked / pm_stranger_blocked /
     *                       word_filter_rejected / too_many_requests
     */
    public function send(User $from, int $toId, string $content, string $ip): array
    {
        $cfg = $this->assertEnabled();

        if ($toId === $from->id) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $content = mb_substr($content, 0, self::CONTENT_MAX_LEN);

        $allowStranger = (bool) $cfg['allow_stranger'];
        if (!$allowStranger && !$this->followService->isMutual($from->id, $toId)) {
            throw new ApiException(ErrorCode::PmMutualRequired);
        }

        /** @var array<string, mixed>|null $to */
        $to = Db::name('user')->where('id', $toId)->field(['id', 'pm_allow_stranger'])->find();
        if ($to === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        if ($this->isBlocked($toId, $from->id)) {
            throw new ApiException(ErrorCode::PmBlocked);
        }

        if ($allowStranger && (int) $to['pm_allow_stranger'] === 0 && !$this->hasFollowRelation($from->id, $toId)) {
            throw new ApiException(ErrorCode::PmStrangerBlocked);
        }

        $this->rateLimiter->assert('pm_send', 'u:' . $from->id, (int) $cfg['rate_max'], (int) $cfg['rate_window']);

        $filtered = $this->wordFilter->filter($content);
        if (!$filtered->allowed) {
            throw new ApiException(ErrorCode::WordFilterRejected);
        }
        // ：黑名单关键字，照 v10 `common/model/UserPm.php:112-121` 查 `mac_filter_xss` 后的正文。
        if ($this->wordFilter->hitsBlackKeyword(GbookText::filterXss($content))) {
            throw new ApiException(ErrorCode::WordFilterRejected);
        }

        $now = date('Y-m-d H:i:s');
        $row = [
            'from_uid'        => $from->id,
            'to_uid'          => $toId,
            'content'         => $filtered->text,
            'ip'              => $ip,
            'is_read'         => 0,
            'status'          => 1,
            'deleted_by_from' => 0,
            'deleted_by_to'   => 0,
            'created_at'      => $now,
        ];

        $id = (int) Db::name('user_pm')->insertGetId($row);

        // ：私信已入库，推送走 SocialBroadcaster（socialws 停用不推；失败吞掉，不让已写入的请求返回 503）。
        $this->broadcaster->publish('user:' . $toId, SseRegistry::EVENT_TYPE_PM_RECEIVED, [
            'pm_id'      => $id,
            'from_uid'   => $from->id,
            'created_at' => $now,
        ]);
        $this->notifyRecipient($from, $toId, $filtered->text);

        return [
            'id'      => $id, 'from_uid' => $from->id, 'to_uid' => $toId,
            'content' => $filtered->text, 'is_read' => false, 'created_at' => $now,
        ];
    }

    /**
     * `GET /api/pm/conversations`：会话列表——按对方分组，取每个会话最新
     * 一条消息与未读数，只统计当前用户未删除的消息。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException validation_failed
     */
    public function conversations(User $user, array $query): array
    {
        if (array_diff_key($query, array_fill_keys(self::CONVERSATION_LIST_QUERY_KEYS, true)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cfg     = $this->configService->get('pm');
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : (int) $cfg['pagesize'];

        $result = $this->conversationPage($user, $page, $perPage);
        $items  = array_map(static fn (array $c): array => [
            'peer_id'      => $c['peer_id'],
            'last_message' => $c['last'] === null ? null : (string) $c['last']['content'],
            'last_at'      => $c['last'] === null ? null : (string) $c['last']['created_at'],
            'unread_count' => $c['unread'],
        ], $result['items']);

        return ['items' => $items, 'total' => $result['total'], 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * 会话列表的一页（原生 `conversations()` 与旧入口 `api.php/user_pm/conversations` 共用）：按对方分组，每组最新一条可见消息
     * （整行）与未读数，按最新消息 id 倒序。
     *
     * @return array{items: list<array{peer_id: int, last: array<string, mixed>|null, unread: int}>, total: int}
     */
    public function conversationPage(User $user, int $page, int $perPage): array
    {
        // 会话数量随"我参与过的一对一对话数"增长，量级远小于消息本身；在
        // PHP 侧按对方分组比拼一条"分组聚合 + 分组内 count(distinct)"的 SQL
        // 更直白也更不容易写错（既定取舍，见 `docs/contracts/api-pm.md`）。
        /** @var array<int, array{id: int, from_uid: int, to_uid: int}> $rows */
        $rows = Db::name('user_pm')->where($this->visibleClause($user->id))
            ->field(['id', 'from_uid', 'to_uid'])->order('id', 'asc')->select()->toArray();

        $lastIdByPeer = [];
        foreach ($rows as $row) {
            $peerId                = (int) $row['from_uid'] === $user->id ? (int) $row['to_uid'] : (int) $row['from_uid'];
            $lastIdByPeer[$peerId] = (int) $row['id'];
        }

        arsort($lastIdByPeer);
        $total       = count($lastIdByPeer);
        $peerIdsPage = array_slice(array_keys($lastIdByPeer), ($page - 1) * $perPage, $perPage);

        if ($peerIdsPage === []) {
            return ['items' => [], 'total' => $total];
        }

        $lastIds = array_map(static fn (int $peerId): int => $lastIdByPeer[$peerId], $peerIdsPage);

        /** @var array<int, array<string, mixed>> $lastMessages */
        $lastMessages = Db::name('user_pm')->whereIn('id', $lastIds)->select()->toArray();
        $lastById     = [];
        foreach ($lastMessages as $message) {
            $lastById[(int) $message['id']] = $message;
        }

        $items = [];
        foreach ($peerIdsPage as $peerId) {
            $last = $lastById[$lastIdByPeer[$peerId]] ?? null;

            $unread = (int) Db::name('user_pm')->where($this->visibleClause($user->id))
                ->where(['from_uid' => $peerId, 'to_uid' => $user->id, 'is_read' => 0])
                ->count();

            $items[] = ['peer_id' => $peerId, 'last' => $last, 'unread' => $unread];
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * 当前会员收到、未读、未删除且未被后台屏蔽的私信总数（v10 `UserPm::unreadCount()`）。
     */
    public function unreadCount(User $user): int
    {
        return (int) Db::name('user_pm')->where(['to_uid' => $user->id, 'is_read' => 0, 'deleted_by_to' => 0, 'status' => 1])->count();
    }

    /**
     * `GET /api/pm/conversations/{peerId}/messages`：与某人之间的消息，
     * 只返回当前用户未删除的消息，按 id 倒序分页。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException validation_failed
     */
    public function messages(User $user, int $peerId, array $query): array
    {
        if (array_diff_key($query, array_fill_keys(self::MESSAGE_LIST_QUERY_KEYS, true)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cfg     = $this->configService->get('pm');
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : (int) $cfg['pagesize'];

        /** @var \think\db\Query $builder */
        $builder = Db::name('user_pm')
            ->where($this->visibleClause($user->id))
            ->where(function ($q) use ($user, $peerId): void {
                // `whereOr()` 传多键数组时各键彼此独立 OR、不是先 AND 成一组
                // 再整体 OR（与 `where()` 传多键数组的行为不对称，详见
                // `FollowService::lockPair()` 同一坑的注释），这里同样改用
                // 嵌套闭包避免把"对方发给别人"或"别人发给我"的无关消息也
                // 命中进这个会话。
                $q->where(['from_uid' => $user->id, 'to_uid' => $peerId])
                    ->whereOr(function ($reverse) use ($user, $peerId): void {
                        $reverse->where('from_uid', $peerId)->where('to_uid', $user->id);
                    });
            });

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return [
            'items'    => array_map(fn (array $row): array => self::formatMessage($row, $user->id), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `POST /api/pm/conversations/{peerId}/read`：把来自 `peerId` 的未读
     * 消息标记为已读（同步更新，需要立即回显，不走异步缓冲）。
     *
     * @return int 实际生效的行数
     */
    public function markRead(User $user, int $peerId): int
    {
        return (int) Db::name('user_pm')
            ->where(['to_uid' => $user->id, 'from_uid' => $peerId, 'is_read' => 0, 'deleted_by_to' => 0])
            ->update(['is_read' => 1]);
    }

    /**
     * `DELETE /api/pm/conversations/{peerId}`：软删除会话，仅对当前用户
     * 生效，幂等。
     */
    public function deleteConversation(User $user, int $peerId): void
    {
        Db::name('user_pm')->where(['from_uid' => $user->id, 'to_uid' => $peerId])->update(['deleted_by_from' => 1]);
        Db::name('user_pm')->where(['from_uid' => $peerId, 'to_uid' => $user->id])->update(['deleted_by_to' => 1]);
    }

    /**
     * `POST /api/pm/blocks/{id}`：拉黑，自己拉黑自己/目标不存在分别是
     * 422/404，重复拉黑幂等。
     *
     * @throws ApiException validation_failed / not_found
     */
    public function block(User $user, int $targetId): void
    {
        if ($targetId === $user->id) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (Db::name('user')->where('id', $targetId)->field(['id'])->find() === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        /** @var \think\db\Query $query */
        $query = Db::name('user_block');
        $query->duplicate(['created_at'])->insert([
            'blocker_id' => $user->id, 'blocked_id' => $targetId, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * `DELETE /api/pm/blocks/{id}`：取消拉黑，幂等。
     */
    public function unblock(User $user, int $targetId): void
    {
        Db::name('user_block')->where(['blocker_id' => $user->id, 'blocked_id' => $targetId])->delete();
    }

    /**
     * `GET /api/pm/blocks`：当前用户拉黑名单（分页）。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException validation_failed
     */
    public function listBlocks(User $user, array $query): array
    {
        if (array_diff_key($query, array_fill_keys(self::BLOCK_LIST_QUERY_KEYS, true)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('user_block')->where('blocker_id', $user->id);

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->page($page, $perPage)->select()->toArray();

        return [
            'items' => array_map(static fn (array $row): array => [
                'user_id'    => (int) $row['blocked_id'],
                'created_at' => (string) $row['created_at'],
            ], $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `PUT /api/pm/settings`：是否允许陌生人私信。
     *
     * @return array{allow_stranger: bool}
     */
    public function updateSettings(User $user, bool $allowStranger): array
    {
        Db::name('user')->where('id', $user->id)->update(['pm_allow_stranger' => $allowStranger ? 1 : 0]);

        return ['allow_stranger' => $allowStranger];
    }

    /**
     * `GET /api/pm/settings`。
     *
     * @return array{allow_stranger: bool}
     */
    public function getSettings(User $user): array
    {
        $value = Db::name('user')->where('id', $user->id)->value('pm_allow_stranger');

        return ['allow_stranger' => (int) $value === 1];
    }

    /**
     * `GET /admin/pm`：权限点 `social.read`，只读、不受软删除标记影响
     * （后台排查用，看得到双方各自的删除状态）。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function adminList(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('user_pm');

        foreach (['from_uid', 'to_uid', 'is_read', 'status'] as $key) {
            if (array_key_exists($key, $query)) {
                $builder->where($key, (int) $query[$key]);
            }
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        $items = array_map(static fn (array $row): array => [
            'id'              => (int) $row['id'],
            'from_uid'        => (int) $row['from_uid'],
            'to_uid'          => (int) $row['to_uid'],
            'content'         => (string) $row['content'],
            'ip'              => (string) $row['ip'],
            'is_read'         => (bool) $row['is_read'],
            'status'          => (int) $row['status'],
            'deleted_by_from' => (bool) $row['deleted_by_from'],
            'deleted_by_to'   => (bool) $row['deleted_by_to'],
            'created_at'      => (string) $row['created_at'],
        ], $rows);
        // ：v10 `common/model/UserPm.php::listData()` 带双方名字（昵称优先）与头像
        $items = AdminUserDisplay::attach($items, 'from_uid', 'from_name', 'from_portrait');
        $items = AdminUserDisplay::attach($items, 'to_uid', 'to_name', 'to_portrait');

        return [
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /** `adminDelete(all)` 单条 `DELETE ... LIMIT` 的行数，避免一条语句锁住整张大表。 */
    private const ADMIN_DELETE_ALL_CHUNK = 5000;

    /**
     * `DELETE /admin/pm`：按 `ids` 或 `all` 物理删除私信
     * （v10 `delData` 直接 `delete`，不分软删除标记、不管已读与否，也无连带清理）。
     * `$ids === null` 即 `all`：分块删到没有行为止。返回实际删除行数（不存在的 id 忽略）。
     *
     * @param array<int, int>|null $ids
     */
    public function adminDelete(?array $ids): int
    {
        if ($ids !== null) {
            return (int) Db::name('user_pm')->whereIn('id', array_values(array_unique($ids)))->delete();
        }

        $deleted = 0;
        do {
            $batch = (int) Db::name('user_pm')->where('id', '>', 0)->limit(self::ADMIN_DELETE_ALL_CHUNK)->delete();
            $deleted += $batch;
        } while ($batch >= self::ADMIN_DELETE_ALL_CHUNK);

        return $deleted;
    }

    /**
     * `PATCH /admin/pm/status`：批量把
     * `user_pm.status` 设为 0/1，只改这一列。返回实际发生变化的行数（已经是目标值的行、
     * 不存在的 id 都不计）。
     *
     * @param array<int, int> $ids
     */
    public function adminSetStatus(array $ids, int $status): int
    {
        return (int) Db::name('user_pm')->whereIn('id', array_values(array_unique($ids)))->update(['status' => $status]);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException pm_disabled
     */
    private function assertEnabled(): array
    {
        $cfg = $this->configService->get('pm');

        if (!(bool) $cfg['enabled']) {
            throw new ApiException(ErrorCode::PmDisabled);
        }

        return $cfg;
    }

    private function isBlocked(int $blockerId, int $blockedId): bool
    {
        return Db::name('user_block')->where(['blocker_id' => $blockerId, 'blocked_id' => $blockedId])->find() !== null;
    }

    private function hasFollowRelation(int $a, int $b): bool
    {
        // `whereOr()` 传多键数组时各键彼此独立 OR、不是先 AND 成一组再整体
        // OR（与 `where()` 传多键数组的行为不对称，见 `FollowService::
        // lockPair()` 注释）——若直接
        // `whereOr(['user_id'=>$b,'follow_uid'=>$a,'status'=>1])`，会拼出
        // `... OR user_id=$b OR follow_uid=$a OR status=1`，其中单独的
        // `OR status=1` 会让"数据库里存在任意一条状态为关注中的关系"就
        // 恒真命中，完全失去按 $a/$b 过滤的意义。这里同样改用嵌套闭包。
        return Db::name('user_follow')->where(function ($q) use ($a, $b): void {
            $q->where(['user_id' => $a, 'follow_uid' => $b, 'status' => 1])
                ->whereOr(function ($reverse) use ($a, $b): void {
                    $reverse->where('user_id', $b)->where('follow_uid', $a)->where('status', 1);
                });
        })->find() !== null;
    }

    /** `pm.new` 站内通知；旁路，失败只记日志，不影响发送（同 `FollowService::notifyNewFollower()`）。 */
    private function notifyRecipient(User $from, int $toId, string $content): void
    {
        try {
            $nick = (string) $from->nick_name !== '' ? (string) $from->nick_name : (string) $from->name;
            $this->notifyService->send($toId, NotifyTypeRegistry::TYPE_PM_NEW, (string) lang('notify.pm_new_title'), $nick . ': ' . mb_substr($content, 0, 100));
        } catch (Throwable $e) {
            Log::record(sprintf('私信通知发送失败 from=%d to=%d: %s', $from->id, $toId, $e->getMessage()), 'error');
        }
    }

    private function visibleClause(int $userId): \Closure
    {
        return static function ($query) use ($userId): void {
            // ：会员只看得到 `status=1`（后台屏蔽的不可见，v10 `pm_status=1`）。
            $query->where('status', 1)->where(function ($own) use ($userId): void {
                // 同一个 `whereOr()` 多键数组坑，见上文 `hasFollowRelation()`
                // 与 `FollowService::lockPair()` 的注释。
                $own->where(['from_uid' => $userId, 'deleted_by_from' => 0])
                    ->whereOr(function ($reverse) use ($userId): void {
                        $reverse->where('to_uid', $userId)->where('deleted_by_to', 0);
                    });
            });
        };
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatMessage(array $row, int $viewerId): array
    {
        return [
            'id'         => (int) $row['id'],
            'from_uid'   => (int) $row['from_uid'],
            'to_uid'     => (int) $row['to_uid'],
            'content'    => (string) $row['content'],
            'is_read'    => (bool) $row['is_read'],
            'mine'       => (int) $row['from_uid'] === $viewerId,
            'created_at' => (string) $row['created_at'],
        ];
    }
}
