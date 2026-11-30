<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\notify\NotifyService;
use app\common\service\notify\NotifyTypeRegistry;
use app\common\service\sse\SseRegistry;
use app\common\service\user\AdminUserDisplay;
use app\common\util\DeadlockRetry;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 关注（阶段 9「互动与社交」计划任务包 9E「关注 + 私信 + 动态流」）：
 * 关注/取关、关注列表/粉丝列表。全部端点要求登录（v11 取舍第 13 条只列了
 * 评论/留言板允许游客，关注天然要求登录态——不存在"游客关注"这种操作）。
 *
 * **`mutual` 双向一致性**：`user_follow` 复合主键 `(user_id,follow_uid)`
 * 天然幂等；`mutual` 在同一事务内双向维护——A 关注 B 时若 B 已关注 A，两行
 * `mutual` 同时置 1，任一方取关时两行同时回 0。并发安全靠 `SELECT ... FOR
 * UPDATE` 锁住这一对可能存在的两行：`lockPair()` 按 `(user_id,
 * follow_uid)` 数值升序拆成两条**独立**的点查语句依次执行（不是一条
 * `OR` 组合查询——两个并发事务（A 关注 B、B 关注 A 同时发生）分别是同一对
 * 行的"正向"与"反向"视角，只要都按同一个确定性顺序（数值升序）依次加锁，
 * 就不会出现"事务 1 先锁正向再等反向、事务 2 先锁反向再等正向"这种交叉
 * 等待的死锁，也不会出现"两个事务各自只看到自己那一行、算出的 mutual
 * 互相矛盾"的单侧互关。即便如此，InnoDB 对"两个事务分别 `SELECT ... FOR
 * UPDATE` 一个尚不存在的行、随后各自 `INSERT` 一个不同的 key"这种形状仍有
 * 已知的死锁可能（间隙锁 + 插入意向锁交叉等待，MySQL 官方文档明确认可这类
 * 死锁、要求应用层重试），`follow()`/`unfollow()` 因此额外包一层仓库既有
 * 的共享死锁重试 util（`app\common\util\DeadlockRetry`），细节见
 * `lockPair()` 与两个方法内部的排错记录注释。
 *
 * **计数**：`user.follow_count`/`fans_count` 走 `CounterBuffer` 异步批量
 * 落库，不在请求内直接 `UPDATE`（v11 取舍「关注」条款）；只在关注状态真正
 * 发生跃迁（未关注 -> 已关注 / 已关注 -> 未关注）时才增减，重复关注/重复
 * 取关不重复计数。
 *
 * **动态**：只在关注状态跃迁为"已关注"时写一条 `type=follow` 的动态
 * （见 `DynamicService`），取关不需要任何补偿写入——`isVisible()` 对
 * `follow` 类型实时查询 `user_follow.status`，取关后该动态自动从时间线
 * 消失。
 *
 * **批量删除**（`adminBatchDelete()`，阶段 19「运维支撑与合规收尾」计划
 * 任务包 19S，对应 v10 `Follow::del()`）：`user_follow` 是复合主键
 * `(user_id, follow_uid)`、**没有代理键**（与 v10 `follow_id` 自增列的
 * 结构性差异），入参因此是一组 `(user_id, follow_uid)` 对，不是 v10 那种
 * 整数 id 列表。删除是**物理删**（不是 `unfollow()` 的软取消
 * `status=0`）——管理端"删除关注记录"应让这条历史彻底消失，取关按钮走
 * 的是既有 `DELETE /api/follow/{id}` 软取消，两者语义不同。删除"关注中"
 * （`status=1`）的一对时复用 `unfollow()` 同款计数/`mutual` 清理语义
 * （双方计数各 -1、对侧 `mutual` 归 0）；删除"已取消"（`status=0`）或
 * 不存在的一对时不触发任何计数变化（不存在时幂等跳过，不计入返回的
 * 删除行数）。权限点 `social.delete`（新增，与 `FeedService::
 * adminDelete()` 共用，同域名下「读/删」二分，不复用 `social.read`——
 * 读写分离已是本仓库既有惯例，见 `admin-user-record` 标签
 * `user_record.read`/`user_record.delete` 同一先例）。
 *
 * **批量设置状态 / 强制取关**（`adminSetStatus()`，，对应 v10 `Follow::field()`，
 * 只允许 `follow_status` 取 0/1）：保留记录、只改 `status`（历史可查、可再恢复），与上面的
 * 物理删除语义不同。权限点 `social.update`（新增，同域名读/改/删三分）。v10 的
 * `Follow::fieldData()` 只改那一列、不改 `follow_mutual`、不动对侧行，之后 `isMutual()`
 * 仍读到对侧「关注中且互关」——v10 自身遗漏（偏离类别 3）；v11 照用户取关的语义
 * 维护 `mutual`，并因计数是反规范化列（`user.follow_count`/`fans_count`）同步增减
 * （类别 1，架构强制）。不发通知、不写动态（v10 也没有）。
 */
