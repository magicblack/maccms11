<?php

declare(strict_types=1);

namespace app\common\service\sign;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use app\common\service\task\TaskProgressService;
use DateTimeImmutable;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 每日签到 + 连续签到里程碑（阶段 11「会员变现」计划任务包 11B
 * 「签到 + 任务 + 里程碑」）。
 *
 * **唯一约束防重复签到**：`sign_log` 主键 `(user_id, sign_date)`
 * （迁移 `20260910000009`）天然保证一天只能签到一次，不先查后写——
 * `checkin()` 直接尝试插入，命中主键冲突（`DuplicateException`）即视为
 * 当天已签到，422 `sign_already_signed`（计划「v11 取舍」第 12 条）。
 *
 * **连签递增/断签归 1**：以「昨天」是否存在该用户的签到行判定，存在则
 * `serial_days = 昨天.serial_days + 1`，否则归 1（不看更早的历史）。
 *
 * **积分唯一入口**：签到奖励与里程碑奖励均经
 * `PointsLedgerService::record()`，禁止直改 `user.points`。
 *
 * **里程碑领取幂等**：`sign_milestone_log` 主键 `(user_id, milestone_id)`
 * 保证同一里程碑只会被真正领取一次；重复领取（无论是正常重试还是并发
 * 竞态）命中主键冲突时直接返回既有那笔的结果，`already_claimed=true`，
 * 不报错、不重复发放（计划「v11 取舍」第 12 条、验收标准 5）。
 */
final class SignInService
{
    /** v10 「每日签到」任务的 `task.action`（`SignLog::doSign()` 按它联动任务进度与签到积分）。 */
    private const DAILY_SIGN_TASK_ACTION = 'daily_sign';

    public function __construct(
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly ConfigService $configService,
        private readonly TaskProgressService $taskProgressService,
    ) {
    }

    /**
     * `POST /api/sign/checkin`。
     *
     * @return array{signed_today: bool, serial_days: int, points: int, balance_after: int}
     *
     * @throws ApiException sign_already_signed
     */
    public function checkin(int $userId): array
    {
        $today      = date('Y-m-d');
        $serialDays = $this->computeNextSerialDays($userId, $today);
        // v10 `SignLog::doSign()`：签到积分取「每日签到」任务（`task.action=daily_sign`，启用）的奖励积分，没有该
        // 任务才回落到默认值（v10 写死 5，v11 为 `sign.checkin_points` 配置，默认同为 5）。
        /** @var array<string, mixed>|null $dailySignTask */
        $dailySignTask = Db::name('task')->where('action', self::DAILY_SIGN_TASK_ACTION)->where('status', 1)->find();
        $points        = $dailySignTask !== null
            ? (int) $dailySignTask['points']
            : (int) $this->configService->get('sign')['checkin_points'];

        try {
            $result = Db::transaction(function () use ($userId, $today, $serialDays, $points): array {
                Db::name('sign_log')->insert([
                    'user_id'     => $userId,
                    'sign_date'   => $today,
                    'points'      => $points,
                    'serial_days' => $serialDays,
                    'created_at'  => date('Y-m-d H:i:s'),
                ]);

                return $this->pointsLedgerService->record(
                    $userId,
                    PointsBizTypeRegistry::SIGN_IN,
                    $today,
                    $points,
                    '',
                    '每日签到',
                );
            });
        } catch (DuplicateException) {
            throw new ApiException(ErrorCode::SignAlreadySigned);
        }

        // 任务打点是旁路，故意放在签到资金事务提交之后（11B 审核 P1-1 裁定，详见
        // TaskProgressService 类 docblock），不要挪回 `Db::transaction()` 里。v11 自创的 `sign_in` 动作
        // 不再打点（v10 没有，会让同名任务在签到后再领一份奖励，第 30 项）。
        // v10 `doSign()`：签到成功后同步「每日签到」任务的进度；若此次刚好达标，积分已在上面按任务奖励发放，
        // 直接把任务记录置为已领取（`status=2`、记积分与领取时间），避免任务中心里再领一次（不重复发奖）。
        if ($dailySignTask !== null) {
            $this->taskProgressService->increment($userId, self::DAILY_SIGN_TASK_ACTION);
            Db::name('task_log')
                ->where(['user_id' => $userId, 'task_id' => (int) $dailySignTask['id'], 'log_date' => $today, 'status' => 1])
                ->update(['status' => 2, 'points' => (int) $dailySignTask['points'], 'claimed_at' => date('Y-m-d H:i:s')]);
        }

        return [
            'signed_today'  => true,
            'serial_days'   => $serialDays,
            'points'        => $points,
            'balance_after' => (int) $result['balance_after'],
        ];
    }

