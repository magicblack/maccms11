<?php

declare(strict_types=1);

namespace app\common\service\notify;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\mail\NotifyMailBridge;
use app\common\service\social\SocialBroadcaster;
use app\common\service\social\SocialRateLimiter;
use app\common\service\sse\SseRegistry;
use app\common\service\webpush\PushQueueService;
use app\common\service\webpush\PushReadiness;
use app\common\util\BatchDeleteTarget;
use app\common\util\GbookText;
use think\Cache;
use think\cache\Driver;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 站内通知（阶段 10「通知体系」计划任务包 10A「站内通知 + 已读记录」）：
 * 唯一写入入口——其它域（评论/私信/关注……）只调用本类的 `send()`/
 * `broadcast()`，不直接写 `notify`/`notify_read` 表（同 9E `PointsLedgerService`
 * 「唯一入口」的同一思路）。
 *
 * **表结构复用阶段 0 既有建表迁移**（`20260910000010_create_notify_tables.php`
 * 的 `notify`/`notify_read`），未新增表——`notify.user_id=0` 即站长广播，
 * 每个用户的已读状态记在 `notify_read`（复合主键 `(user_id, notify_id)`），
 * **不为每个用户复制一份广播行**（v11 取舍：百万会员时那是百万行写入）。
 * `notify_read` 也承担定向通知已读吗？不——定向通知的已读直接落
 * `notify.is_read`（该列本就是为定向通知设计，见迁移列注释），`notify_read`
 * 只服务于 `user_id=0` 的广播行。
 *
 * **未读数**：定向未读（`is_read=0`）+ 广播总数 − 该用户 `notify_read`
 * 命中数，走 Valkey 缓存（`notify:unread:<uid>`，TTL 见 `config.notify.
 * unread_cache_ttl`），标记已读时精确删除对应 key（不等待 TTL 自然过期）。
 *
 * **实时提醒**：`send()` 给定向通知发布 9A SSE 事件到 `user:<uid>` 频道
 * （`SseRegistry::EVENT_TYPE_NOTIFY_CREATED`），只是提醒、不承载权威内容；
 * `broadcast()` **本批不产生 SSE 事件**——10A 计划「v11 取舍 4」明确离线
 * 用户不补发提醒，在线用户下次拉取列表时自然看到。独立审核 10A 返工
 * P2-2：这**不是能力缺失**——`EventPublisher::publish()` 的扇出是纯 Valkey
 * `PUBLISH`，发布方不需要知道谁在线；公共房间频道 `room:<kind>:<id>` 对
 * 任何人（含游客）开放订阅，`SseHub::authorizeChannels()` 对房间频道除
 * 格式与 `SseRegistry::ROOM_KINDS` 白名单外不做身份校验，只要在
 * `ROOM_KINDS` 里加一个如 `site` 的固定 kind，广播即可经既有 Pub/Sub 机制
 * 扇出，**不需要**新增任何"在线用户登记表"。本批取舍不做的真正代价是
 * 客户端要主动订阅这个新频道——是前端集成动作，10A 不碰前端
 * （`admin-ui/`/`theme/`），推迟到后续任务包连前端时一并接线更合理，
 * 已知限制记入交付报告。
 *
 * **总开关**（`config.notify.enabled`）只挡前台读接口（`list()`/
 * `unreadCount()`/`markRead()`/`markAllRead()`），不挡 `send()`/`broadcast()`
 * 与后台管理方法——同 `CommentService` 的既有口径（`config.comment.status`
 * 不挡 `audit()`/`block()`/`delete()`）：功能关闭只是前台不可见，不代表
 * 内部触发点或站长管理动作也要一并停摆。
 */