final class FollowService
{
    use ConcernsStrictIntegers;

    private const DEFAULT_LIST_QUERY_KEYS = ['user_id', 'page', 'per_page'];

    /** `adminBatchDelete()` 单次请求最多接受的 pair 数（同其它批量端点 1000 上限）。 */
    private const MAX_BATCH_DELETE_PAIRS = 1000;

    /** 与 `user.id`（integer unsigned）合法区间一致。 */
    private const MAX_USER_ID = 4294967295;

    /**
     * `profile()` 的动态计数/最近动态类型白名单，与 v10
     * `Dynamics::PUBLIC_TYPES` 逐字一致（阶段 19L-5 批次六 Follow 兼容层新增，
     * 派单要求：v11 缺的能力加进 Service，不写在兼容层）。v10
     * `Dynamics::userData()`/`listData()` 只按这个类型白名单 + `user_id`
     * 过滤，不做逐行可见性回查（`DynamicService::isVisible()` 那一套是
     * `FeedService` 时间线专用的、9E 之后才补的能力）——这里照抄 v10 的真实
     * 行为（信任落库快照），不是遗漏。
     */
    private const PROFILE_DYNAMIC_TYPES = ['fav', 'comment', 'reply', 'follow', 'share'];

    /** v10 `Follow::profile()` 固定传 `limit=3` 给 `Dynamics::userData()`。 */
    private const PROFILE_DYNAMIC_LIMIT = 3;

    public function __construct(
        private readonly CounterBuffer $counterBuffer,
        private readonly DynamicService $dynamicService,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly ConfigService $configService,
        private readonly NotifyService $notifyService,
        private readonly SocialBroadcaster $broadcaster,
    ) {
    }