    /**
     * `GET /api/sign/info`：签到状态、当前连签天数、本月签到日历、里程碑
     * 领取状态。
     *
     * @return array{signed_today: bool, serial_days: int, checkin_points: int, signed_dates: array<int, string>, milestones: array<int, array<string, mixed>>}
     */
    public function info(int $userId): array
    {
        $today       = date('Y-m-d');
        $signedToday = Db::name('sign_log')->where(['user_id' => $userId, 'sign_date' => $today])->find() !== null;
        $serialDays  = $this->currentSerialDays($userId);

        /** @var array<int, string> $signedDates */
        $signedDates = Db::name('sign_log')->where('user_id', $userId)
            ->whereBetween('sign_date', [date('Y-m-01'), date('Y-m-t')])
            ->order('sign_date', 'asc')
            ->column('sign_date');

        return [
            'signed_today'   => $signedToday,
            'serial_days'    => $serialDays,
            'checkin_points' => (int) $this->configService->get('sign')['checkin_points'],
            'signed_dates'   => array_values($signedDates),
            'milestones'     => $this->milestoneStatuses($userId, $serialDays),
        ];
    }

    /**
     * v10 兼容入口（`api.php/task/get_sign_info`/`get_task_list`/`daily_sign`）
     * 专用：还原 v10 `SignLog::getSignInfo()` 需要的全部数据。原生 `info()` 是
     * 固定出参形状（不含总签到次数、本月积分合计、下一档里程碑，里程碑排序按
     * `sort` 而 v10 按 `days`），兼容入口另开一个只读方法，不改原生形状。
     * 里程碑返回**原始行**（v11 物理列）附 `claim_status`：0 未达成 / 1 可领取 / 2 已领取
     * （不覆盖原始行的 `status` 启用标志）。
     *
     * @return array{signed_today: bool, serial_days: int, total_signs: int, month_dates: array<int, string>, month_total_points: int, milestones: array<int, array<string, mixed>>, next_milestone: array{days: int, points: int}|null}
     */
    public function summary(int $userId): array
    {
        $today       = date('Y-m-d');
        $signedToday = Db::name('sign_log')->where(['user_id' => $userId, 'sign_date' => $today])->find() !== null;
        $serialDays  = $this->currentSerialDays($userId);

        /** @var array<int, array<string, mixed>> $monthRows */
        $monthRows = Db::name('sign_log')->where('user_id', $userId)
            ->whereBetween('sign_date', [date('Y-m-01'), date('Y-m-t')])
            ->order('sign_date', 'asc')
            ->select()->toArray();

        $monthDates  = [];
        $monthPoints = 0;
        foreach ($monthRows as $row) {
            $monthDates[] = (string) $row['sign_date'];
            $monthPoints += (int) $row['points'];
        }

        /** @var array<int, int> $claimedIds */
        $claimedIds = Db::name('sign_milestone_log')->where('user_id', $userId)->column('milestone_id');

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('sign_milestone')->where('status', 1)
            ->order('days', 'asc')->order('id', 'asc')->select()->toArray();

        $milestones    = [];
        $nextMilestone = null;
        foreach ($rows as $row) {
            if (in_array((int) $row['id'], $claimedIds, true)) {
                $row['claim_status'] = 2;
            } elseif ($serialDays >= (int) $row['days']) {
                $row['claim_status'] = 1;
            } else {
                $row['claim_status'] = 0;
                $nextMilestone ??= ['days' => (int) $row['days'], 'points' => (int) $row['points']];
            }
            $milestones[] = $row;
        }

        return [
            'signed_today'       => $signedToday,
            'serial_days'        => $serialDays,
            'total_signs'        => (int) Db::name('sign_log')->where('user_id', $userId)->count(),
            'month_dates'        => $monthDates,
            'month_total_points' => $monthPoints,
            'milestones'         => $milestones,
            'next_milestone'     => $nextMilestone,
        ];
    }

