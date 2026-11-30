<?php

declare(strict_types=1);

namespace app\common\service\task;

use think\db\exception\DuplicateException;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 任务进度自增（阶段 11「会员变现」计划任务包 11B「签到 + 任务 + 里程碑」，
 * 计划「v11 取舍」第 11 条）。
 *
 * **服务端自增，客户端不能上报进度**：v10 的 `report_progress` 由客户端
 * 上报，v11 改为在业务动作真正发生的地方（各自的 Service 内部）调用
 * `increment()`——这是相对 v10 的安全收紧，全站没有任何路由把 `progress`
 * 暴露成可写字段。已接入的既有行为点：
 *
 * - `app\common\service\sign\SignInService::checkin()`（v10 `daily_sign` 任务动作，
 *   仅当后台启用了该任务；v11 自创的 `sign_in` 动作已不再打点，见第 30 项）
 * - `app\common\service\social\CommentService::create()`（`ACTION_COMMENT`，
 *   仅登录会员）
 * - `app\common\service\social\ShareService::store()`（`ACTION_SHARE`，
 *   照 v10 分享成功即打点，含当天重复分享）
 * - `app\common\service\UserRecordService::upsert()`（`ACTION_FAVORITE`，
 *   仅新增收藏行时，复用其既有的 `$isNewFav` 判定）
 *
 * **每日任务 vs 新手任务**：`task.type` 1=每日，`task_log` 按
 * `(user_id, task_id, log_date)` 归属一行——每日任务 `log_date` 取当天
 * 日期，每天各自独立计数；`task.type` 2=新手（一次性）任务用固定哨兵日期
 * `ONBOARDING_LOG_DATE`，让它在会员的整个生命周期内只对应唯一一行，不随
 * 日期变化重开新的一行。
 *
 * **不重复触发**：达标（`status=1` 待领取）或已领取（`status=2`）之后，
 * 同一行不再继续自增——用条件更新 `WHERE ... AND status = 0` 兜底并发下
 * 的重复触发。
 *
 * **失败隔离（11B 审核 P1-1 裁定）——本类是旁路降级点**：任务打点从来不是
 * 主业务的一部分，`increment()` 内部任何 `Throwable`（DB 异常等）一律在
 * 本类内 `catch` 掉，只记 `Log::record($msg, 'error')`，**绝不向上抛**，
 * 同 `MeiliSyncService::syncMany()` 既有的「旁路降级吞异常 + 记日志」写法
 * （见该类 docstring）。修复前四个调用点是裸调用且完全没有异常隔离，
 * 曾导致评论/分享/收藏已经真实入库、签到积分已经发放，却因为打点这一步
 * 抛异常而让整个请求返回 500（11B 独立审核发现，见
 * `tests/Feature/TaskProgressIsolationTest.php` 的回归用例）。
 *
 * 调用方（`SignInService::checkin()`、`CommentService::create()`、
 * `ShareService::store()`、`UserRecordService::upsert()`）**无需、也不应
 * 再各自包一层 `try/catch`**——保持裸调用是刻意的最终设计，不是漏了保护：
 * 隔离契约统一收敛在本方法内部，四个调用点看到的永远是「调用即成功
 * 返回」，不需要关心、也不需要处理打点是否真的写库成功。日后如果新增
 * 第五个调用点，同样直接裸调用即可，不要在调用处新增 `try/catch`。
 *
 * `SignInService::checkin()` 里对 `increment()` 的调用被**刻意移到**
 * 签到资金事务（`sign_log` 插入 + `PointsLedgerService::record()`）提交
 * *之后*才执行——即便本方法已经吞掉了所有异常，把这次旁路调用留在资金
 * 事务里仍然是错的：会不必要地拉长事务持有时间，且一旦本方法未来的实现
 * 变化不慎打破了「绝不向上抛」这个契约，也不会连累已经应该成立的签到
 * 结果回滚。**这个调用位置是刻意的，后来者不要把它挪回事务内部。**
 */
final class TaskProgressService
{
    /** 新手任务（`task.type=2`）固定归属日期，保证同一用户同一任务终身只有一行。 */
    private const ONBOARDING_LOG_DATE = '1970-01-01';

    private const TYPE_ONBOARDING = 2;

    /** 发表评论（登录会员）。 */
    public const ACTION_COMMENT = 'comment';

    /**
     * 分享成功（P2c U3：v10 任务动作标识 `share_vod`，`Share::record()` 分享返回
     * 成功即打点，含当天重复分享、含任意 mid；标识与 v10 迁移过来的任务行、
     * 旧入口 `report_progress` 白名单一致）。
     */
    public const ACTION_SHARE = 'share_vod';

    /** 新增收藏。 */
    public const ACTION_FAVORITE = 'favorite';

