<?php

declare(strict_types=1);

namespace app\common\service\schedule;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\CustomSchedule\RunJob;
use app\common\util\DeadlockRetry;
use app\common\validate\ConcernsStrictIntegers;
use think\db\exception\DuplicateException;
use think\facade\Db;
use think\facade\Queue;

/**
 * 站长自定义定时任务 CRUD + 立即执行（阶段 19「自定义定时任务」设计
 * 文档第 8/9 节），权限点 `custom_schedule_task.read`/`.create`/`.update`/
 * `.delete`/`.run`。控制器只做「入参校验形状 → 调本类 → 出参」，业务
 * 逻辑（唯一性校验、`action_type` 白名单转发给对应处理类的
 * `assertParam()`、`schedule_type` 与专属字段的互斥校验）全在本类，写法
 * 照抄 `ExtSyncJobService` 的既有分工。
 *
 * **「有效值」校验策略**：`PUT` 是局部更新（同 `ExtSyncJobService::
 * persist()`，只需提交要修改的字段），但 `action_type`/`param` 与
 * `schedule_type`/`interval_sec`/`weeks`/`hours` 两组字段各自内部存在
 * 强耦合（前者要求 `param` 匹配当前 `action_type` 的处理类；后者要求
 * `schedule_type` 与其专属字段互斥）。本类每次保存都取"提交值 ?? 库内
 * 现有值"合成一份完整的「有效状态」，对这份有效状态做一次完整校验——
 * 比"只校验本次提交的字段"更安全：不会出现"只改了 `weeks`，但库里现有
 * `schedule_type=interval` 与新 `weeks` 冲突却没人发现"这种半致命组合。
 *
 * **`next_run_at` 何时重算**：仅当 `schedule_type`/`interval_sec`/
 * `weeks`/`hours` 四者之一真的出现在本次提交里才重算（`interval` 型按
 * "立即到期"、`weekly_hourly` 型按 `CustomScheduleNextRunCalculator`
 * 从当前时刻找下一个命中整点，规则与新建时完全一致）；否则保留原值
 * 不动——避免"只改了 `description`/`status`"这类无关改动意外顺延/提前
 * 下一次执行时间。
 */
final class CustomScheduleTaskService
{
    use ConcernsStrictIntegers;

    private const ALLOWED_TOP_LEVEL_KEYS = [
        'name', 'description', 'action_type', 'param',
        'schedule_type', 'interval_sec', 'weeks', 'hours', 'status',
    ];

    private const SCHEDULE_TYPES = ['interval', 'weekly_hourly'];

    /** v10 `interval` 没有下限；分发器每分钟一轮，小于 60 的值等效为每轮都到期。 */
    public const MIN_INTERVAL_SEC = 1;
    public const MAX_INTERVAL_SEC = 2592000; // 30 天，同 ExtSyncJobService::MAX_INTERVAL 既有惯例