    /**
     * `POST /api/follow/{id}`：关注。自己关注自己、目标不存在、已在关注中
     * 分别是 422/404/幂等成功。
     *
     * @return array{mutual: bool}
     *
     * @throws ApiException validation_failed / not_found
     */
    public function follow(User $user, int $targetId): array
    {
        // D52（19L-5 批次六）：补回 v10 `Follow::follow()` 的
        // `_rateCheck('follow_rate_'.$user_id, 3)`——3 秒窗口，键只按
        // `user_id` 区分（与目标用户无关，同一秒内连续关注不同的人也会被
        // 挡），逐字复刻这个"键不含目标"的口径，用独立的 `follow_action`
        // 域，与 `unfollow()` 的 `unfollow_action` 域分开（对应 v10 两个
        // 不同的 cache key 前缀），follow→unfollow→follow 这种交替序列
        // 因此不会被对方的窗口误伤。放在方法最开头，先于自关注/目标是否
        // 存在等校验——逐字对应 v10 顺序（限流在 `_checkLoginForApi()`/
        // `checkCsrf()` 之后、参数解析与业务校验之前）。
        $timespan = (int) $this->configService->get('follow')['timespan'];
        if ($timespan > 0) {
            $this->rateLimiter->assert('follow_action', 'user:' . $user->id, 1, $timespan);
        }

        if ($targetId === $user->id) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->assertUserExists($targetId);

        // `lockPair()` 已经按数值升序把两个方向的锁请求拆成两条独立语句
        // （见该方法排错记录），但 InnoDB 对"两个事务分别 SELECT ... FOR
        // UPDATE 一个尚不存在的行、随后各自 INSERT 一个不同的 key"这种
        // 形状仍有已知的死锁可能（间隙锁 + 插入意向锁交叉等待，MySQL 官方
        // 文档明确认可这类死锁、要求应用层重试，不是"锁顺序没做对"）——
        // 用仓库既有的共享死锁重试 util（`TagService`/`VodService` 同款
        // 用法：整个 `Db::transaction()` 闭包作为一次可重试的"工作单元"）
        // 兜底，最多重试 3 次，带小退避。
        [$mutual, $newlyActive] = DeadlockRetry::run(function () use ($user, $targetId): array {
            return Db::transaction(function () use ($user, $targetId): array {
                [$forward, $reverse] = $this->lockPair($user->id, $targetId);

                $wasActive     = $forward !== null && (int) $forward['status'] === 1;
                $reverseActive = $reverse !== null && (int) $reverse['status'] === 1;

                // ：已在关注中再点一次也照 v10 刷新关注时间并按反向关系重算 mutual（`Follow.php:110-115`），
                // 只是不再计数、写动态、发通知（见下方 `$newlyActive`）。
                $now = date('Y-m-d H:i:s');

                if ($forward === null) {
                    Db::name('user_follow')->insert([
                        'user_id' => $user->id, 'follow_uid' => $targetId,
                        'status'  => 1, 'mutual' => $reverseActive ? 1 : 0, 'created_at' => $now,
                    ]);
                } else {
                    Db::name('user_follow')->where(['user_id' => $user->id, 'follow_uid' => $targetId])
                        ->update(['status' => 1, 'mutual' => $reverseActive ? 1 : 0, 'created_at' => $now]);
                }

                if ($reverseActive && (int) $reverse['mutual'] !== 1) {
                    Db::name('user_follow')->where(['user_id' => $targetId, 'follow_uid' => $user->id])
                        ->update(['mutual' => 1]);
                }

                return [$reverseActive, !$wasActive];
            });
        });

        // ：每次关注（含重复点击）都推 `follow.created` 到被关注人（v10 `Follow::_fireBroadcast()`，
        // 「广播不设闸：推的是当前互关状态，重复推送是幂等的状态同步」）。
        $this->broadcaster->publish('user:' . $targetId, SseRegistry::EVENT_TYPE_FOLLOW_CREATED, [
            'from_uid' => $user->id,
            'to_uid'   => $targetId,
            'mutual'   => $mutual,
        ]);

        if ($newlyActive) {
            $this->counterBuffer->incr('user_follow_count', (string) $user->id, 'follow_count', 1);
            $this->counterBuffer->incr('user_fans_count', (string) $targetId, 'fans_count', 1);
            $this->dynamicService->record($user->id, 'follow', 0, 0, $targetId, $this->followDynamicText($user, $targetId));
            $this->notifyNewFollower($user, $targetId);
        }

        return ['mutual' => $mutual];
    }

    /**
     * P2c U2：照 v10 `Follow::_notifyFollow()`——只在「未关注→已关注」的真实状态转换
     * 时给被关注者发一条站内通知（`m/Follow.php:138-140,329-337`）：标题「收到新粉丝」、
     * 内容「<昵称，无昵称用用户名> 关注了你」。通知是旁路：任何异常吞掉并记日志，
     * 不影响关注本身（v10 `try/catch` 同口径）。
     */
    /**
     * ：关注动态的正文照 v10 `Follow.php:141-151`——「A昵称 → B昵称」，昵称为空用用户名。
     */
    private function followDynamicText(User $user, int $targetId): string
    {
        $from = (string) $user->nick_name !== '' ? (string) $user->nick_name : (string) $user->name;
        /** @var array{name: string, nick_name: string}|null $target */
        $target = Db::name('user')->where('id', $targetId)->field(['name', 'nick_name'])->find();
        $to     = $target === null ? '' : ((string) $target['nick_name'] !== '' ? (string) $target['nick_name'] : (string) $target['name']);

        return $from . ' → ' . $to;
    }