    /**
     * 对所有登记了该 `action` 的启用中任务，把当前归属期的进度 +`$step`
     * （封顶为任务 `target`），达标即把 `status` 置为 1（待领取）。
     */
    public function increment(int $userId, string $action, int $step = 1): void
    {
        if ($step < 1) {
            return;
        }

        try {
            /** @var array<int, array<string, mixed>> $tasks */
            $tasks = Db::name('task')->where('action', $action)->where('status', 1)->select()->toArray();

            foreach ($tasks as $task) {
                $this->bumpOne($userId, $task, $step);
            }
        } catch (Throwable $e) {
            Log::record(
                sprintf('任务进度打点失败 user_id=%d action=%s: %s', $userId, $action, $e->getMessage()),
                'error',
            );
        }
    }

    /**
     * v10 兼容入口（`api.php/task/report_progress`）专用：客户端上报进度，逐字照 v10
     * `TaskLog::addProgress($user_id, $task_action, 1)`——按 `action` 找**启用**的任务（找不到
     * `found=false`），取或建**当天**的进度行（v10 对新手任务同样用当天日期），已达标 / 已领取
     * （`status>=1`）不再累加（`already=true`），否则进度 +1 封顶为 `target`，达标置 `status=1`。
     *
     * 这是 v10 的「客户端可写进度」——v11 原生刻意没有这个入口（服务端行为点自增），保留它是为兼容
     * 旧客户端，见设计文档 §18 D57（作者 2026-10-08 裁定照 v10 保留）。累加用条件更新（`WHERE status=0`），
     * 并发下不会超过 `target`。
     *
     * @return array{found: bool, already: bool, row: array<string, mixed>|null}
     */
    public function reportByClient(int $userId, string $action): array
    {
        /** @var array<string, mixed>|null $task */
        $task = Db::name('task')->where('action', $action)->where('status', 1)->find();
        if ($task === null) {
            return ['found' => false, 'already' => false, 'row' => null];
        }

        $taskId  = (int) $task['id'];
        $target  = (int) $task['target'];
        $logDate = date('Y-m-d');
        $where   = ['user_id' => $userId, 'task_id' => $taskId, 'log_date' => $logDate];

        try {
            if (Db::name('task_log')->where($where)->find() === null) {
                Db::name('task_log')->insert($where + [
                    'action' => $action, 'progress' => 0, 'status' => 0, 'points' => 0, 'created_at' => date('Y-m-d H:i:s'),
                ]);
            }
        } catch (DuplicateException) {
            // 并发下另一个请求先建了这一行。
        }

        /** @var array<string, mixed> $row */
        $row = Db::name('task_log')->where($where)->find();
        if ((int) $row['status'] >= 1) {
            return ['found' => true, 'already' => true, 'row' => $row];
        }

        // MySQL 单表 UPDATE 的赋值从左到右生效，后面的表达式看到的是前面已更新的列值：`status` 必须排在
        // `progress` 之前，它读到的才是更新前的 `progress`。
        Db::name('task_log')->where($where)->where('status', 0)->update([
            'status'   => Db::raw('IF(progress + 1 >= ' . $target . ', 1, 0)'),
            'progress' => Db::raw('LEAST(progress + 1, ' . $target . ')'),
        ]);

        /** @var array<string, mixed> $fresh */
        $fresh = Db::name('task_log')->where($where)->find();

        return ['found' => true, 'already' => false, 'row' => $fresh];
    }

    /**
     * @param array<string, mixed> $task
     */
    private function bumpOne(int $userId, array $task, int $step): void
    {
        $taskId  = (int) $task['id'];
        $target  = (int) $task['target'];
        $logDate = (int) $task['type'] === self::TYPE_ONBOARDING ? self::ONBOARDING_LOG_DATE : date('Y-m-d');

        Db::transaction(function () use ($userId, $taskId, $target, $logDate, $task, $step): void {
            /** @var array<string, mixed>|null $row */
            $row = Db::name('task_log')->where([
                'user_id' => $userId, 'task_id' => $taskId, 'log_date' => $logDate,
            ])->find();

            if ($row === null) {
                $progress = min($step, $target);
                $status   = $progress >= $target ? 1 : 0;
                $inserted = false;

                try {
                    Db::name('task_log')->insert([
                        'user_id'    => $userId,
                        'task_id'    => $taskId,
                        'action'     => (string) $task['action'],
                        'progress'   => $progress,
                        'status'     => $status,
                        'points'     => 0,
                        'log_date'   => $logDate,
                        'created_at' => date('Y-m-d H:i:s'),
                    ]);
                    $inserted = true;
                } catch (DuplicateException) {
                    // 并发下另一个请求先插入了这一行，回落到下面的条件更新分支。
                    $row = Db::name('task_log')->where([
                        'user_id' => $userId, 'task_id' => $taskId, 'log_date' => $logDate,
                    ])->find();
                }

                if ($inserted) {
                    return;
                }
            }

            if ($row === null || (int) $row['status'] !== 0) {
                // 找不到行（理论不可能到这）或者已经达标/领取过，不再累加。
                return;
            }

            $newProgress = min((int) $row['progress'] + $step, $target);
            $newStatus   = $newProgress >= $target ? 1 : 0;

            Db::name('task_log')->where('id', $row['id'])->where('status', 0)
                ->update(['progress' => $newProgress, 'status' => $newStatus]);
        });
    }
}