    private const NAME_MAX_LENGTH        = 64;
    private const DESCRIPTION_MAX_LENGTH = 255;

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage, ?int $status, ?string $actionType): array
    {
        $query = Db::name('custom_schedule_task');
        if ($status !== null) {
            $query->where('status', $status);
        }
        if ($actionType !== null) {
            $query->where('action_type', $actionType);
        }

        $total = (clone $query)->count();
        $rows  = $query->order('id', 'asc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        return $this->format($this->findOrFail($id));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data, int $adminId): array
    {
        return $this->save(null, $data, $adminId);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        return $this->save($id, $data, null);
    }

    /**
     * `PUT /admin/custom-schedule-tasks/batch-status`：
     * 只改所选 id 的 `status`，不存在的 id 忽略，返回实际存在的条数（不是受影响行数——已经是目标状态的行也算，与 v10 一致）。
     * 不动 `next_run_at`：v10 启停只改 `status`，分发器只扫 `status=1`，停用期间到期的任务重新启用后立即补跑一次。
     *
     * @param array<int, int> $ids
     */
    public function batchStatus(array $ids, int $status): int
    {
        $uniqueIds = array_values(array_unique($ids));
        if ($uniqueIds === []) {
            return 0;
        }

        return (int) Db::transaction(static function () use ($uniqueIds, $status): int {
            $existing = Db::name('custom_schedule_task')->whereIn('id', $uniqueIds)->lock(true)->column('id');
            if ($existing !== []) {
                Db::name('custom_schedule_task')->whereIn('id', $existing)->update(['status' => $status, 'updated_at' => date('Y-m-d H:i:s')]);
            }

            return count($existing);
        });
    }

    public function delete(int $id): void
    {
        DeadlockRetry::run(function () use ($id): void {
            Db::transaction(function () use ($id): void {
                $row = Db::name('custom_schedule_task')->where('id', $id)->lock(true)->find();
                if ($row === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                Db::name('custom_schedule_task')->where('id', $id)->delete();
            });
        });
    }

    /**
     * `POST /admin/custom-schedule-tasks/{id}/run`（设计文档第 8 节）：
     * 对齐 v10「测试」按钮（`enforce=1`）——跳过 `next_run_at<=now()` 这个
     * 到期判断，直接做与分发器完全同一条件更新认领。
     *
     * ：`status=0`（已停用）的任务拒绝立即执行，照 v10 `Timming.php:53-57`
     * （`enforce` 也只对启用的任务生效）。v10 静默不执行；v11 用 422 `validation_failed`
     * 表达未执行，且发生在认领之前，不推进 `next_run_at`/`claim_seq`、不投递。
     *
     * @return array{queued: bool, task_id: int, next_run_at: string}
     *
     * @throws ApiException not_found / validation_failed / custom_schedule_task_busy
     */
    public function runNow(int $id): array
    {
        $row = $this->findOrFail($id);
        if ((int) $row['status'] !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $now = date('Y-m-d H:i:s');

        $nextRunAt = CustomScheduleNextRunCalculator::next($row, (int) strtotime($now));

        // ：WHERE 同时带上 `claim_seq`，SET 里 `claim_seq + 1`。MySQL 对「新值与旧值逐字节相同」的
        // UPDATE 返回 0 行受影响：同一秒内顺序点击第二次时 `next_run_at`/`last_run_at`/`updated_at` 三列都没变
        // （`weekly_hourly` 型的 `next_run_at` 本来每次都相同），会被误判成认领竞争。`claim_seq` 每次认领必变，
        // 条件命中时 `affected` 恒为 1；并发时多个请求读到同一 `(next_run_at, claim_seq)`，只有一个命中。
        $affected = Db::name('custom_schedule_task')
            ->where('id', $id)
            ->where('next_run_at', $row['next_run_at'])
            ->where('claim_seq', $row['claim_seq'])
            ->update([
                'next_run_at' => $nextRunAt,
                'last_run_at' => $now,
                'updated_at'  => $now,
                'claim_seq'   => Db::raw('claim_seq + 1'),
            ]);

        if ($affected === 0) {
            // 条件更新未命中：已经被分发器或另一个并发请求抢先认领（设计文档第 8 节）。同一请求者在同一秒内
            // 顺序再点一次不属于这种情况。
            throw new ApiException(ErrorCode::CustomScheduleTaskBusy);
        }

        Queue::push(RunJob::class, ['task_id' => $id], 'custom_schedule.run');

        return ['queued' => true, 'task_id' => $id, 'next_run_at' => $nextRunAt];
    }

    /**
     * `GET /admin/custom-schedule-action-types`：只读，供后台表单渲染
     * "选动作类型"下拉。
     *
     * @return array<int, array{action_type: string, description: string}>
     */
    public function actionTypes(): array
    {
        return array_map(
            static fn (array $entry): array => ['action_type' => $entry['action_type'], 'description' => $entry['description']],
            CustomScheduleActionRegistry::all(),
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function save(?int $id, array $data, ?int $adminId): array
    {
        $this->assertNoUnknownKeys($data);

        $taskId = DeadlockRetry::run(function () use ($id, $data, $adminId): int {
            return Db::transaction(function () use ($id, $data, $adminId): int {
                return $this->persist($id, $data, $adminId);
            });
        });

        return $this->detail($taskId);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function persist(?int $id, array $data, ?int $adminId): int
    {
        $isNew = $id === null;
        $now   = date('Y-m-d H:i:s');

        $existing = null;
        if (!$isNew) {
            $existing = Db::name('custom_schedule_task')->where('id', $id)->lock(true)->find();
            if ($existing === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        $attributes = [];

        // ---- name（唯一） ----
        if (array_key_exists('name', $data)) {
            $name = $data['name'];
            if (!is_string($name) || trim($name) === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['name'] = $name;
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // ---- description ----
        if (array_key_exists('description', $data)) {
            if (!is_string($data['description']) || mb_strlen($data['description']) > self::DESCRIPTION_MAX_LENGTH) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['description'] = $data['description'];
        } elseif ($isNew) {
            $attributes['description'] = '';
        }

        // ---- action_type + param（合成有效状态后一起校验，见类文档） ----
        $effectiveActionType = array_key_exists('action_type', $data)
            ? $data['action_type']
            : ($existing['action_type'] ?? null);
        if (!is_string($effectiveActionType) || !CustomScheduleActionRegistry::isKnown($effectiveActionType)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $rawParam = array_key_exists('param', $data)
            ? $data['param']
            : (array) json_decode((string) ($existing['param'] ?? '{}'), true);
        if (!is_array($rawParam)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        // 不在这里额外拒绝"是 list"——`array_is_list([])` 恒为 true，会把
        // 合法的空对象参数（如 push_broadcast_dispatch 不需要任何参数、
        // vod_publish_due 全部字段可选）误判成"传了个数组当对象"。真正的
        // 结构校验（顶层键必须在白名单内）交给各 action_type 处理类自己的
        // assertParam()——非法的数字键列表在那一层同样会被拒绝（键名不在
        // 白名单字符串集合里）。

        $entry = CustomScheduleActionRegistry::get($effectiveActionType);
        /** @var \app\common\service\schedule\action\CustomScheduleActionInterface $handler */
        $handler         = app($entry['handler']);
        $normalizedParam = $handler->assertParam($rawParam);

        $attributes['action_type'] = $effectiveActionType;
        $attributes['param']       = json_encode($normalizedParam, JSON_UNESCAPED_UNICODE);

        // ---- schedule_type + interval_sec/weeks/hours（同样合成有效状态） ----
        $scheduleTouched = array_key_exists('schedule_type', $data)
            || array_key_exists('interval_sec', $data)
            || array_key_exists('weeks', $data)
            || array_key_exists('hours', $data);

        $effectiveScheduleType = array_key_exists('schedule_type', $data)
            ? $data['schedule_type']
            : ($existing['schedule_type'] ?? null);
        if (!is_string($effectiveScheduleType) || !in_array($effectiveScheduleType, self::SCHEDULE_TYPES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $effectiveIntervalSec = array_key_exists('interval_sec', $data)
            ? $data['interval_sec']
            : ($existing['interval_sec'] ?? null);
        $effectiveWeeks = array_key_exists('weeks', $data)
            ? $data['weeks']
            : ($existing['weeks'] ?? null);
        $effectiveHours = array_key_exists('hours', $data)
            ? $data['hours']
            : ($existing['hours'] ?? null);

        [$normalizedIntervalSec, $normalizedWeeks, $normalizedHours] = $this->assertScheduleFields(
            $effectiveScheduleType,
            $effectiveIntervalSec,
            $effectiveWeeks,
            $effectiveHours,
        );

        $attributes['schedule_type'] = $effectiveScheduleType;
        $attributes['interval_sec']  = $normalizedIntervalSec;
        $attributes['weeks']         = $normalizedWeeks;
        $attributes['hours']         = $normalizedHours;

        // ---- status ----
        if (array_key_exists('status', $data)) {
            if (!$this->strictUint($data['status']) || (int) $data['status'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['status'] = (int) $data['status'];
        } elseif ($isNew) {
            $attributes['status'] = 1;
        }

        if ($isNew) {
            // v10 `application/api/controller/Timming.php::index()`：
            // `elseif(empty($v['runtime'])){ $shouldRun = true; }`——这个
            // 分支在 `if($v['status']=='1'){...}` 里排在最前，从未执行过
            // 的任务（`runtime` 为空）无条件判定到期，完全不看 `weeks`/
            // `hours` 是否命中当前窗口（周几+整点的窗口匹配只在这条
            // `elseif` 之后的 `else` 分支、即"已执行过至少一次"时才生效）。
            // v11 对齐：新建任务 `last_run_at` 恒为 null（从未执行过），
            // 不论 `schedule_type` 是 `interval` 还是 `weekly_hourly`，
            // `next_run_at` 一律取当前时刻（立即到期，创建后第一次分发
            // 轮询就会执行一次）；从第二次起（`last_run_at` 不再是
            // null）才按 `CustomScheduleNextRunCalculator` 的窗口语义
            // 判断，对应 v10 上述"已执行过"分支的周几+整点匹配。
            $attributes['next_run_at'] = $now;
            $attributes['last_run_at'] = null;
            $attributes['last_status'] = null;
            $attributes['last_error']  = null;
            $attributes['created_by']  = $adminId;
            $attributes['created_at']  = $now;
            $attributes['updated_at']  = $now;

            try {
                return (int) Db::name('custom_schedule_task')->insertGetId($attributes);
            } catch (DuplicateException) {
                throw new ApiException(ErrorCode::CustomScheduleTaskNameDuplicate);
            }
        }

        if ($scheduleTouched) {
            $attributes['next_run_at'] = $effectiveScheduleType === 'interval'
                ? date('Y-m-d H:i:s', CustomScheduleNextRunCalculator::firstDueFrom($normalizedWeeks, (int) strtotime($now)))
                : CustomScheduleNextRunCalculator::next(
                    ['schedule_type' => $effectiveScheduleType, 'weeks' => $normalizedWeeks, 'hours' => $normalizedHours],
                    (int) strtotime($now),
                );
        }

        $attributes['updated_at'] = $now;

        try {
            Db::name('custom_schedule_task')->where('id', $id)->update($attributes);
        } catch (DuplicateException) {
            throw new ApiException(ErrorCode::CustomScheduleTaskNameDuplicate);
        }

        return (int) $id;
    }

    /**
     * `schedule_type=interval` 要求 `interval_sec` 存在且合法范围内，
     * `hours` 必须为空，`weeks` 可选；
     * `schedule_type=weekly_hourly` 要求 `weeks`/`hours`、`interval_sec` 必须为空。
     * 字段组合不合法一律 `validation_failed`（设计文档第 9 节：这是"字段
     * 组合不合法"而不是需要站长单独识别的业务状态，不新增专属错误码）。
     *
     * @return array{0: int|null, 1: string|null, 2: string|null} [interval_sec, weeks, hours]
     */
    private function assertScheduleFields(string $scheduleType, mixed $intervalSec, mixed $weeks, mixed $hours): array
    {
        if ($scheduleType === 'interval') {
            if ($hours !== null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (!$this->strictPosInt($intervalSec)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $intervalSecInt = (int) $intervalSec;
            if ($intervalSecInt < self::MIN_INTERVAL_SEC || $intervalSecInt > self::MAX_INTERVAL_SEC) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            return [$intervalSecInt, $weeks === null ? null : $this->assertWeeksCsv($weeks), null];
        }

        // weekly_hourly
        if ($intervalSec !== null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $normalizedWeeks = $this->assertWeeksCsv($weeks);
        $normalizedHours = $this->assertHoursCsv($hours);

        return [null, $normalizedWeeks, $normalizedHours];
    }

    private function assertWeeksCsv(mixed $weeks): string
    {
        if (!is_string($weeks) || trim($weeks) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $parts = explode(',', $weeks);
        $set   = [];
        foreach ($parts as $part) {
            if (!preg_match('/^[0-6]$/', $part)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $set[(int) $part] = true;
        }

        $result = array_keys($set);
        sort($result);

        return implode(',', $result);
    }

    private function assertHoursCsv(mixed $hours): string
    {
        if (!is_string($hours) || trim($hours) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $parts = explode(',', $hours);
        $set   = [];
        foreach ($parts as $part) {
            if (!preg_match('/^([01][0-9]|2[0-3])$/', $part)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $set[(int) $part] = true;
        }

        $result = array_keys($set);
        sort($result);

        return implode(',', array_map(static fn (int $h): string => sprintf('%02d', $h), $result));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertNoUnknownKeys(array $data): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::ALLOWED_TOP_LEVEL_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('custom_schedule_task')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'name'          => (string) $row['name'],
            'description'   => (string) $row['description'],
            'action_type'   => (string) $row['action_type'],
            'param'         => (array) json_decode((string) $row['param'], true),
            'schedule_type' => (string) $row['schedule_type'],
            'interval_sec'  => $row['interval_sec'] !== null ? (int) $row['interval_sec'] : null,
            'weeks'         => $row['weeks'],
            'hours'         => $row['hours'],
            'status'        => (int) $row['status'],
            'last_run_at'   => $row['last_run_at'],
            'last_status'   => $row['last_status'],
            'last_error'    => $row['last_error'],
            'next_run_at'   => (string) $row['next_run_at'],
            'created_by'    => (int) $row['created_by'],
            'created_at'    => $row['created_at'],
            'updated_at'    => $row['updated_at'],
        ];
    }
}