    private function notifyNewFollower(User $user, int $targetId): void
    {
        try {
            $nick = (string) $user->nick_name !== '' ? (string) $user->nick_name : (string) $user->name;

            $this->notifyService->send(
                $targetId,
                NotifyTypeRegistry::TYPE_FOLLOW_NEW,
                self::translate('notify.follow_new_title'),
                str_replace('{name}', $nick, self::translate('notify.follow_new_content')),
            );
        } catch (Throwable $e) {
            Log::record(sprintf('关注通知发送失败 from=%d to=%d: %s', $user->id, $targetId, $e->getMessage()), 'error');
        }
    }

    /** 语言包缺该键（尚无译文的语言）时回退英文，不把键名本身当文案写进通知。 */
    private static function translate(string $key): string
    {
        $text = (string) lang($key);

        return $text !== $key ? $text : (string) app('lang')->get($key, [], 'en');
    }

    /**
     * `DELETE /api/follow/{id}`：取关。未在关注中是幂等成功。
     *
     * @return bool 是否真正发生了"已关注 -> 未关注"的状态跃迁（供
     *              {@see \app\common\service\legacyapi\LegacyFollowApiService}
     *              在限流之后判定 v10 的"未关注该用户"分支用；v11 原生
     *              `DELETE /api/follow/{id}` 端点忽略此返回值）
     *
     * @throws ApiException validation_failed / not_found / too_many_requests
     */
    public function unfollow(User $user, int $targetId): bool
    {
        // D52：同 `follow()`，对应 v10 `Follow::unfollow()` 的
        // `_rateCheck('unfollow_rate_'.$user_id, 3)`，独立域 `unfollow_action`。
        $timespan = (int) $this->configService->get('follow')['timespan'];
        if ($timespan > 0) {
            $this->rateLimiter->assert('unfollow_action', 'user:' . $user->id, 1, $timespan);
        }

        if ($targetId === $user->id) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->assertUserExists($targetId);

        // 同 `follow()`：整个事务包一层共享死锁重试 util，理由见 `follow()`
        // 内对应注释。
        $wasActive = DeadlockRetry::run(function () use ($user, $targetId): bool {
            return Db::transaction(function () use ($user, $targetId): bool {
                [$forward, $reverse] = $this->lockPair($user->id, $targetId);

                if ($forward === null || (int) $forward['status'] !== 1) {
                    return false;
                }

                Db::name('user_follow')->where(['user_id' => $user->id, 'follow_uid' => $targetId])
                    ->update(['status' => 0, 'mutual' => 0]);

                if ($reverse !== null && (int) $reverse['mutual'] === 1) {
                    Db::name('user_follow')->where(['user_id' => $targetId, 'follow_uid' => $user->id])
                        ->update(['mutual' => 0]);
                }

                return true;
            });
        });

        if ($wasActive) {
            $this->counterBuffer->incr('user_follow_count', (string) $user->id, 'follow_count', -1);
            $this->counterBuffer->incr('user_fans_count', (string) $targetId, 'fans_count', -1);
        }

        return $wasActive;
    }

    /**
     * `GET /api/follow/following`：`targetUserId` 关注的人列表（分页）。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException not_found / validation_failed
     */
    public function following(int $targetUserId, array $query): array
    {
        return $this->list('user_id', 'follow_uid', $targetUserId, $query);
    }

    /**
     * `GET /api/follow/followers`：`targetUserId` 的粉丝列表（分页）。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException not_found / validation_failed
     */
    public function followers(int $targetUserId, array $query): array
    {
        return $this->list('follow_uid', 'user_id', $targetUserId, $query);
    }

    /**
     * `userId` 是否正在关注 `targetId`（当前生效状态，`status=1`）。v10
     * `Follow::isFollowing()` 等价能力（阶段 19L-5 批次六 Follow 兼容层
     * `status` 动作新增）。
     */
    public function isFollowing(int $userId, int $targetId): bool
    {
        if ($userId < 1 || $targetId < 1) {
            return false;
        }

        return Db::name('user_follow')
            ->where(['user_id' => $userId, 'follow_uid' => $targetId, 'status' => 1])
            ->find() !== null;
    }