    /**
     * `POST /api/sign/milestones/{id}/claim`。
     *
     * @return array{milestone_id: int, points: int, already_claimed: bool, balance_after?: int}
     *
     * @throws ApiException sign_milestone_not_found / sign_milestone_not_eligible
     */
    public function claimMilestone(int $userId, int $milestoneId): array
    {
        /** @var array<string, mixed>|null $milestone */
        $milestone = Db::name('sign_milestone')->where(['id' => $milestoneId, 'status' => 1])->find();
        if ($milestone === null) {
            throw new ApiException(ErrorCode::SignMilestoneNotFound);
        }

        // v10 `SignMilestone::claimMilestone()` 的判定顺序：先判连续天数是否达标，再判是否已领取——
        // 已领取之后又断签的会员重复领取，得到「未达标」而不是「已领取」。
        $serialDays = $this->currentSerialDays($userId);
        $needDays   = (int) $milestone['days'];
        if ($serialDays < $needDays) {
            throw new ApiException(ErrorCode::SignMilestoneNotEligible);
        }

        /** @var array<string, mixed>|null $existing */
        $existing = Db::name('sign_milestone_log')->where(['user_id' => $userId, 'milestone_id' => $milestoneId])->find();
        if ($existing !== null) {
            return [
                'milestone_id'    => $milestoneId,
                'points'          => (int) $existing['points'],
                'already_claimed' => true,
            ];
        }

        $points = (int) $milestone['points'];

        try {
            $result = Db::transaction(function () use ($userId, $milestoneId, $needDays, $points, $milestone): array {
                Db::name('sign_milestone_log')->insert([
                    'user_id'      => $userId,
                    'milestone_id' => $milestoneId,
                    'days'         => $needDays,
                    'points'       => $points,
                    'created_at'   => date('Y-m-d H:i:s'),
                ]);

                return $this->pointsLedgerService->record(
                    $userId,
                    PointsBizTypeRegistry::SIGN_MILESTONE,
                    'milestone:' . $milestoneId,
                    $points,
                    (string) $milestoneId,
                    (string) $milestone['name'],
                );
            });
        } catch (DuplicateException) {
            /** @var array<string, mixed>|null $raced */
            $raced = Db::name('sign_milestone_log')->where(['user_id' => $userId, 'milestone_id' => $milestoneId])->find();

            return [
                'milestone_id'    => $milestoneId,
                'points'          => $raced !== null ? (int) $raced['points'] : $points,
                'already_claimed' => true,
            ];
        }

        return [
            'milestone_id'    => $milestoneId,
            'points'          => $points,
            'already_claimed' => false,
            'balance_after'   => (int) $result['balance_after'],
        ];
    }

    /**
     * 新签到行的连签天数：昨天有签到行则 +1，否则归 1（断签）。
     */
    private function computeNextSerialDays(int $userId, string $today): int
    {
        $yesterday = self::previousDate($today);

        /** @var array<string, mixed>|null $prev */
        $prev = Db::name('sign_log')->where(['user_id' => $userId, 'sign_date' => $yesterday])->find();

        return $prev !== null ? (int) $prev['serial_days'] + 1 : 1;
    }

    /**
     * 当前有效连签天数：今天已签到用今天的行，否则看昨天的行（今天还没签，
     * 但连签尚未断），都没有则 0。
     */
    private function currentSerialDays(int $userId): int
    {
        $today = date('Y-m-d');

        /** @var array<string, mixed>|null $todayRow */
        $todayRow = Db::name('sign_log')->where(['user_id' => $userId, 'sign_date' => $today])->find();
        if ($todayRow !== null) {
            return (int) $todayRow['serial_days'];
        }

        $yesterday = self::previousDate($today);
        /** @var array<string, mixed>|null $yesterdayRow */
        $yesterdayRow = Db::name('sign_log')->where(['user_id' => $userId, 'sign_date' => $yesterday])->find();

        return $yesterdayRow !== null ? (int) $yesterdayRow['serial_days'] : 0;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function milestoneStatuses(int $userId, int $serialDays): array
    {
        /** @var array<int, int> $claimedIds */
        $claimedIds = Db::name('sign_milestone_log')->where('user_id', $userId)->column('milestone_id');

        /** @var array<int, array<string, mixed>> $milestones */
        $milestones = Db::name('sign_milestone')->where('status', 1)
            ->order('sort', 'asc')->order('days', 'asc')
            ->select()->toArray();

        return array_map(static function (array $milestone) use ($serialDays, $claimedIds): array {
            $claimed  = in_array((int) $milestone['id'], $claimedIds, true);
            $achieved = $serialDays >= (int) $milestone['days'];

            return [
                'id'          => (int) $milestone['id'],
                'name'        => (string) $milestone['name'],
                'days'        => (int) $milestone['days'],
                'points'      => (int) $milestone['points'],
                'icon'        => (string) $milestone['icon'],
                'description' => (string) $milestone['description'],
                'achieved'    => $achieved,
                'claimed'     => $claimed,
                'claimable'   => $achieved && !$claimed,
            ];
        }, $milestones);
    }

    /**
     * `$date`（`Y-m-d`）的前一天，同样是 `Y-m-d`。不用 `strtotime()`——它
     * 的返回类型是 `int|false`，`date()` 第二参不接受 `false`，改用
     * `DateTimeImmutable` 从类型上排除失败分支（`Y-m-d` 格式恒可解析）。
     */
    private static function previousDate(string $date): string
    {
        return (new DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    }
}
