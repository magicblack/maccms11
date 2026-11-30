<?php

declare(strict_types=1);

namespace app\common\service\task;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\content\ContentI18nRepository;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 任务定义 CRUD（后台，权限点 `task.read`/`task.create`/`task.update`/
 * `task.delete`）+ 前台任务列表/领取（阶段 11「会员变现」计划任务包 11B
 * 「签到 + 任务 + 里程碑」）。
 *
 * 进度自增在 `TaskProgressService`（服务端自增，本类不负责打点，只负责
 * 「读进度 → 领奖」）。
 *
 * **领取幂等**：达标（`task_log.status=1`）才允许领取，条件更新
 * `WHERE ... AND status = 1` 防止并发下重复发放；已领取（`status=2`）
 * 的重复调用直接返回既有结果，不报错、不重复发放（同
 * `SignInService::claimMilestone()` 的幂等口径）。
 */
final class TaskService
{
    private const TYPE_ONBOARDING     = 2;
    private const ONBOARDING_LOG_DATE = '1970-01-01';
    private const STATUS_IN_PROGRESS  = 0;
    private const STATUS_CLAIMABLE    = 1;
    private const STATUS_CLAIMED      = 2;

    /** `task_i18n` 的可译字段。 */
    private const I18N_FIELDS = ['name', 'description'];

    /** `task_i18n.name` 列宽 100（与主表 `task.name` 一致），覆盖仓储默认的 255。 */
    private const I18N_MAX_LENGTH_OVERRIDES = ['name' => 100];

    public function __construct(
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly ContentI18nRepository $i18nRepository,
    ) {
    }

    /**
     * `GET /api/tasks`：启用中的任务 + 当前用户本期的进度。
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        /** @var array<int, array<string, mixed>> $tasks */
        $tasks = Db::name('task')->where('status', 1)->order('sort', 'asc')->order('id', 'asc')->select()->toArray();

