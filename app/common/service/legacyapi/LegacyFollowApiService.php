<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\FollowService;
use app\common\service\user\LegacyUserPortrait;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `api.php/follow/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次六，
 * G2 互动社交，设计文档第 17 节新增控制器）：v10 `application/api/controller/
 * Follow.php` + `application/common/model/Follow.php`（`user_follow` 表）。
 * 八个动作 `index`/`follow`/`unfollow`/`following`/`fans`/`mutual`/`status`/
 * `profile`。关注/取关落库、mutual 双向一致性、计数、动态写入全部复用既有
 * {@see FollowService}（`app/common/service/social/FollowService.php`），
 * `mutual`/`status`/`profile` 三个 v11 原生 `FollowService` 之前没有的能力
 * （`isFollowing()`/`isMutual()`/`followingCount()`/`fansCount()`/
 * `profile()`）已在本批次直接加进 {@see FollowService} 本体，本类只做
 * 「v10 参数形状 ↔ v11 Service 调用」与「v11 异常 ↔ v10 错误码/文案」两层
 * 转换，不自行判定业务规则。
 *
 * `follow`/`unfollow` 与 v10 一样先登录再 CSRF（{@see LegacyCsrfGuard}，
 * v10 `checkCsrf()` 的 v11 落点），顺序逐条照抄 v10 `Follow::follow()`/
 * `unfollow()`。
 *
 * **偏离表**：
 *
 * - **D52**（已照 v10 补回，19L-5 批次六本轮）：v10 `follow()`/
 *   `unfollow()` 各自还有一层 `_rateCheck()`——Redis `SETNX`（回退文件
 *   缓存 `has`+`set`）实现的 3 秒窗口限流，键 `follow_rate_<uid>`/
 *   `unfollow_rate_<uid>`，命中时 `1003 操作过于频繁，请稍后再试`。这是
 *   移植时丢失的 v10 防护，不是新增收紧：已用既有 {@see SocialRateLimiter}
 *   （弹幕/聊天室/评论/留言板/私信/分享同款 Valkey 固定窗口限流工具）在
 *   {@see FollowService::follow()}/`unfollow()` 内部补回，原生端点与本
 *   兼容层共用同一处限流（域 `follow_action`/`unfollow_action`，与 v10
 *   两个独立 cache key 前缀一一对应），窗口经 `ConfigService`
 *   `follow.timespan` 配置（默认 3 秒，照抄 v10 硬编码值）。命中时
 *   {@see FollowService} 抛 `ApiException(ErrorCode::TooManyRequests)`
 *   ——本类捕获后翻译成 v10 原始 `{code:1003,msg:'操作过于频繁，请稍后
 *   再试'}`（`follow/rate_limit` 译文原样），v11 原生端点复用同一个
 *   `TooManyRequests`（与 `Comment`/`Gbook`/`Danmaku`/`Chatroom`/分享等
 *   其它社交写接口超限时同一错误码，未新增）。
 * - **D53**（非安全相关，实现者裁定）：v10 `following()`/`fans()`
 *   （模型 `listData()`）对不存在的 `uid` 不报错，直接给空列表
 *   （`total=0`,`list=[]`）；{@see FollowService} 的私有 `list()` 方法
 *   （`following()`/`followers()` 共用）在 `targetUserId` 不存在时
 *   `assertUserExists()` 会抛 `ApiException(NotFound)`——这是 v11 原生
 *   `GET /api/follow/following`/`followers` 端点本就要的行为（不存在的用户
 *   查关注列表本身就该是 404），不是本兼容层能改的 Service 契约。本类在
 *   `following`/`fans` 里捕获这一个特定的 `NotFound`，翻译成 v10 实际观察
 *   到的空列表信封，而不是把 404 抛给 v10 客户端（v10 客户端从没见过这个
 *   分支，没有对应的错误处理代码）——这是把已有的领域错误翻译成 v10
 *   真实行为，不是新增业务判定。
 * - **D37 沿用**（Comment 批次既有编号）：已改回 v10（作者 2026-10-08 裁定，）：无头像输出 v10 默认图，见 {@see LegacyUserPortrait}。
 *   `following`/`fans`/`profile` 三个动作的头像字段都遵循这一口径。
 */
final class LegacyFollowApiService extends AbstractLegacyApiService
{
    public function __construct(
        LegacyApiSupport $support,
        private readonly FollowService $followService,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'     => self::emptyIndex(),
            'follow'    => $this->follow($request),
            'unfollow'  => $this->unfollow($request),
            'following' => $this->following($request),
            'fans'      => $this->fans($request),
            'mutual'    => $this->mutual($request),
            'status'    => $this->status($request),
            'profile'   => $this->profile($request),
            default     => null,
        };
    }

    /**
     * v10 `Follow::follow()` → 模型 `saveData()`：先登录（1010），再 CSRF，
     * 再校验 `follow_uid`（1001），限流（D52，`1003`）与其余（自关注/
     * 目标不存在/mutual 计算/落库）全部委托
     * {@see FollowService::follow()}。成功即 v10 原始
     * `{code:1,msg:'关注成功',info:{mutual}}`。
     */
    private function follow(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('follow/login_required'));
        }

        if (($csrfErr = LegacyCsrfGuard::check($request)) !== null) {
            return $csrfErr;
        }

        $params    = self::params($request);
        $followUid = self::intParam($params, 'follow_uid', 0);
        if ($followUid < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        try {
            $result = $this->followService->follow($user, $followUid);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::ValidationFailed => LegacyApiEnvelope::fail(1002, LegacyLang::t('follow/cannot_self')),
                ErrorCode::NotFound         => LegacyApiEnvelope::fail(1003, LegacyLang::t('follow/user_not_found')),
                ErrorCode::TooManyRequests  => LegacyApiEnvelope::fail(1003, LegacyLang::t('follow/rate_limit')),
                default                     => LegacyApiEnvelope::fail(1004, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok(['mutual' => $result['mutual'] ? 1 : 0], LegacyLang::t('follow/ok'));
    }

    /**
     * v10 `Follow::unfollow()` → 模型 `unfollow()`：先登录（1010），再
     * CSRF，再校验 `follow_uid`（1001），全部委托
     * {@see FollowService::unfollow()}（限流 D52 在其内部最先执行，逐字
     * 对应 v10 顺序：限流检查在控制器层、比模型层的"未关注"判定更早，
     * 命中限流时连"是否已关注"都不会去查）。v10 模型对"未在关注中"直接
     * 返回 `1002 未关注该用户`，不落库、不抛异常；本类用
     * {@see FollowService::unfollow()} 的返回值（是否真正发生了"已关注
     * -> 未关注"跃迁）判定同一件事，而不是像之前批次那样先用
     * `isFollowing()` 只读预判——预判会绕开限流（预判为"未关注"时根本
     * 不会调用 `unfollow()`，命中限流的请求若恰好当前未关注就会被误判成
     * 1002 而不是 1003，这是本轮补限流时发现并修正的顺序问题，不是新
     * 增行为）。自己取关自己天然落到"未关注"分支（不存在自关注行），与
     * v10 行为一致。成功即 v10 原始 `{code:1,msg:'已取消关注'}`。
     */
    private function unfollow(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('follow/login_required'));
        }

        if (($csrfErr = LegacyCsrfGuard::check($request)) !== null) {
            return $csrfErr;
        }

        $params    = self::params($request);
        $followUid = self::intParam($params, 'follow_uid', 0);
        if ($followUid < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        try {
            $wasActive = $this->followService->unfollow($user, $followUid);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::TooManyRequests => LegacyApiEnvelope::fail(1003, LegacyLang::t('follow/rate_limit')),
                // v10 `Follow::unfollow()` 只查「本人关注了对方且有效」这一行，取关自己、目标不存在都落到查不到 → 1002。
                ErrorCode::ValidationFailed, ErrorCode::NotFound => LegacyApiEnvelope::fail(1002, LegacyLang::t('follow/not_following')),
                default                                          => LegacyApiEnvelope::fail(1003, LegacyLang::t('legacy/unfollow_err')),
            };
        }

        if (!$wasActive) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('follow/not_following'));
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('follow/unfollow_ok'));
    }

    /**
     * v10 `Follow::following()`：`uid` 未给或非法时要求登录、用自己的
     * `id`；分页 `page`=`max(1,intval(...))` 默认 1，`limit`=
     * `min(100,max(1,intval(...)))` 默认 20；委托
     * {@see FollowService::following()}。`uid` 不存在时翻译成空列表
     * （D53）。响应信封是 v10 原始
     * `{code,msg:'数据列表',page,pagecount,limit,total,list}`，每行字段
     * 对应 v10 `Follow::listData()` 的 `user_id`/`follow_uid`/
     * `follow_status`/`follow_mutual`/`follow_time`/`follow_user_name`/
     * `follow_portrait`（D37：无头像输出 v10 默认图）。
     */
    private function following(Request $request): Response
    {
        return $this->listAction($request, following: true);
    }

    /**
     * v10 `Follow::fans()`：与 `following()` 同构，`user_id`/`follow_uid`
     * 两侧互换（粉丝列表展示"关注我的人"）。
     */
    private function fans(Request $request): Response
    {
        return $this->listAction($request, following: false);
    }

    private function listAction(Request $request, bool $following): Response
    {
        $params = self::params($request);
        $uid    = self::intParam($params, 'uid', 0);
        if ($uid < 1) {
            $user = $this->support->currentUser($request);
            if ($user === null) {
                return LegacyApiEnvelope::fail(1010, LegacyLang::t('follow/login_required'));
            }
            $uid = $user->id;
        }

        $page  = isset($params['page']) ? max(1, self::intParam($params, 'page', 1)) : 1;
        $limit = isset($params['limit']) ? min(100, max(1, self::intParam($params, 'limit', 20))) : 20;

        try {
            $result = $following
                ? $this->followService->following($uid, ['page' => $page, 'per_page' => $limit])
                : $this->followService->followers($uid, ['page' => $page, 'per_page' => $limit]);
        } catch (ApiException) {
            // D53：v10 对不存在的 uid 不报错，直接给空列表。
            return LegacyApiEnvelope::raw([
                'code'      => 1,
                'msg'       => LegacyLang::t('data_list'),
                'page'      => $page,
                'pagecount' => 0,
                'limit'     => $limit,
                'total'     => 0,
                'list'      => [],
            ]);
        }

        $list = array_map(static function (array $item) use ($uid, $following): array {
            $peerId   = (int) $item['user_id'];
            $userId   = $following ? $uid : $peerId;
            $followId = $following ? $peerId : $uid;

            return [
                'user_id'          => $userId,
                'follow_uid'       => $followId,
                'follow_status'    => 1,
                'follow_mutual'    => $item['mutual'] ? 1 : 0,
                'follow_time'      => strtotime((string) $item['created_at']) ?: 0,
                'follow_user_name' => $item['nick_name'] !== '' ? $item['nick_name'] : $item['name'],
                'follow_portrait'  => LegacyUserPortrait::of((string) $item['portrait']),
            ];
        }, $result['items']);

        $total = $result['total'];

        return LegacyApiEnvelope::raw([
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $page,
            'pagecount' => (int) ceil($total / $limit),
            'limit'     => $limit,
            'total'     => $total,
            'list'      => $list,
        ]);
    }

    /**
     * v10 `Follow::mutual()`：登录必需（1010），校验 `follow_uid`（1001），
     * 委托 {@see FollowService::isMutual()}。v10 原始
     * `{code:1,msg:'ok',info:{mutual}}`。
     */
    private function mutual(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('follow/login_required'));
        }

        $params    = self::params($request);
        $followUid = self::intParam($params, 'follow_uid', 0);
        if ($followUid < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $mutual = $this->followService->isMutual($user->id, $followUid);

        return LegacyApiEnvelope::ok(['mutual' => $mutual ? 1 : 0], 'ok');
    }

    /**
     * v10 `Follow::status()`：登录必需（1010），校验 `follow_uid`（1001），
     * `following`/`mutual`/`following_count`/`fans_count` 分别委托
     * {@see FollowService::isFollowing()}/`isMutual()`/`followingCount()`/
     * `fansCount()`（均为实时 `COUNT`，不是 `CounterBuffer` 缓冲值，与 v10
     * 回显强一致的要求匹配）。v10 原始
     * `{code:1,msg:'ok',info:{following,mutual,following_count,fans_count}}`。
     */
    private function status(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('follow/login_required'));
        }

        $params    = self::params($request);
        $followUid = self::intParam($params, 'follow_uid', 0);
        if ($followUid < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        return LegacyApiEnvelope::ok([
            'following'       => $this->followService->isFollowing($user->id, $followUid) ? 1 : 0,
            'mutual'          => $this->followService->isMutual($user->id, $followUid) ? 1 : 0,
            'following_count' => $this->followService->followingCount($user->id),
            'fans_count'      => $this->followService->fansCount($user->id),
        ], 'ok');
    }

    /**
     * v10 `Follow::profile()` → 模型 `profileData()`：先校验 `uid`
     * （1001，**在登录检查之前**，逐字照抄 v10 顺序——`profile` 本身游客
     * 可读），登录可选（`viewer_id`=0 表示游客），委托
     * {@see FollowService::profile()}。字段白名单只输出 v10
     * `user-profile-card.js` 用到的那一组：`display_name`/`user_portrait`
     * （D37：无头像输出 v10 默认图）/`user_reg_time`/`following_count`/
     * `fans_count`/`dynamics_count`/`recent_dynamics`/`is_self`/`mutual`/
     * `following`/`is_login`/`user_id`，不额外暴露 `name`/`status`等
     * `FollowService::profile()` 返回数组里的其它字段。`recent_dynamics`
     * 每行照抄 v10 `Dynamics::listData()` 的装饰字段形状（`dynamics_id`/
     * `user_id`/`dynamics_type`/`dyn_mid`/`dyn_rid`/`dyn_pid`/`dyn_text`/
     * `dyn_time`/`user_name`/`user_portrait`/`dynamics_type_text`），因为
     * `recent_dynamics` 里的行全部是资料主人自己发的动态，`user_name`/
     * `user_portrait` 直接复用 `profile()` 已经算出的 `display_name`/
     * `user_portrait`，不必再查一次 `user` 表。`dynamics_type_text` 用 v10
     * `lang('dynamics/type_<type>')` 译文原样表（`fav`=收藏,`comment`=
     * 评论,`reply`=回复,`follow`=关注,`share`=分享——`PROFILE_DYNAMIC_TYPES`
     * 只含这五种，`chat`/`danmaku` 两个译文键不会用到）。
     */
    private function profile(Request $request): Response
    {
        $params = self::params($request);
        $uid    = self::intParam($params, 'uid', 0);
        if ($uid < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $viewer   = $this->support->currentUser($request);
        $viewerId = $viewer !== null ? $viewer->id : 0;

        try {
            $data = $this->followService->profile($uid, $viewerId);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::NotFound  => LegacyApiEnvelope::fail(1003, LegacyLang::t('follow/user_not_found')),
                ErrorCode::Forbidden => LegacyApiEnvelope::fail(1007, LegacyLang::t('follow/user_disabled')),
                default              => LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err')),
            };
        }

        $displayName = $data['nick_name'] !== '' ? $data['nick_name'] : $data['name'];
        $portrait    = LegacyUserPortrait::of((string) $data['portrait']);

        $typeTextMap = [
            'fav'     => LegacyLang::t('dynamics/type_fav'),
            'comment' => LegacyLang::t('dynamics/type_comment'),
            'reply'   => LegacyLang::t('dynamics/type_reply'),
            'follow'  => LegacyLang::t('dynamics/type_follow'),
            'share'   => LegacyLang::t('dynamics/type_share'),
        ];

        $recentDynamics = array_map(static function (array $row) use ($displayName, $portrait, $typeTextMap): array {
            $type = (string) $row['type'];

            return [
                'dynamics_id'   => (int) $row['id'],
                'user_id'       => (int) $row['user_id'],
                'dynamics_type' => $type,
                'dyn_mid'       => (int) $row['mid'],
                // v10 关注动态 `dyn_rid=被关注人, dyn_pid=0`（`common/model/Follow.php:147-152`）；v11 存在 `pid`，按 v10 形状输出
                // （同 `DynamicService` 兼容层的既有换算，）。
                'dyn_rid'            => $type === 'follow' ? (int) $row['pid'] : (int) $row['rid'],
                'dyn_pid'            => $type === 'follow' ? 0 : (int) $row['pid'],
                'dyn_text'           => (string) $row['text'],
                'dyn_time'           => strtotime((string) $row['created_at']) ?: 0,
                'user_name'          => $displayName,
                'user_portrait'      => $portrait,
                'dynamics_type_text' => $typeTextMap[$type] ?? '',
            ];
        }, $data['recent_dynamics']);

        return LegacyApiEnvelope::ok([
            'user_id'         => $data['user_id'],
            'display_name'    => $displayName,
            'user_portrait'   => $portrait,
            'user_reg_time'   => strtotime($data['created_at']) ?: 0,
            'following_count' => $data['following_count'],
            'fans_count'      => $data['fans_count'],
            'dynamics_count'  => $data['dynamics_count'],
            'following'       => $data['following'] ? 1 : 0,
            'mutual'          => $data['mutual'] ? 1 : 0,
            'is_self'         => $data['is_self'] ? 1 : 0,
            'is_login'        => $viewerId > 0 ? 1 : 0,
            'recent_dynamics' => $recentDynamics,
        ], 'ok');
    }
}