    /**
     * `userId` 与 `targetId` 是否互相关注（`userId` 一侧生效行的
     * `mutual=1`）。v10 `Follow::isMutual()` 等价能力（阶段 19L-5 批次六
     * Follow 兼容层 `mutual` 动作新增）。
     */
    public function isMutual(int $userId, int $targetId): bool
    {
        if ($userId < 1 || $targetId < 1) {
            return false;
        }

        return Db::name('user_follow')
            ->where(['user_id' => $userId, 'follow_uid' => $targetId, 'status' => 1, 'mutual' => 1])
            ->find() !== null;
    }

    /**
     * `userId` 当前关注的人数（实时 `COUNT`，不是 `CounterBuffer` 缓冲值）。
     * v10 `Follow::status()` 回显的计数要求与落库结果强一致，`CounterBuffer`
     * 是异步批量落库、有滞后窗口，因此这里不能复用（阶段 19L-5 批次六 Follow
     * 兼容层 `status`/`profile` 动作新增）。
     */
    public function followingCount(int $userId): int
    {
        return (int) Db::name('user_follow')->where(['user_id' => $userId, 'status' => 1])->count();
    }

    /**
     * `userId` 的粉丝数（实时 `COUNT`），理由同 {@see self::followingCount()}。
     */
    public function fansCount(int $userId): int
    {
        return (int) Db::name('user_follow')->where(['follow_uid' => $userId, 'status' => 1])->count();
    }