        return array_map(function (array $task) use ($userId): array {
            $taskId  = (int) $task['id'];
            $logDate = self::resolveLogDate((int) $task['type']);

            /** @var array<string, mixed>|null $row */
            $row = Db::name('task_log')->where(['user_id' => $userId, 'task_id' => $taskId, 'log_date' => $logDate])->find();

            return [
                'id'          => $taskId,
                'name'        => (string) $task['name'],
                'type'        => (int) $task['type'],
                'action'      => (string) $task['action'],
                'icon'        => (string) $task['icon'],
                'description' => (string) $task['description'],
                'points'      => (int) $task['points'],
                'target'      => (int) $task['target'],
                'progress'    => $row !== null ? (int) $row['progress'] : 0,
                'status'      => $row !== null ? (int) $row['status'] : self::STATUS_IN_PROGRESS,
            ];
        }, $tasks);
    }

    /**
     * v10 兼容入口（`api.php/task/get_task_list`）专用：新手任务「读时检测」
     * （v10 `TaskLog::getUserTaskStatus()` + `detectNewbieCompletion()`）。
     *
     * 对每个启用中的新手任务（`type != 1`），按 `action` 检测会员是否已经满足：
     * `bind_phone`（`phone` 非空）、`bind_email`（`email` 非空）、`set_portrait`
     * （`portrait` 非空）、`complete_profile`（`nick_name` 非空）、`first_pay`
     * （存在 `status=1` 的储值订单）；其它 `action` 一律视为未完成。检测到已完成且
     * 进度行不存在或 `status=0`，就把进度行写成 `progress=target`、`status=1`（待领取）；
     * 已是 `1`/`2` 的行不动（尤其不会把已领取的 `2` 改回 `1`），因此重复调用幂等。
     * 非空判定沿用 v10 的 `!empty()`（字符串 `'0'` 视为空）。
     *
     * 原生端点不调用本方法（原生新手任务只由 `TaskProgressService` 在行为点自增，
     * 且 v11 没有绑定手机/邮箱/头像等行为点的打点），此差异见设计文档 §18 D58。
     */
    public function syncNewbieCompletion(int $userId): void
    {
        /** @var array<string, mixed>|null $user */
        $user = Db::name('user')->where('id', $userId)->find();
        if ($user === null) {
            return;
        }

        /** @var array<int, array<string, mixed>> $tasks */
        $tasks = Db::name('task')->where('status', 1)->where('type', '<>', 1)->select()->toArray();

        foreach ($tasks as $task) {
            if (!$this->newbieCompleted((string) $task['action'], $user, $userId)) {
                continue;
            }

            $taskId = (int) $task['id'];
            $where  = ['user_id' => $userId, 'task_id' => $taskId, 'log_date' => self::ONBOARDING_LOG_DATE];

            if (Db::name('task_log')->where($where)->find() === null) {
                try {
                    Db::name('task_log')->insert($where + [
                        'action'     => (string) $task['action'],
                        'progress'   => 0,
                        'status'     => self::STATUS_IN_PROGRESS,
                        'points'     => 0,
                        'created_at' => date('Y-m-d H:i:s'),
                    ]);
                } catch (DuplicateException) {
                    // 并发下另一个请求先建了这一行，下面的条件更新照常处理。
                }
            }

            Db::name('task_log')->where($where)->where('status', self::STATUS_IN_PROGRESS)
                ->update(['progress' => (int) $task['target'], 'status' => self::STATUS_CLAIMABLE]);
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private function newbieCompleted(string $action, array $user, int $userId): bool
    {
        return match ($action) {
            'bind_phone'       => !empty($user['phone']),
            'bind_email'       => !empty($user['email']),
            'set_portrait'     => !empty($user['portrait']),
            'complete_profile' => !empty($user['nick_name']),
            'first_pay'        => Db::name('payment_order')->where(['user_id' => $userId, 'status' => 1])->count() > 0,
            default            => false,
        };
    }

    /**
     * v10 兼容入口（`api.php/task/get_task_list`）专用：启用中任务的**原始行**
     * （v11 物理列）附带本期进度与状态（`log_progress`/`log_status`），按 v10
     * 同款排序 `type asc, sort asc`（同组内并列按主键）。`listForUser()` 是原生端点
     * 的固定出参形状，不含 `sort`/`status`/`created_at`/`updated_at`，兼容入口
     * 需要这四列才能逐键还原 v10 任务行，因此另开一个只读方法，不改原生形状。
     *
     * @return array<int, array<string, mixed>>
     */
    public function activeRowsWithProgress(int $userId): array
    {
        /** @var array<int, array<string, mixed>> $tasks */
        $tasks = Db::name('task')->where('status', 1)
            ->order('type', 'asc')->order('sort', 'asc')->order('id', 'asc')->select()->toArray();

        return array_map(function (array $task) use ($userId): array {
            /** @var array<string, mixed>|null $row */
            $row = Db::name('task_log')->where([
                'user_id'  => $userId,
                'task_id'  => (int) $task['id'],
                'log_date' => self::resolveLogDate((int) $task['type']),
            ])->find();

            $task['log_progress'] = $row !== null ? (int) $row['progress'] : 0;
            $task['log_status']   = $row !== null ? (int) $row['status'] : self::STATUS_IN_PROGRESS;

            return $task;
        }, $tasks);
    }

    /**
     * 今日已领取任务奖励积分合计（v10 `getUserTaskStatus()` 的 `today_earned`：
     * 今日 `log_date` 且已领取 `status=2` 的 `points` 之和；新手任务用哨兵日期，
     * 天然不计入）。
     */
    public function todayEarned(int $userId): int
    {
        return (int) Db::name('task_log')
            ->where(['user_id' => $userId, 'log_date' => date('Y-m-d'), 'status' => self::STATUS_CLAIMED])
            ->sum('points');
    }

    /**
     * 本期是否已有该任务的进度行（v10 `claimReward()` 对「没有进度行」与
     * 「有进度行但未达标」分别给 1002/1003，`claim()` 的 `task_not_ready` 合并了
     * 这两种情形，兼容入口据此还原）。
     */
    public function hasPeriodLog(int $userId, int $taskId): bool
    {
        /** @var array<string, mixed>|null $task */
        $task = Db::name('task')->where('id', $taskId)->find();
        if ($task === null) {
            return false;
        }

        return Db::name('task_log')->where([
            'user_id'  => $userId,
            'task_id'  => $taskId,
            'log_date' => self::resolveLogDate((int) $task['type']),
        ])->find() !== null;
    }

    /**
     * `POST /api/tasks/{id}/claim`。
     *
     * @return array{task_id: int, points: int, already_claimed: bool, balance_after?: int}
     *
     * @throws ApiException task_not_found / task_not_ready
     */
    public function claim(int $userId, int $taskId): array
    {
        /** @var array<string, mixed>|null $task */
        $task = Db::name('task')->where(['id' => $taskId, 'status' => 1])->find();
        if ($task === null) {
            throw new ApiException(ErrorCode::TaskNotFound);
        }

        $logDate = self::resolveLogDate((int) $task['type']);

        /** @var array<string, mixed>|null $row */
        $row = Db::name('task_log')->where(['user_id' => $userId, 'task_id' => $taskId, 'log_date' => $logDate])->find();
        if ($row === null || (int) $row['status'] === self::STATUS_IN_PROGRESS) {
            throw new ApiException(ErrorCode::TaskNotReady);
        }

        if ((int) $row['status'] === self::STATUS_CLAIMED) {
            return ['task_id' => $taskId, 'points' => (int) $row['points'], 'already_claimed' => true];
        }

        $points         = (int) $task['points'];
        $idempotencyKey = 'task:' . $taskId . ':' . $logDate;

        return Db::transaction(function () use ($userId, $taskId, $logDate, $points, $task, $idempotencyKey): array {
            $affected = Db::name('task_log')
                ->where(['user_id' => $userId, 'task_id' => $taskId, 'log_date' => $logDate, 'status' => self::STATUS_CLAIMABLE])
                ->update(['status' => self::STATUS_CLAIMED, 'points' => $points, 'claimed_at' => date('Y-m-d H:i:s')]);

            if ($affected === 0) {
                // 竞态：条件更新 0 行的真实语义是「已被并发的另一个请求领取
                // 过」，不是「未达标」（11B 审核 P2-1 裁定）——查现状返回
                // 既有结果的幂等 200，同 `SignInService::claimMilestone()`
                // 口径一致，不再误报 422 task_not_ready。
                /** @var array<string, mixed>|null $raced */
                $raced = Db::name('task_log')->where(['user_id' => $userId, 'task_id' => $taskId, 'log_date' => $logDate])->find();

                return [
                    'task_id'         => $taskId,
                    'points'          => $raced !== null ? (int) $raced['points'] : $points,
                    'already_claimed' => true,
                ];
            }

            $ledger = $this->pointsLedgerService->record(
                $userId,
                PointsBizTypeRegistry::TASK_REWARD,
                $idempotencyKey,
                $points,
                (string) $taskId,
                (string) $task['name'],
            );

            return [
                'task_id'         => $taskId,
                'points'          => $points,
                'already_claimed' => false,
                'balance_after'   => (int) $ledger['balance_after'],
            ];
        });
    }

    /**
     * 筛选与排序照 v10 `Task::data()`：`status`/`type` 精确匹配，`wd` 模糊匹配 `name` 或 `action`，
     * 排序 `type, sort, id`。
     *
     * @param array{status?: int, type?: int, wd?: string} $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminList(int $page, int $perPage, array $filters = []): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('task');
        if (array_key_exists('status', $filters)) {
            $builder->where('status', $filters['status']);
        }
        if (array_key_exists('type', $filters)) {
            $builder->where('type', $filters['type']);
        }
        if (($filters['wd'] ?? '') !== '') {
            $like = '%' . strtr((string) $filters['wd'], ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
            $builder->where(function ($query) use ($like): void {
                $query->whereLike('name', $like)->whereOr('action', 'like', $like);
            });
        }
        $total = (clone $builder)->count();
        $rows  = $builder->order('type', 'asc')->order('sort', 'asc')->order('id', 'asc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::format(...), $rows), 'total' => $total];
    }

    /**
     * `GET /admin/tasks/{id}`：任务定义 + 全部已存译文。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function adminDetail(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('task')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $i18nRows = Db::name('task_i18n')->where('task_id', $id)->select()->toArray();

        return self::format($row) + ['i18n' => (object) $this->i18nRepository->format($i18nRows, self::I18N_FIELDS)];
    }

    /**
     * @param array<string, mixed> $data 已经过 `TaskWriteValidate` 校验
     *
     * @return array<string, mixed>
     *
     * @throws ApiException task_action_duplicate
     */
    public function create(array $data): array
    {
        $now  = date('Y-m-d H:i:s');
        $row  = self::normalize($data);
        $i18n = $this->normalizeI18n($data);

        $row['created_at'] = $now;
        $row['updated_at'] = $now;

        $id = Db::transaction(function () use ($row, $i18n, $now): int {
            try {
                $id = (int) Db::name('task')->insertGetId($row);
            } catch (DuplicateException) {
                throw new ApiException(ErrorCode::TaskActionDuplicate);
            }
            $this->i18nRepository->write('task_i18n', 'task_id', $id, $i18n, $now, self::I18N_FIELDS);

            return $id;
        });

        return $this->adminDetail($id);
    }

    /**
     * @param array<string, mixed> $data 已经过 `TaskWriteValidate` 校验
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found / task_action_duplicate
     */
    public function update(int $id, array $data): array
    {
        $this->assertExists($id);

        $row               = self::normalize($data);
        $row['updated_at'] = date('Y-m-d H:i:s');
        $i18n              = $this->normalizeI18n($data);

        Db::transaction(function () use ($id, $row, $i18n): void {
            try {
                Db::name('task')->where('id', $id)->update($row);
            } catch (DuplicateException) {
                throw new ApiException(ErrorCode::TaskActionDuplicate);
            }
            $this->i18nRepository->write('task_i18n', 'task_id', $id, $i18n, (string) $row['updated_at'], self::I18N_FIELDS);
        });

        return $this->adminDetail($id);
    }

    /**
     * 同时删除该任务的译文（v10 `Task::delData()` 级联 `ContentLang::deleteByContent('task', ...)`，）。
     *
     * @throws ApiException not_found
     */
    public function delete(int $id): void
    {
        $this->assertExists($id);

        Db::transaction(static function () use ($id): void {
            Db::name('task')->where('id', $id)->delete();
            Db::name('task_i18n')->where('task_id', $id)->delete();
        });
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, array<string, string>|null>
     */
    private function normalizeI18n(array $data): array
    {
        return array_key_exists('i18n', $data)
            ? $this->i18nRepository->normalize($data['i18n'], self::I18N_FIELDS, maxLengthOverrides: self::I18N_MAX_LENGTH_OVERRIDES)
            : [];
    }

    /**
     * `GET /admin/task-logs`（阶段 18「部署编排」计划任务包 18S，前端
     * 缺口 #2）：`task_log` 全表列 + 关联 `user_name`（`user` 表）+
     * `task_name`（`task` 表），关联行不存在时给空字符串，不报错。
     * `from`/`to` 按 `log_date`（闭区间），跨度上限沿用
     * `MailService::adminListLogs()` 的 90 天（同量级的业务事件记录，
     * 不是 `access_log` 那种 PV 级抽样日志，不套用它的 7 天上限）。
     *
     * 名称批量解析同 `GbookService::resolveUserNames()` 既定写法：按本页
     * 出现的 `user_id`/`task_id` 各去重后各发一次 `whereIn()`，查询次数
     * 与本页行数 N 无关。
     *
     * @param array<string, mixed> $query 已经过 `AdminTaskLogsListValidate` 校验
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException validation_failed（`from`/`to` 未成对出现，或区间超过 90 天）
     */
    public function adminListLogs(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('task_log');

        if (array_key_exists('user_id', $query)) {
            $builder->where('user_id', (int) $query['user_id']);
        }
        if (array_key_exists('task_id', $query)) {
            $builder->where('task_id', (int) $query['task_id']);
        }
        if (array_key_exists('status', $query)) {
            $builder->where('status', (int) $query['status']);
        }

        $hasFrom = array_key_exists('from', $query) && (string) $query['from'] !== '';
        $hasTo   = array_key_exists('to', $query)   && (string) $query['to']   !== '';

        if ($hasFrom xor $hasTo) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($hasFrom && $hasTo) {
            $fromTs = strtotime((string) $query['from']);
            $toTs   = strtotime((string) $query['to']);
            if ($fromTs === false || $toTs === false || $toTs < $fromTs || ($toTs - $fromTs) > self::LOG_MAX_RANGE_SECONDS) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $builder->whereBetween('log_date', [(string) $query['from'], (string) $query['to']]);
        }

        $total = (clone $builder)->count();
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        $userNames = self::resolveNames('user', array_map(static fn (array $row): int => (int) $row['user_id'], $rows));
        $taskNames = self::resolveTaskNames(array_map(static fn (array $row): int => (int) $row['task_id'], $rows));

        return [
            'items'    => array_map(static fn (array $row): array => self::formatLog($row, $userNames, $taskNames), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `DELETE /admin/task-logs`（阶段 18「部署编排」计划任务包 18S，前端
     * 缺口 #2）：`{ids: int[]}`，形状校验（必填/去重/上限 1000）在
     * `TaskLogIdsValidate`，写审计由 `AdminAuditLogger` 自动记录（全局
     * 中间件，覆盖所有 POST/PUT/PATCH/DELETE 请求，本类不需要重复写）。
     * **不提供 `{all: true}`**：v11 其它批量删除端点都只接受 `ids`（阶段
     * 18 计划「范围外」一节）。删除「待领取」（`status=1`）的记录等于
     * 让会员丢掉未领奖励，允许删，不做额外拦截（计划原文）。
     *
     * @param array<int, int> $ids 已去重
     *
     * @return int 实际删除的行数
     */
    public function adminDeleteLogs(array $ids): int
    {
        $ids = array_values(array_unique($ids));

        return (int) Db::name('task_log')->whereIn('id', $ids)->delete();
    }

    /** `task_log`/`user_record` 等业务事件日志按天筛选的跨度上限（同 `MailService::adminListLogs()`）。 */
    private const LOG_MAX_RANGE_SECONDS = 90 * 86400;

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, string> id => 展示名
     */
    private static function resolveNames(string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name($table)->whereIn('id', $ids)->field(['id', 'name', 'nick_name'])->select()->toArray();

        $names = [];
        foreach ($rows as $row) {
            $nickName                = (string) ($row['nick_name'] ?? '');
            $names[(int) $row['id']] = $nickName !== '' ? $nickName : (string) $row['name'];
        }

        return $names;
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, string> id => 任务名称
     */
    private static function resolveTaskNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('task')->whereIn('id', $ids)->field(['id', 'name'])->select()->toArray();

        $names = [];
        foreach ($rows as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $userNames
     * @param array<int, string>   $taskNames
     *
     * @return array<string, mixed>
     */
    private static function formatLog(array $row, array $userNames, array $taskNames): array
    {
        $userId = (int) $row['user_id'];
        $taskId = (int) $row['task_id'];

        return [
            'id'         => (int) $row['id'],
            'user_id'    => $userId,
            'user_name'  => $userNames[$userId] ?? '',
            'task_id'    => $taskId,
            'task_name'  => $taskNames[$taskId] ?? '',
            'action'     => (string) $row['action'],
            'progress'   => (int) $row['progress'],
            'status'     => (int) $row['status'],
            'points'     => (int) $row['points'],
            'log_date'   => (string) $row['log_date'],
            'claimed_at' => $row['claimed_at'] !== null ? (string) $row['claimed_at'] : null,
            'created_at' => $row['created_at'] !== null ? (string) $row['created_at'] : null,
        ];
    }

    private static function resolveLogDate(int $type): string
    {
        return $type === self::TYPE_ONBOARDING ? self::ONBOARDING_LOG_DATE : date('Y-m-d');
    }

    /**
     * @throws ApiException not_found
     */
    private function assertExists(int $id): void
    {
        if (Db::name('task')->where('id', $id)->count() === 0) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function normalize(array $data): array
    {
        return [
            'name'        => (string) $data['name'],
            'type'        => (int) $data['type'],
            'action'      => (string) $data['action'],
            'icon'        => array_key_exists('icon', $data) ? (string) $data['icon'] : '',
            'description' => array_key_exists('description', $data) ? (string) $data['description'] : '',
            'points'      => (int) $data['points'],
            'target'      => (int) $data['target'],
            'sort'        => array_key_exists('sort', $data) ? (int) $data['sort'] : 0,
            'status'      => array_key_exists('status', $data) ? (int) $data['status'] : 1,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'name'        => (string) $row['name'],
            'type'        => (int) $row['type'],
            'action'      => (string) $row['action'],
            'icon'        => (string) $row['icon'],
            'description' => (string) $row['description'],
            'points'      => (int) $row['points'],
            'target'      => (int) $row['target'],
            'sort'        => (int) $row['sort'],
            'status'      => (int) $row['status'],
            'created_at'  => (string) $row['created_at'],
            'updated_at'  => (string) $row['updated_at'],
        ];
    }
}