final class NotifyService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly SocialBroadcaster $broadcaster,
        private readonly Cache $cache,
        private readonly NotifyMailBridge $mailBridge,
        private readonly PushQueueService $pushQueueService,
    ) {
    }

    /**
     * 给指定会员发一条定向通知，唯一写入入口。
     *
     * @throws ApiException notify_type_invalid
     */
    public function send(int $userId, string $type, string $title, string $content, string $link = ''): int
    {
        $this->assertRegisteredType($type);

        if ($userId <= 0) {
            throw new \InvalidArgumentException('send() 目标 user_id 必须 > 0，广播请用 broadcast()');
        }

        return $this->insertTargeted($userId, $type, $title, $content, $this->businessLink($link));
    }

    /**
     * `send()` 去掉链接清洗后的落库部分；`$link` 必须已经过 {@see NotifyLink::sanitize()}。
     */
    private function insertTargeted(int $userId, string $type, string $title, string $content, string $link): int
    {
        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name('notify')->insertGetId([
            'user_id'    => $userId,
            'type'       => $type,
            'title'      => $title,
            'content'    => $content,
            'is_read'    => 0,
            'link'       => $link,
            'created_at' => $now,
        ]);

        $this->invalidateUnreadCache($userId);

        // ：通知已入库，推送失败不能让请求返回 503（用户重试会重复写），由 SocialBroadcaster 吞掉并记日志。
        $this->broadcaster->publish('user:' . $userId, SseRegistry::EVENT_TYPE_NOTIFY_CREATED, [
            'id'         => $id,
            'type'       => $type,
            'title'      => $title,
            'link'       => $link,
            'created_at' => $now,
        ]);

        // 阶段 10「通知体系」计划任务包 10B「邮件通道」首批场景之一：定向
        // 通知按会员偏好补发一封邮件副本（`NotifyMailBridge` 内部判断
        // 是否有邮箱、是否已退订该类型）。只覆盖 `send()`（定向），
        // `broadcast()` 不覆盖——理由见 `NotifyMailBridge` 类文档「范围
        // 取舍」。
        //
        // 独立审核 10B P1-4 返工：顶层 `catch(Throwable)` 兜底（吞掉 + 记
        // 日志），照 `app\common\job\Mail\SendJob::fire()` 的兜底范式——
        // `maybeSendCopy()` 内部 `enqueueNotificationCopy()` 的
        // `insertGetId()`/`pushSendJob()` 一旦抛异常，不能让一次本应成功
        // 的站内通知（上面 `notify` 行已经写好、SSE 也已经推送）因为邮件
        // 基础设施抖动而跟着失败。上面的 SSE 推送由 `SocialBroadcaster`
        // 自己兜底。
        try {
            $this->mailBridge->maybeSendCopy($userId, $type, $title, $content, $link);
        } catch (Throwable $e) {
            Log::record('notify.mail_copy user_id=' . $userId . ' type=' . $type . ' 邮件副本异常已吞掉：' . $e->getMessage(), 'error');
        }

        return $id;
    }

    /**
     * 站长广播：`notify.user_id=0` 一行，不写人头副本。
     *
     * @throws ApiException notify_type_invalid
     */
    public function broadcast(string $type, string $title, string $content, string $link = ''): int
    {
        $this->assertRegisteredType($type);

        return $this->insertBroadcast($type, $title, $content, $this->businessLink($link));
    }

    /**
     * `$link` 必须已经过 {@see NotifyLink::sanitize()}。
     */
    private function insertBroadcast(string $type, string $title, string $content, string $link): int
    {
        $now = date('Y-m-d H:i:s');

        return (int) Db::name('notify')->insertGetId([
            'user_id'    => 0,
            'type'       => $type,
            'title'      => $title,
            'content'    => $content,
            'is_read'    => 0,
            'link'       => $link,
            'created_at' => $now,
        ]);
    }

    /**
     * `GET /api/notifications`：定向 + 广播合并时间线。已知限制（同
     * `CommentService::list()`「内嵌全部回复」的取舍思路）：为保证跨来源的
     * 全局时间顺序正确，各自按窗口深度 `page*perPage` 取数后在 PHP 内排序
     * 截取，不做数据库层 UNION——定向通知随用户增长、广播频率低，深分页
     * 场景下取数量随页码线性增长，是可接受的简化。**`unread=1` 时例外**：
     * 未读过滤本身必须下推到 SQL 层再取窗口，不能先取窗口再在 PHP 里过滤
     * 已读（独立审核 10A 返工 P1-1，理由见下方实现处注释），否则窗口内
     * 恰好全部已读、窗口外还有未读时会把真正未读的数据漏掉。
     *
     * @param array<string, mixed> $query 已经过 `NotifyListValidate` 的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException notify_disabled
     */
    public function list(User $user, array $query): array
    {
        $cfg = $this->assertEnabled();
        $uid = (int) $user->id;

        $page       = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage    = array_key_exists('per_page', $query) ? (int) $query['per_page'] : (int) $cfg['pagesize'];
        $unreadOnly = array_key_exists('unread', $query) && (int) $query['unread'] === 1;

        /** @var array<int, string>|null $typeTypes */
        $typeTypes = null;
        if (array_key_exists('type', $query)) {
            $rawType = trim((string) $query['type']);
            if ($rawType !== '') {
                $resolved = NotifyTypeRegistry::resolveListTypes($rawType);
                if ($resolved === null) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                // 别名合法但没有对应登记类型（`order`）：按原值匹配——v10 迁来的这类通知保留原值（`NotifyStep`），
                // 照 v10 `listForUser()` 的 `notify_type = <短名>` 能筛出来。
                $typeTypes = $resolved === [] ? [$rawType] : $resolved;
            }
        }

        $targetedQuery = Db::name('notify')->where('user_id', $uid);
        if ($typeTypes !== null) {
            $targetedQuery->whereIn('type', $typeTypes);
        }
        if ($unreadOnly) {
            $targetedQuery->where('is_read', 0);
        }
        $targetedTotal = (clone $targetedQuery)->count();

        // ：后台把广播「设为已读」（`notify.is_read=1`）后全站会员都视为已读，未读筛选与未读数不再计入
        // （v10 `common/model/Notify.php:162` 的 `notify_read=0` 条件）。
        $broadcastQuery = Db::name('notify')->where('user_id', 0);
        if ($typeTypes !== null) {
            $broadcastQuery->whereIn('type', $typeTypes);
        }
        if ($unreadOnly) {
            $this->whereBroadcastUnreadBy($broadcastQuery, $uid);
        }
        $broadcastTotal = (clone $broadcastQuery)->count();

        $total = $targetedTotal + $broadcastTotal;

        $fetchLimit = $page * $perPage;

        $targetedRows = (clone $targetedQuery)->order('created_at', 'desc')->order('id', 'desc')
            ->limit($fetchLimit)->select()->toArray();

        /** @var array<int, bool> $readIds notify_id => true */
        $readIds = array_flip(Db::name('notify_read')->where('user_id', $uid)->column('notify_id'));

        // 独立审核 10A 返工 P1-1：`unread=1` 时，未读过滤必须在 SQL 层完成，
        // 不能"先按 created_at 取 page*perPage 条时间窗口，再在 PHP 里跳过
        // 已读"——窗口内的广播恰好都已读、更早（窗口外）的广播还未读时，
        // 真正未读的广播永远进不了候选集（审核者实测：15 条广播、最近 10
        // 条标记已读、最早 5 条留未读，`?unread=1&per_page=10` 会返回
        // `total=5` 但 `items=[]`）。
        //
        // 上面的 `$broadcastQuery` 已经带上了这个条件（`whereBroadcastUnreadBy()`）。
        $broadcastCandidates = $broadcastQuery
            ->order('created_at', 'desc')->order('id', 'desc')
            ->limit($fetchLimit)->select()->toArray();

        $merged = [];
        foreach ($targetedRows as $row) {
            $merged[] = self::formatItem($row, (bool) $row['is_read'], false);
        }
        foreach ($broadcastCandidates as $row) {
            $isRead   = (bool) $row['is_read'] || array_key_exists((int) $row['id'], $readIds);
            $merged[] = self::formatItem($row, $isRead, true);
        }

        usort($merged, static function (array $a, array $b): int {
            return $b['created_at'] <=> $a['created_at'] ?: $b['id'] <=> $a['id'];
        });

        $offset = ($page - 1) * $perPage;
        $items  = array_slice($merged, $offset, $perPage);

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * `GET /api/notifications/unread-count`：Valkey 缓存，读多写少；
     * `markRead()`/`markAllRead()` 精确失效，不等 TTL。
     *
     * @throws ApiException notify_disabled
     */
    public function unreadCount(User $user): int
    {
        $this->assertEnabled();

        return $this->cachedUnreadCount((int) $user->id);
    }

    /**
     * `POST /api/notifications/{id}/read`：标记单条已读。`id` 可能是定向
     * 通知（`notify.user_id = 本人`）或广播（`notify.user_id = 0`），二者
     * 共用同一个 `notify.id` 命名空间，前台不需要区分。广播已读走
     * `notify_read` 的 upsert（`duplicate()`），复合主键保证重复调用不产生
     * 第二行、幂等。
     *
     * 独立审核 10A 返工 P2-3：接入 `SocialRateLimiter`（域
     * `notify_mark_read`，身份按会员 id），阈值/窗口见 `config.notify.
     * mark_read_rate_max`/`mark_read_rate_window`（`<=0` 任一即不限制，同
     * `SocialRateLimiter::assert()` 既有口径）。
     *
     * @throws ApiException notify_disabled / not_found / too_many_requests
     */
    public function markRead(User $user, int $id): void
    {
        $cfg = $this->assertEnabled();
        $uid = (int) $user->id;

        $this->rateLimiter->assert(
            'notify_mark_read',
            'user:' . $uid,
            (int) $cfg['mark_read_rate_max'],
            (int) $cfg['mark_read_rate_window'],
        );

        $row = Db::name('notify')->where('id', $id)->whereIn('user_id', [$uid, 0])->field(['id', 'user_id'])->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        if ((int) $row['user_id'] === 0) {
            /** @var \think\db\Query $query */
            $query = Db::name('notify_read');
            $query->duplicate(['read_at'])->insert([
                'user_id'   => $uid,
                'notify_id' => $id,
                'read_at'   => date('Y-m-d H:i:s'),
            ]);
        } else {
            Db::name('notify')->where(['id' => $id, 'user_id' => $uid])->update(['is_read' => 1]);
        }

        $this->invalidateUnreadCache($uid);
    }

    /**
     * v10 `api.php/user/read_notify` 的 `ids=1,2,3`：一次标记多条，
     * 本人的定向通知置已读、存在的广播补 `notify_read`，**不属于本人或不存在的 id 静默跳过**（不像 `markRead()` 那样 404）。
     * 限频与 `markRead()` 共用一个域，整批只计一次。
     *
     * @param array<int, int> $ids
     *
     * @throws ApiException notify_disabled / too_many_requests
     */
    public function markReadMany(User $user, array $ids): void
    {
        $cfg = $this->assertEnabled();
        $uid = (int) $user->id;

        $this->rateLimiter->assert(
            'notify_mark_read',
            'user:' . $uid,
            (int) $cfg['mark_read_rate_max'],
            (int) $cfg['mark_read_rate_window'],
        );

        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return;
        }

        Db::name('notify')->where('user_id', $uid)->whereIn('id', $ids)->where('is_read', 0)->update(['is_read' => 1]);

        // 已读过的广播不重写（保留首次已读时间，v10 `array_diff($annIds, $alreadyRead)`）。
        $broadcastIds = Db::name('notify')->where('user_id', 0)->whereIn('id', $ids)->column('id');
        if ($broadcastIds !== []) {
            $already  = Db::name('notify_read')->where('user_id', $uid)->whereIn('notify_id', $broadcastIds)->column('notify_id');
            $toInsert = array_diff(array_map('intval', $broadcastIds), array_map('intval', $already));
            if ($toInsert !== []) {
                $now = date('Y-m-d H:i:s');
                /** @var \think\db\Query $query */
                $query = Db::name('notify_read');
                // 并发下另一请求刚插入同一行时不报主键冲突（同 `markRead()` 的 `duplicate()` 幂等口径）。
                $query->duplicate(['notify_id'])->insertAll(array_map(
                    static fn (int $bid): array => ['user_id' => $uid, 'notify_id' => $bid, 'read_at' => $now],
                    array_values($toInsert),
                ));
            }
        }

        $this->invalidateUnreadCache($uid);
    }

    /**
     * `POST /api/notifications/read-all`：定向未读一次性 `UPDATE`；广播只对
     * "当前尚未读过"的那些补 `notify_read` 行（避免对已读过的广播重复写），
     * 批量 `duplicate()->insertAll()` 保持与单条标记同样的幂等口径。
     *
     * 独立审核 10A 返工 P2-3：每次调用都要 `SELECT` 该会员尚未读过的全部
     * 广播 id 再 `insertAll`，保留期默认 90 天且 `notify:prune` 尚未接入
     * 调度时这个候选集会持续增长，登录会员可高频调用制造数据库压力——
     * 接入 `SocialRateLimiter`（域 `notify_read_all`，身份按会员 id），
     * 阈值/窗口复用与 `markRead()` 同一对配置项 `config.notify.
     * mark_read_rate_max`/`mark_read_rate_window`（域不同，两个端点的配额
     * 各自独立计数，`<=0` 任一即不限制）。
     *
     * @throws ApiException notify_disabled / too_many_requests
     */
    public function markAllRead(User $user): void
    {
        $cfg = $this->assertEnabled();
        $uid = (int) $user->id;

        $this->rateLimiter->assert(
            'notify_read_all',
            'user:' . $uid,
            (int) $cfg['mark_read_rate_max'],
            (int) $cfg['mark_read_rate_window'],
        );

        Db::name('notify')->where(['user_id' => $uid, 'is_read' => 0])->update(['is_read' => 1]);

        $readIds              = Db::name('notify_read')->where('user_id', $uid)->column('notify_id');
        $unreadBroadcastQuery = Db::name('notify')->where('user_id', 0)->where('is_read', 0);
        if ($readIds !== []) {
            $unreadBroadcastQuery->whereNotIn('id', $readIds);
        }
        $unreadBroadcastIds = $unreadBroadcastQuery->column('id');

        if ($unreadBroadcastIds !== []) {
            $now  = date('Y-m-d H:i:s');
            $rows = array_map(
                static fn (int $bid): array => ['user_id' => $uid, 'notify_id' => $bid, 'read_at' => $now],
                $unreadBroadcastIds,
            );
            /** @var \think\db\Query $query */
            $query = Db::name('notify_read');
            $query->duplicate(['read_at'])->insertAll($rows);
        }

        $this->invalidateUnreadCache($uid);
    }

    /**
     * `GET /admin/notifications`：不受 `config.notify.enabled` 影响——后台
     * 管理需要在通知功能关闭期间仍能查看历史数据（同 `CommentService::
     * adminList()` 口径）。
     *
     * @param array<string, mixed> $query 已经过 `NotifyAdminListValidate` 的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function adminList(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('notify');

        if (array_key_exists('user_id', $query)) {
            $builder->where('user_id', (int) $query['user_id']);
        }
        if (array_key_exists('type', $query) && (string) $query['type'] !== '') {
            // ：v10 后台按短名筛（`admin/controller/Notify.php:24`），按会员侧同一张别名表解析；
            // 别名映射为空或不认识的值按原值精确匹配（迁移保留原值的类型，如 v10 `order`、站长自填类型，仍可筛）。
            $raw   = (string) $query['type'];
            $types = NotifyTypeRegistry::resolveListTypes($raw);
            $builder->whereIn('type', $types === null || $types === [] ? [$raw] : $types);
        }
        if (array_key_exists('is_read', $query)) {
            $builder->where('is_read', (int) $query['is_read']);
        }
        if (array_key_exists('keyword', $query) && trim((string) $query['keyword']) !== '') {
            // v10 `admin/controller/Notify.php:27-29`：标题模糊搜索。
            $builder->whereLike('title', '%' . strtr(trim((string) $query['keyword']), ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%');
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
     * `POST /admin/notifications`：`user_id=0` 走广播（限频，见类文档；`type` 只认 v10 短名
     * `announce`/`activity`，见 `NotifyTypeRegistry::BROADCAST_TYPES`；`also_push` 见
     * `enqueueBroadcastPush()`），其余走定向发送。定向目标 `user_id` 不存在按 `validation_failed`
     * 处理（沿用「引用的外键不存在」既有口径，不单独开码）。`link` 不在白名单内（{@see NotifyLink}）422。
     *
     * @param array<string, mixed> $data 已经过 `NotifyCreateValidate` 的请求体
     *
     * @return int 新建通知 id
     *
     * @throws ApiException validation_failed / notify_type_invalid / too_many_requests
     */
    public function adminCreate(int $adminId, array $data): int
    {
        $userId = (int) $data['user_id'];
        $type   = (string) $data['type'];
        // ：照 v10 `admin/controller/Notify.php:68-90 broadcast()`——标题、正文 trim 后过 `mac_filter_xss`
        // （{@see GbookText::filterXss()}：去标签再转义），之后为空 422。转义会变长，标题另按 `notify.title` 列宽 255 再卡一次。
        $title   = GbookText::filterXss((string) $data['title']);
        $content = GbookText::filterXss((string) $data['content']);
        if ($title === '' || $content === '' || mb_strlen($title, 'UTF-8') > 255) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $alsoPush = array_key_exists('also_push', $data) && filter_var($data['also_push'], FILTER_VALIDATE_BOOLEAN);

        // /#811：链接白名单照 v10 `sanitizeNotifyLink()`，不合规 422、不写表。
        $link = NotifyLink::sanitize((string) ($data['link'] ?? ''));
        if ($link === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($userId === 0) {
            // v10 `admin/controller/Notify.php:77`：人工广播只允许公告/活动。
            $type = NotifyTypeRegistry::BROADCAST_TYPES[$type] ?? null;
            if ($type === null) {
                throw new ApiException(ErrorCode::NotifyTypeInvalid);
            }

            $cfg = $this->configService->get('notify');
            $this->rateLimiter->assert(
                'notify_broadcast',
                'admin:' . $adminId,
                (int) $cfg['broadcast_rate_max'],
                (int) $cfg['broadcast_rate_window'],
            );

            $id = $this->insertBroadcast($type, $title, $content, $link);
            if ($alsoPush) {
                $this->enqueueBroadcastPush($title, $content, $link);
            }

            return $id;
        }

        // 「同时推送」是 v10 广播表单的选项（v10 后台没有定向发送），定向带上它多半是调用方弄错了对象。
        if ($alsoPush) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->assertRegisteredType($type);
        $exists = Db::name('user')->where('id', $userId)->field(['id'])->find();
        if ($exists === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $this->insertTargeted($userId, $type, $title, $content, $link);
    }

    /**
     * 广播「同时推送」：照 v10 `admin/controller/Notify.php:95-114`——推送已就绪才入 Web Push 队列（只入队，由
     * `push:dispatch-due` 分批派发）；正文去标签、压缩空白、超过 120 字截断加 `...`；入队失败只记日志，广播照常成功。
     *
     * 「推送已就绪」：{@see PushReadiness}（v10 `maccms.push.enable` + 公钥， 补开关），另要求私钥已填（没有私钥批次签不了名）。
     */
    private function enqueueBroadcastPush(string $title, string $content, string $link): void
    {
        $webpush = $this->configService->get('webpush');
        if (!PushReadiness::isReady($webpush) || trim((string) $webpush['vapid_private_key']) === '') {
            return;
        }

        $body = trim((string) preg_replace('/\s+/u', ' ', strip_tags($content)));
        if (mb_strlen($body, 'UTF-8') > 120) {
            $body = mb_substr($body, 0, 120, 'UTF-8') . '...';
        }

        try {
            // 列宽照 v10 `PushDispatcher::enqueueBroadcast()`：title/body 255 字、url 512 字节。
            $this->pushQueueService->adminCreate([
                'title' => mb_substr($title, 0, 255, 'UTF-8'),
                'body'  => mb_substr($body, 0, 255, 'UTF-8'),
                'url'   => substr($link, 0, 512),
            ]);
        } catch (Throwable $e) {
            Log::record('push_broadcast_error:' . $e->getMessage(), 'error');
        }
    }

    /**
     * 业务触发的写入（评论回复、关注、到期提醒、告警……）：链接不合规时写成空串并记日志，不让通知本身失败。
     */
    private function businessLink(string $link): string
    {
        $clean = NotifyLink::sanitize($link);
        if ($clean === null) {
            // json_encode：被拒的值可能带换行等控制字符，原样拼进日志会伪造日志行。
            Log::record('notify.link_rejected 链接不在白名单内，已置空：' . json_encode(mb_substr($link, 0, 100, 'UTF-8'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 'warning');

            return '';
        }

        return $clean;
    }

    /**
     * `DELETE /admin/notifications/{id}`：物理删除。删除广播行时一并清理
     * 对应的 `notify_read` 行（否则会变成指向不存在通知的孤儿已读标记，
     * 污染未读数计算——见类文档「未读数」公式）。
     *
     * 已知限制：删除广播不会主动使全站用户的未读数缓存失效（没有"全站用户
     * id 列表"这个廉价的失效面），最长滞后 `config.notify.unread_cache_ttl`
     * 秒；验收标准第 9 条要求"立即正确"的动作是"标记已读"，不含删除。
     *
     * @return int 实际删除的行数（0 或 1）
     */
    public function adminDelete(int $id): int
    {
        $row = Db::name('notify')->where('id', $id)->field(['id', 'user_id'])->find();
        if ($row === null) {
            return 0;
        }

        Db::name('notify')->where('id', $id)->delete();

        if ((int) $row['user_id'] === 0) {
            Db::name('notify_read')->where('notify_id', $id)->delete();
        } else {
            $this->invalidateUnreadCache((int) $row['user_id']);
        }

        return 1;
    }

    /**
     * `DELETE /admin/notifications`：
     * `$ids` 按 id 批量删；`null` 即 `all`，只删广播（`user_id=0`），定向通知不动。被删广播的 `notify_read` 行一并清理，
     * 被删定向通知的会员未读缓存精确失效（广播的全站缓存失效面同 `adminDelete()` 的已知限制）。
     *
     * @param array<int, int>|null $ids
     *
     * @return int 实际删除的 `notify` 行数
     */
    public function adminBatchDelete(?array $ids): int
    {
        if ($ids === null) {
            $deleted = BatchDeleteTarget::delete('notify', null, ['user_id' => 0]);
            // `notify_read` 只服务于广播（见类文档），广播删光后剩下的全是孤儿行。
            do {
                $batch = (int) Db::name('notify_read')->where('notify_id', '>', 0)->limit(5000)->delete();
            } while ($batch >= 5000);

            return $deleted;
        }

        $rows    = Db::name('notify')->whereIn('id', $ids)->column('user_id', 'id');
        $deleted = BatchDeleteTarget::delete('notify', $ids);

        $broadcastIds = array_keys(array_filter($rows, static fn ($uid): bool => (int) $uid === 0));
        if ($broadcastIds !== []) {
            Db::name('notify_read')->whereIn('notify_id', $broadcastIds)->delete();
        }
        foreach (array_unique(array_filter(array_map('intval', $rows))) as $uid) {
            $this->invalidateUnreadCache($uid);
        }

        return $deleted;
    }

    /**
     * `PATCH /admin/notifications/{id}`。
     * 广播设为已读后全站会员都不再计入未读（`whereBroadcastUnreadBy()`）；全站未读缓存不主动失效，最长滞后
     * `config.notify.unread_cache_ttl` 秒（同 `adminDelete()` 的已知限制）。
     *
     * @return array<string, mixed> 更新后的 `NotifyAdmin`
     *
     * @throws ApiException not_found
     */
    public function adminSetRead(int $id, bool $read): array
    {
        $row = Db::name('notify')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        Db::name('notify')->where('id', $id)->update(['is_read' => $read ? 1 : 0]);
        if ((int) $row['user_id'] > 0) {
            $this->invalidateUnreadCache((int) $row['user_id']);
        }
        $row['is_read'] = $read ? 1 : 0;

        return self::formatAdmin($row);
    }

    /**
     * @throws ApiException notify_type_invalid
     */
    private function assertRegisteredType(string $type): void
    {
        if (!NotifyTypeRegistry::isRegistered($type)) {
            throw new ApiException(ErrorCode::NotifyTypeInvalid);
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException notify_disabled
     */
    private function assertEnabled(): array
    {
        $cfg = $this->configService->get('notify');

        if (!(bool) $cfg['enabled']) {
            throw new ApiException(ErrorCode::NotifyDisabled);
        }

        return $cfg;
    }

    private function cachedUnreadCount(int $uid): int
    {
        $key    = self::unreadCacheKey($uid);
        $cached = $this->store()->get($key);
        if ($cached !== null) {
            return (int) $cached;
        }

        $count = $this->computeUnreadCount($uid);
        $ttl   = (int) $this->configService->get('notify')['unread_cache_ttl'];
        $this->store()->set($key, $count, $ttl);

        return $count;
    }

    private function computeUnreadCount(int $uid): int
    {
        $targetedUnread  = Db::name('notify')->where(['user_id' => $uid, 'is_read' => 0])->count();
        $broadcastUnread = Db::name('notify')->where('user_id', 0);
        $this->whereBroadcastUnreadBy($broadcastUnread, $uid);

        return $targetedUnread + $broadcastUnread->count();
    }

    /**
     * 广播对会员 `$uid` 未读：广播自身未被后台设为已读（`is_read=0`，v10 `Notify.php:162`），且该会员没有 `notify_read` 行。
     *
     * 用 `NOT EXISTS` 而不是 `whereNotIn('id', $readIds)`：重度用户的已读历史可能有几万条，拼进 IN 列表会让 SQL 随使用时长
     * 线性变长；`NOT EXISTS` 走 `notify_read.(user_id, notify_id)` 复合主键（独立审核 10A 返工 P1-1 的既有写法）。
     */
    private function whereBroadcastUnreadBy(\think\db\BaseQuery $query, int $uid): void
    {
        $notifyTable     = $query->getTable();
        $notifyReadTable = Db::name('notify_read')->getTable();
        $query->where('is_read', 0)->whereRaw(
            "NOT EXISTS (SELECT 1 FROM `{$notifyReadTable}` WHERE `{$notifyReadTable}`.notify_id = `{$notifyTable}`.id AND `{$notifyReadTable}`.user_id = ?)",
            [$uid],
        );
    }

    private function invalidateUnreadCache(int $uid): void
    {
        $this->store()->delete(self::unreadCacheKey($uid));
    }

    private static function unreadCacheKey(int $uid): string
    {
        return 'notify:unread:' . $uid;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatItem(array $row, bool $isRead, bool $isBroadcast): array
    {
        return [
            'id'      => (int) $row['id'],
            'type'    => (string) $row['type'],
            'title'   => (string) $row['title'],
            'content' => (string) $row['content'],
            // ：写入口已经校验，这里兜住修复前写进库的存量链接（会员点击时原样 `location.href`）。
            'link'         => NotifyLink::isAllowed((string) $row['link']) ? (string) $row['link'] : '',
            'is_read'      => $isRead,
            'is_broadcast' => $isBroadcast,
            'created_at'   => (string) $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatAdmin(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'user_id'      => (int) $row['user_id'],
            'type'         => (string) $row['type'],
            'title'        => (string) $row['title'],
            'content'      => (string) $row['content'],
            'link'         => (string) $row['link'],
            'is_read'      => (bool) $row['is_read'],
            'is_broadcast' => (int) $row['user_id'] === 0,
            'created_at'   => (string) $row['created_at'],
        ];
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