    /**
     * `GET /api/follow/profile`（v10 `Follow::profile()`/
     * `Follow::profileData()` 等价能力，阶段 19L-5 批次六 Follow 兼容层
     * 新增）：他人主页公开信息。`uid` 不存在或账号非正常态（`status!==1`，
     * 三态见 `User` 模型类文档）分别是 404/403。字段白名单直接照抄 v10
     * `profileData()` 注释「字段白名单：绝不 select 隐私列」的口径——只选
     * `id/name/nick_name/portrait/status/created_at`，`password`/`random`/
     * `email`/`phone`/`qq`/`openid_*`/`question`/`answer` 等敏感列一律不进
     * 这条 SQL。
     *
     * @return array{user_id: int, name: string, nick_name: string, portrait: string,
     *     created_at: string, following_count: int, fans_count: int, dynamics_count: int,
     *     recent_dynamics: array<int, array<string, mixed>>, following: bool, mutual: bool, is_self: bool}
     *
     * @throws ApiException not_found / forbidden（账号非正常态）
     */
    public function profile(int $uid, int $viewerId): array
    {
        /** @var array<string, mixed>|null $user */
        $user = Db::name('user')->where('id', $uid)
            ->field(['id', 'name', 'nick_name', 'portrait', 'status', 'created_at'])
            ->find();

        if ($user === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        if ((int) $user['status'] !== 1) {
            throw new ApiException(ErrorCode::Forbidden);
        }

        $isSelf = $viewerId > 0 && $viewerId === $uid;

        $following = false;
        $mutual    = false;
        if ($viewerId > 0 && !$isSelf) {
            $following = $this->isFollowing($viewerId, $uid);
            $mutual    = $this->isMutual($viewerId, $uid);
        }

        $dynamicsTotal = (int) Db::name('dynamic')
            ->where('user_id', $uid)
            ->where('type', 'in', self::PROFILE_DYNAMIC_TYPES)
            ->count();

        /** @var array<int, array<string, mixed>> $recentRows */
        $recentRows = Db::name('dynamic')
            ->where('user_id', $uid)
            ->where('type', 'in', self::PROFILE_DYNAMIC_TYPES)
            ->order('created_at', 'desc')
            ->order('id', 'desc')
            ->limit(self::PROFILE_DYNAMIC_LIMIT)
            ->field(['id', 'user_id', 'type', 'mid', 'rid', 'pid', 'text', 'created_at'])
            ->select()->toArray();

        return [
            'user_id'         => $uid,
            'name'            => (string) $user['name'],
            'nick_name'       => (string) $user['nick_name'],
            'portrait'        => (string) $user['portrait'],
            'created_at'      => (string) $user['created_at'],
            'following_count' => $this->followingCount($uid),
            'fans_count'      => $this->fansCount($uid),
            'dynamics_count'  => $dynamicsTotal,
            'recent_dynamics' => $recentRows,
            'following'       => $following,
            'mutual'          => $mutual,
            'is_self'         => $isSelf,
        ];
    }

    /**
     * `GET /admin/follows`：权限点 `social.read`，只读列表，不做可见性/
     * 登录限制（后台排查用）。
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
        $builder = Db::name('user_follow');

        // ：`mutual` 筛选（v10 `admin/controller/Follow.php:29-31` 的 `follow_mutual`）
        foreach (['user_id', 'follow_uid', 'status', 'mutual'] as $key) {
            if (array_key_exists($key, $query)) {
                $builder->where($key, (int) $query[$key]);
            }
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->page($page, $perPage)->select()->toArray();

        $items = array_map(static fn (array $row): array => [
            'user_id'    => (int) $row['user_id'],
            'follow_uid' => (int) $row['follow_uid'],
            'status'     => (int) $row['status'],
            'mutual'     => (bool) $row['mutual'],
            'created_at' => (string) $row['created_at'],
        ], $rows);
        // ：v10 后台列表显示被关注者名字（`follow_user_name`）；v11 双方都给，界面按列取用
        $items = AdminUserDisplay::attach($items, 'user_id', 'user_name', 'user_portrait');
        $items = AdminUserDisplay::attach($items, 'follow_uid', 'follow_user_name', 'follow_portrait');

        return [
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `DELETE /admin/follows`（阶段 19「运维支撑与合规收尾」计划任务包
     * 19S）：`{pairs: [{user_id, follow_uid}]}`，形状校验在
     * `assertPairs()`。逐对独立处理，互不影响；不存在的 pair 幂等跳过，
     * 不计入返回的删除行数。详见类文档「批量删除」一节。
     *
     * @param array<int, mixed> $pairs
     *
     * @return int 实际删除的行数（不含幂等跳过的不存在 pair）
     *
     * @throws ApiException validation_failed
     */
    public function adminBatchDelete(array $pairs): int
    {
        $normalizedPairs = $this->assertPairs($pairs);

        $deleted = 0;
        foreach ($normalizedPairs as [$userId, $followUid]) {
            // 同 follow()/unfollow()：整个事务包一层共享死锁重试 util，
            // 理由见 follow() 内对应注释。
            $wasActive = DeadlockRetry::run(function () use ($userId, $followUid): ?bool {
                return Db::transaction(function () use ($userId, $followUid): ?bool {
                    [$forward, $reverse] = $this->lockPair($userId, $followUid);

                    if ($forward === null) {
                        return null;
                    }

                    $wasActive = (int) $forward['status'] === 1;

                    Db::name('user_follow')->where(['user_id' => $userId, 'follow_uid' => $followUid])->delete();

                    if ($wasActive && $reverse !== null && (int) $reverse['mutual'] === 1) {
                        Db::name('user_follow')->where(['user_id' => $followUid, 'follow_uid' => $userId])
                            ->update(['mutual' => 0]);
                    }

                    return $wasActive;
                });
            });

            if ($wasActive === null) {
                continue;
            }

            $deleted++;

            if ($wasActive) {
                $this->counterBuffer->incr('user_follow_count', (string) $userId, 'follow_count', -1);
                $this->counterBuffer->incr('user_fans_count', (string) $followUid, 'fans_count', -1);
            }
        }

        return $deleted;
    }

    /**
     * `PATCH /admin/follows/status`：把一批关注记录设为
     * `status=0`（管理员强制取关）或 `status=1`（恢复）。逐对独立事务、互不影响；不存在或已是目标状态的
     * 对幂等跳过、不计入返回值。不做用户取关的限流与「目标用户存在」检查（管理端操作的是已存在的记录）。
     *
     * - `status=0`：置 `status=0, mutual=0`；对侧行 `mutual=1` 则归 0；双方计数各 -1。
     * - `status=1`：置 `status=1`；对侧行关注中时两行 `mutual` 都置 1，否则本行 0；双方计数各 +1；
     *   不改 `created_at`（v10 只改状态列）。
     *
     * @param array<int, mixed> $pairs
     *
     * @return int 实际发生状态变化的行数
     *
     * @throws ApiException validation_failed
     */
    public function adminSetStatus(array $pairs, int $status): int
    {
        if ($status !== 0 && $status !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $normalizedPairs = $this->assertPairs($pairs);

        $changed = 0;
        foreach ($normalizedPairs as [$userId, $followUid]) {
            $transitioned = DeadlockRetry::run(function () use ($userId, $followUid, $status): bool {
                return Db::transaction(function () use ($userId, $followUid, $status): bool {
                    [$forward, $reverse] = $this->lockPair($userId, $followUid);

                    if ($forward === null || (int) $forward['status'] === $status) {
                        return false;
                    }

                    if ($status === 0) {
                        Db::name('user_follow')->where(['user_id' => $userId, 'follow_uid' => $followUid])
                            ->update(['status' => 0, 'mutual' => 0]);

                        if ($reverse !== null && (int) $reverse['mutual'] === 1) {
                            Db::name('user_follow')->where(['user_id' => $followUid, 'follow_uid' => $userId])
                                ->update(['mutual' => 0]);
                        }

                        return true;
                    }

                    $reverseActive = $reverse !== null && (int) $reverse['status'] === 1;

                    Db::name('user_follow')->where(['user_id' => $userId, 'follow_uid' => $followUid])
                        ->update(['status' => 1, 'mutual' => $reverseActive ? 1 : 0]);

                    if ($reverseActive && (int) $reverse['mutual'] !== 1) {
                        Db::name('user_follow')->where(['user_id' => $followUid, 'follow_uid' => $userId])
                            ->update(['mutual' => 1]);
                    }

                    return true;
                });
            });

            if (!$transitioned) {
                continue;
            }

            $changed++;

            $delta = $status === 1 ? 1 : -1;
            $this->counterBuffer->incr('user_follow_count', (string) $userId, 'follow_count', $delta);
            $this->counterBuffer->incr('user_fans_count', (string) $followUid, 'fans_count', $delta);
        }

        return $changed;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException not_found / validation_failed
     */
    private function list(string $filterColumn, string $peerColumn, int $targetUserId, array $query): array
    {
        if (array_diff_key($query, array_fill_keys(self::DEFAULT_LIST_QUERY_KEYS, true)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->assertUserExists($targetUserId);

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        // `Db::name()` 的静态返回类型是 `\think\db\Query`，但 PHPStan 顺着
        // `->alias()`（定义在父类 `BaseQuery`，返回 `$this`）往下推导时会
        // 丢掉这一层、退化成 `BaseQuery`，而 `join()` 是 `Query` 专属 trait
        // （`JoinAndViewQuery`）提供的方法——`BaseQuery` 上确实没有
        // `join()`。先给 `Db::name()` 的返回值单独标注类型，再在这个已标注
        // 类型的变量上继续链式调用，让 `->alias()` 的 `$this` 解析回
        // `Query` 而不是 `BaseQuery`。
        /** @var \think\db\Query $builder */
        $builder = Db::name('user_follow');
        $builder->alias('f')
            ->join('user u', 'u.id = f.' . $peerColumn)
            ->where('f.' . $filterColumn, $targetUserId)
            ->where('f.status', 1);

        $total = (clone $builder)->count();
        $rows  = $builder->order('f.created_at', 'desc')
            ->field(['u.id' => 'user_id', 'u.name' => 'name', 'u.nick_name' => 'nick_name', 'u.portrait' => 'portrait', 'f.mutual' => 'mutual', 'f.created_at' => 'created_at'])
            ->page($page, $perPage)->select()->toArray();

        return [
            'items' => array_map(static fn (array $row): array => [
                'user_id'    => (int) $row['user_id'],
                'name'       => (string) $row['name'],
                'nick_name'  => (string) $row['nick_name'],
                'portrait'   => (string) $row['portrait'],
                'mutual'     => (bool) $row['mutual'],
                'created_at' => (string) $row['created_at'],
            ], $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * 按 `(user_id, follow_uid)` 数值升序依次锁住"正向"（`user_id`=$a,
     * `follow_uid`=$b）与"反向"（`user_id`=$b, `follow_uid`=$a）两行
     * （存在才会被锁到，不存在时该主键值上的 `SELECT ... FOR UPDATE` 仍会
     * 产生间隙/唯一索引锁，足以序列化对同一 key 的并发 INSERT）。排序键
     * 与调用方是 A 操作 B 还是 B 操作 A 无关，只取决于两个 user id 的数值
     * 本身，两个并发方向的事务因此总是按同一个确定性顺序加锁，见类文档
     * 「并发安全」。
     *
     * 排错记录：最初用一条 `WHERE (user_id=$a AND follow_uid=$b) OR
     * (user_id=$b AND follow_uid=$a) ORDER BY user_id,follow_uid FOR
     * UPDATE` 单条查询实现"升序加锁"，`FollowConcurrencyTest` 并发跑
     * "A 关注 B" 与 "B 关注 A" 时会偶发死锁（`Deadlock found when trying
     * to get lock`）——`ORDER BY` 只保证**结果集**的顺序，不保证 InnoDB
     * 对 `OR` 两侧、分属两个不同主键值的范围扫描按同一顺序**加锁**（两个
     * 分支各自是一次独立的索引点查/范围扫描，执行计划不保证按 ORDER BY
     * 排完序再加锁，而是边扫描边加锁）。改成两条独立的 `SELECT ... FOR
     * UPDATE`，按数值升序依次单独执行——每条都是对主键的一次精确点查，
     * 不再有"一条语句内部顺序不确定"的空间，两个并发方向的事务因此总是
     * 先竞争同一个"较小"主键值的锁、再竞争"较大"的，不会出现互相等待。
     *
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null} [正向行, 反向行]
     */
    private function lockPair(int $a, int $b): array
    {
        $forwardKey = [$a, $b];
        $reverseKey = [$b, $a];
        $ordered    = $forwardKey <= $reverseKey ? [$forwardKey, $reverseKey] : [$reverseKey, $forwardKey];

        $rowsByKey = [];
        foreach ($ordered as [$userId, $followUid]) {
            /** @var array<string, mixed>|null $row */
            $row = Db::name('user_follow')
                ->where(['user_id' => $userId, 'follow_uid' => $followUid])
                ->lock(true)
                ->find();
            $rowsByKey[$userId . ':' . $followUid] = $row;
        }

        return [$rowsByKey[$a . ':' . $b] ?? null, $rowsByKey[$b . ':' . $a] ?? null];
    }

    /**
     * @throws ApiException not_found
     */
    private function assertUserExists(int $userId): void
    {
        if (Db::name('user')->where('id', $userId)->field(['id'])->find() === null) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }

    /**
     * `adminBatchDelete()` 入参形状校验：`pairs` 须是 1-1000 项的列表，
     * 每项须恰好含 `user_id`/`follow_uid` 两个键，值均为合法正整数（同
     * `user.id` 列宽）。去重（同一对出现多次只处理一次）。
     *
     * @param array<int, mixed> $pairs
     *
     * @return array<int, array{0: int, 1: int}>
     *
     * @throws ApiException validation_failed
     */
    private function assertPairs(array $pairs): array
    {
        if (!array_is_list($pairs) || $pairs === [] || count($pairs) > self::MAX_BATCH_DELETE_PAIRS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = [];
        $seen   = [];
        foreach ($pairs as $pair) {
            if (
                !is_array($pair)
                || array_diff_key($pair, ['user_id' => true, 'follow_uid' => true]) !== []
                || !array_key_exists('user_id', $pair)
                || !array_key_exists('follow_uid', $pair)
            ) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            if (
                !$this->strictPosInt($pair['user_id']) || (int) $pair['user_id']                                                 > self::MAX_USER_ID
                                                       || !$this->strictPosInt($pair['follow_uid']) || (int) $pair['follow_uid'] > self::MAX_USER_ID
            ) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $userId    = (int) $pair['user_id'];
            $followUid = (int) $pair['follow_uid'];
            $key       = $userId . ':' . $followUid;

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $result[] = [$userId, $followUid];
        }

        return $result;
    }
}
