<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\sign\SignInService;
use app\common\service\task\TaskProgressService;
use app\common\service\task\TaskService;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `api.php/task/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次七
 * G3 会员变现与交易，19l6）：v10 源码 `application/api/controller/Task.php`
 * 六个动作 `get_task_list`/`daily_sign`/`get_sign_info`/
 * `claim_sign_milestone`/`claim_reward`/`report_progress`。v10 六个动作各自
 * 调用 `model('User')->checkLogin()`，未登录一律 `1401 请先登录`（
 * `lang('task/login_required')`），构造函数先过 `PublicApi::check_config()`
 * 网关（由 {@see AbstractLegacyApiService::handle()} 完成）。
 *
 * 业务落库全部复用既有 v11 原生 Service：{@see TaskService}（任务列表/领取）
 * 与 {@see SignInService}（签到/里程碑领取）。v10 出参形状（任务行/里程碑行
 * 逐列、`sign_info` 键集、错误码/文案）与 v11 原生出参不同，本类只做两层转换：
 * 「v10 参数形状 -> v11 Service 调用」与「v11 结果/异常 -> v10 出参」；为拿到
 * v10 形状所需的原始列/汇总数据，在 Service 上新增只读方法
 * （`TaskService::activeRowsWithProgress()`/`todayEarned()`/`hasPeriodLog()`、
 * `SignInService::summary()`），不改原生端点出参。
 *
 * **偏离表**（编号接 §17 的 D56 之后，本批次 Task 从 D57 起）：
 *
 * - **D57**（已改回 v10，作者 2026-10-08 裁定）：`report_progress` 按 v10 实现——客户端上报 `task_action`（`watch_vod`/
 *   `share_vod`/`post_comment` 白名单），服务端按 `action` 找启用任务，当天进度 +1 封顶 `target`，达标置待领取
 *   （{@see \app\common\service\task\TaskProgressService::reportByClient()}）。响应：任务不存在 `1001 任务不存在`，
 *   已达标 / 已领取 `1 任务已完成`（`info` 为进度行 10 键），否则 `1 ok`（同）。风险：客户端可以自行刷进度、
 *   领取任务积分；v11 原生刻意不提供此入口（服务端行为点自增，设计 §10）。作者 2026-10-08 裁定保留兼容入口。
 *   注意 v11 默认没有 v10 种子任务（`watch_vod` 等），需站长按 `action` 建同名任务才有效果。
 * - **D58**（已照 v10 补回，原「不复刻」判定作废）：v10 `get_task_list` 是「读时写」——
 *   对新手任务按 `bind_phone`/`bind_email`/`set_portrait`/`complete_profile`/`first_pay`
 *   现场检测并把 `task_log` 置为可领取。逻辑在 {@see TaskService::syncNewbieCompletion()}，
 *   本类 `get_task_list` 先调它再读列表。v11 字段对应：`user_phone`->`user.phone`、
 *   `user_email`->`user.email`、`user_portrait`->`user.portrait`、`user_nick_name`->
 *   `user.nick_name`、`order_status=1`->`payment_order.status=1`，均有对应。原生
 *   端点不调用（v11 没有这些行为点的自增，只在兼容层补）。v11 默认没有 v10 的种子
 *   任务，列表内容取决于后台配置；新手任务进度日期哨兵 v11 是 `1970-01-01`（v10
 *   `2000-01-01`），仅内部存储差异。
 * - **D59**（签到与任务奖励叠加）：已照 v10 补回。v10 `doSign()` 在签到成功后把
 *   「每日签到」任务（`daily_sign`）直接置为已领取，任务中心不再重复发奖；
 *   v11 `SignInService::checkin()` 同样处理，且不再对自创的 `sign_in` 动作打点
 *   （第 30 项），后台建 `sign_in` 任务也不会产生可领取记录。
 * - **D60**（里程碑领取的判定顺序）：v10 先判「连续天数是否达标」再判「是否已领」，
 *   v11 `claimMilestone()` 先判已领。仅当「已领过、之后又断签导致当前连签
 *   不再达标」时两者结果不同：v10 `1002 连续签到天数未达标`，本类 `1003 里程碑
 *   奖励已领取`（都是失败、都不再发放）。
 */
final class LegacyTaskApiService extends AbstractLegacyApiService
{
    /** v10 `report_progress` 的 `task_action` 参数白名单（v10 源码硬编码）。 */
    private const REPORTABLE_ACTIONS = ['watch_vod', 'share_vod', 'post_comment'];

    public function __construct(
        LegacyApiSupport $support,
        private readonly TaskService $taskService,
        private readonly SignInService $signInService,
        private readonly TaskProgressService $taskProgressService,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'                => self::emptyIndex(),
            'get_task_list'        => $this->getTaskList($request),
            'daily_sign'           => $this->dailySign($request),
            'get_sign_info'        => $this->getSignInfo($request),
            'claim_sign_milestone' => $this->claimSignMilestone($request),
            'claim_reward'         => $this->claimReward($request),
            'report_progress'      => $this->reportProgress($request),
            default                => null,
        };
    }

    private function getTaskList(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user instanceof User) {
            return $user;
        }

        $userId = (int) $user->id;
        $this->taskService->syncNewbieCompletion($userId);
        $daily  = [];
        $newbie = [];
        foreach ($this->taskService->activeRowsWithProgress($userId) as $row) {
            $item = self::taskRow($row);
            if ((int) $row['type'] === 1) {
                $daily[] = $item;
            } else {
                $newbie[] = $item;
            }
        }

        return LegacyApiEnvelope::ok([
            'daily_tasks'  => $daily,
            'newbie_tasks' => $newbie,
            'sign_info'    => $this->signInfo($userId),
            'today_earned' => $this->taskService->todayEarned($userId),
            'user_points'  => (int) $user->points,
        ], LegacyLang::t('obtain_ok'));
    }

    private function dailySign(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        try {
            $result = $this->signInService->checkin($userId);
        } catch (ApiException $e) {
            if ($e->code() === ErrorCode::SignAlreadySigned) {
                return LegacyApiEnvelope::fail(1001, LegacyLang::t('task/already_signed'));
            }

            return LegacyApiEnvelope::fail(1002, LegacyLang::t('save_err'));
        }

        $claimable = 0;
        foreach ($this->signInService->summary($userId)['milestones'] as $milestone) {
            if ((int) $milestone['claim_status'] === 1) {
                ++$claimable;
            }
        }

        return LegacyApiEnvelope::ok([
            'points'               => $result['points'],
            'base_points'          => $result['points'],
            'serial_days'          => $result['serial_days'],
            'claimable_milestones' => $claimable,
        ], LegacyLang::t('task/sign_ok'));
    }

    private function getSignInfo(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        return LegacyApiEnvelope::ok($this->signInfo($userId), LegacyLang::t('obtain_ok'));
    }

    private function claimSignMilestone(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        $milestoneId = self::intParam(self::params($request), 'milestone_id', 0);
        if ($milestoneId <= 0) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        try {
            $result = $this->signInService->claimMilestone($userId, $milestoneId);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::SignMilestoneNotFound    => LegacyApiEnvelope::fail(1001, LegacyLang::t('milestone/not_found')),
                ErrorCode::SignMilestoneNotEligible => LegacyApiEnvelope::fail(1002, LegacyLang::t('milestone/not_reached')),
                default                             => LegacyApiEnvelope::fail(1004, LegacyLang::t('save_err')),
            };
        }

        if ($result['already_claimed']) {
            return LegacyApiEnvelope::fail(1003, LegacyLang::t('milestone/already_claimed'));
        }

        $days = 0;
        foreach ($this->signInService->summary($userId)['milestones'] as $milestone) {
            if ((int) $milestone['id'] === $milestoneId) {
                $days = (int) $milestone['days'];
            }
        }

        return LegacyApiEnvelope::ok([
            'points'         => $result['points'],
            'milestone_days' => $days,
        ], LegacyLang::t('milestone/claim_ok'));
    }

    private function claimReward(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        $taskId = self::intParam(self::params($request), 'task_id', 0);
        if ($taskId <= 0) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        try {
            $result = $this->taskService->claim($userId, $taskId);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::TaskNotFound => LegacyApiEnvelope::fail(1001, LegacyLang::t('task/not_found')),
                ErrorCode::TaskNotReady => LegacyApiEnvelope::fail(
                    $this->taskService->hasPeriodLog($userId, $taskId) ? 1003 : 1002,
                    LegacyLang::t('task/not_completed'),
                ),
                default => LegacyApiEnvelope::fail(1005, LegacyLang::t('save_err')),
            };
        }

        if ($result['already_claimed']) {
            return LegacyApiEnvelope::fail(1004, LegacyLang::t('task/already_claimed'));
        }

        return LegacyApiEnvelope::ok(['points' => $result['points']], LegacyLang::t('coupon/receive_ok'));
    }

    /**
     * v10 `TaskLog::addProgress()`：客户端上报进度（D57，见类文档）。
     */
    private function reportProgress(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        $taskAction = self::strParam(self::params($request), 'task_action', '');
        if (!in_array($taskAction, self::REPORTABLE_ACTIONS, true)) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $result = $this->taskProgressService->reportByClient($userId, $taskAction);
        if (!$result['found']) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('task/not_found'));
        }

        /** @var array<string, mixed> $row */
        $row  = $result['row'];
        $info = [
            'log_id'         => (int) $row['id'],
            'user_id'        => (int) $row['user_id'],
            'task_id'        => (int) $row['task_id'],
            'task_action'    => (string) $row['action'],
            'log_progress'   => (int) $row['progress'],
            'log_status'     => (int) $row['status'],
            'log_points'     => (int) $row['points'],
            'log_date'       => (string) $row['log_date'],
            'log_time'       => LegacyContentRows::unixTs($row['created_at'] ?? null),
            'log_claim_time' => LegacyContentRows::unixTs($row['claimed_at'] ?? null),
        ];

        return LegacyApiEnvelope::ok($info, $result['already'] ? LegacyLang::t('task/already_done') : 'ok');
    }

    /**
     * v10 `SignLog::getSignInfo()` 的出参（键集与键序）。
     *
     * @return array<string, mixed>
     */
    private function signInfo(int $userId): array
    {
        $summary = $this->signInService->summary($userId);

        $milestones = array_map(static fn (array $m): array => [
            'milestone_id'       => (int) $m['id'],
            'milestone_name'     => (string) $m['name'],
            'milestone_days'     => (int) $m['days'],
            'milestone_points'   => (int) $m['points'],
            'milestone_icon'     => (string) $m['icon'],
            'milestone_desc'     => (string) $m['description'],
            'milestone_sort'     => (int) $m['sort'],
            'milestone_status'   => (int) $m['status'],
            'milestone_time_add' => LegacyContentRows::unixTs($m['created_at']),
            'milestone_time'     => LegacyContentRows::unixTs($m['updated_at']),
            'status'             => (int) $m['claim_status'],
        ], $summary['milestones']);

        return [
            'is_signed_today'    => $summary['signed_today'],
            'serial_days'        => $summary['serial_days'],
            'total_signs'        => $summary['total_signs'],
            'month_signs'        => count($summary['month_dates']),
            'month_dates'        => $summary['month_dates'],
            'month_total_points' => $summary['month_total_points'],
            'milestones'         => $milestones,
            'next_milestone'     => $summary['next_milestone'],
        ];
    }

    /**
     * v10 `task` 表行（12 列）+ `progress`/`status`（本期进度与状态）。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function taskRow(array $row): array
    {
        return [
            'task_id'       => (int) $row['id'],
            'task_name'     => (string) $row['name'],
            'task_type'     => (int) $row['type'],
            'task_action'   => (string) $row['action'],
            'task_icon'     => (string) $row['icon'],
            'task_desc'     => (string) $row['description'],
            'task_points'   => (int) $row['points'],
            'task_target'   => (int) $row['target'],
            'task_sort'     => (int) $row['sort'],
            'task_status'   => (int) $row['status'],
            'task_time_add' => LegacyContentRows::unixTs($row['created_at']),
            'task_time'     => LegacyContentRows::unixTs($row['updated_at']),
            'progress'      => (int) $row['log_progress'],
            'status'        => (int) $row['log_status'],
        ];
    }

    private function requireUser(Request $request): User|Response
    {
        return $this->support->currentUser($request) ?? LegacyApiEnvelope::fail(1401, LegacyLang::t('task/login_required'));
    }

    /**
     * 返回 `int` 表示已登录的用户 id，返回 `Response` 表示应直接作为失败响应返回。
     */
    private function requireLogin(Request $request): int|Response
    {
        $userId = $this->support->currentUserId($request);

        return $userId > 0 ? $userId : LegacyApiEnvelope::fail(1401, LegacyLang::t('task/login_required'));
    }
}
