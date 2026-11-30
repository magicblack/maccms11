<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\service\social\DynamicService;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `api.php/dynamics/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划
 * 批次六，G2 互动社交，设计文档第 17.9 节新增控制器，G2_HANDLERS 最后一个
 * 控制器）：v10 源码 `application/api/controller/Dynamics.php` +
 * `application/common/model/Dynamics.php`（`mac_dynamics` 表）。三个动作
 * `index`/`feed`/`user_dynamics`。读取逻辑新增在
 * {@see DynamicService::legacyFeedForUser()}/`legacyListForUser()`，均
 * **只给本兼容层用**，不改动 v11 原生 {@see \app\common\service\social\
 * FeedService}（游标分页时间线，两者并存互不复用）。`user_dynamics` 是
 * 派单原文点名的 v11-missing 能力（v10 有、v11 原生无对应端点）。
 *
 * **登录要求逐字对应 v10 源码**（不是同一套统一裁量）：`feed()` 无条件要求
 * 登录（v10 `if (!$user_id) return json(['code'=>1010,...]);`，紧跟在方法
 * 开头，不看任何参数）；`user_dynamics()` 仅当 `uid` 参数缺省或 `< 1` 时才
 * 要求登录（此时落回当前登录用户自己的 id）；一旦 `uid >= 1`，v10 源码
 * **完全不做任何登录/关注/好友关系校验**，允许匿名调用方查看任意用户的公开
 * 动态列表——这不是本类新增的口子，是 v10 源码本来就没有这层限制，照抄。
 *
 * **偏离表 D55**（非安全相关，不属于需作者裁决的安全项）：v10 `feedData()`/`userData()`
 * 从未对 `dynamic` 行做 {@see DynamicService::isVisible()} 那种"源内容当前
 * 状态"二次校验，只按类型白名单（`fav`/`comment`/`reply`/`follow`/`share`，
 * 比 v11 原生 7 类少 `danmaku`/`chat`）+ 关注关系（`feed`）/`user_id`
 * （`user_dynamics`）过滤。本类两个读动作逐字对应 v10，不额外收紧、不套用
 * `isVisible()`，与 v11 原生 `FeedService`（游标分页 + `isVisible()` 过滤，
 * 类型不设白名单）是两套并存的独立实现。
 *
 * 分页信封与 v10 源码 `Dynamics::listData()` 一致：
 * `{code,msg:'数据列表',page,pagecount,limit,total,list}`，`page`=
 * `isset($param['page']) ? max(1,intval(...)) : 1`，`limit`=
 * `isset($param['limit']) ? min(100,max(1,intval(...))) : 20`（默认值只在
 * 参数缺省时使用，不是 `intval('')` 的结果——与 `LegacyShareApiService::
 * history()` 同一 `isset()` 判断结构）。
 */
final class LegacyDynamicsApiService extends AbstractLegacyApiService
{
    public function __construct(
        LegacyApiSupport $support,
        private readonly DynamicService $dynamicService,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'         => self::emptyIndex(),
            'feed'          => $this->feed($request),
            'user_dynamics' => $this->userDynamics($request),
            default         => null,
        };
    }

    /**
     * v10 `Dynamics::feed()` → 模型 `feedData($user_id, $page, $limit)`：
     * 无条件要求登录（1010 `请先登录`），委托
     * {@see DynamicService::legacyFeedForUser()}（当前用户零关注时该方法
     * 内部直接返回空列表，不额外处理）。
     */
    private function feed(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('dynamics/login_required'));
        }

        [$page, $limit] = self::pageLimit($request);
        $result         = $this->dynamicService->legacyFeedForUser($user->id, $page, $limit);

        return self::envelope($result);
    }

    /**
     * v10 `Dynamics::user_dynamics()` → 模型 `userData($uid, $page,
     * $limit)`：`uid` 参数缺省或 `< 1` 时要求登录并落回当前用户自身 id
     * （1010 `请先登录`）；`uid >= 1` 时**不做任何关系校验**，允许匿名调用，
     * 逐字对应 v10 源码。委托 {@see DynamicService::legacyListForUser()}。
     */
    private function userDynamics(Request $request): Response
    {
        $params = self::params($request);
        $uid    = self::intParam($params, 'uid', 0);

        if ($uid < 1) {
            $user = $this->support->currentUser($request);
            if ($user === null) {
                return LegacyApiEnvelope::fail(1010, LegacyLang::t('dynamics/login_required'));
            }
            $uid = $user->id;
        }

        [$page, $limit] = self::pageLimit($request);
        $result         = $this->dynamicService->publicListForUser($uid, $page, $limit);

        return self::envelope($result);
    }

    /**
     * v10 `isset($param['page']) ? max(1,intval(...)) : 1` /
     * `isset($param['limit']) ? min(100,max(1,intval(...))) : 20`。
     *
     * @return array{0: int, 1: int}
     */
    private static function pageLimit(Request $request): array
    {
        $params = self::params($request);
        $page   = isset($params['page']) ? max(1, self::intParam($params, 'page', 1)) : 1;
        $limit  = isset($params['limit']) ? min(100, max(1, self::intParam($params, 'limit', 20))) : 20;

        return [$page, $limit];
    }

    /**
     * @param array{total: int, page: int, limit: int, list: array<int, array<string, mixed>>} $result
     */
    private static function envelope(array $result): Response
    {
        $total = $result['total'];
        $limit = $result['limit'];

        return LegacyApiEnvelope::raw([
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $result['page'],
            'pagecount' => (int) ceil($total / $limit),
            'limit'     => $limit,
            'total'     => $total,
            'list'      => $result['list'],
        ]);
    }
}
