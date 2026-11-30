<?php

declare(strict_types=1);

namespace app\common\job\CustomSchedule;

use app\common\service\metric\MetricsService;
use app\common\service\schedule\CustomScheduleActionRegistry;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 消费队列 `custom_schedule.run`（阶段 19「自定义定时任务」设计文档第 7
 * 节）：payload 只带 `{task_id}`（写法照抄 `app\common\job\Ext\SyncJob`
 * 的 `{job_id}` 模式），重新从 DB 读一次任务行的最新 `action_type`/
 * `param`，不把这些内容塞进队列 payload——"认领"与"参数在执行时刻仍然
 * 生效"之间没有陈旧数据风险。
 *
 * 顶层 `try/catch(Throwable)`（照抄 `app\common\job\Ext\SyncJob::fire()`
 * ——任何未预期异常必须让任务干净结束，不能让 think-queue 的 worker 因
 * 未捕获异常反复原样重投同一个任务）：
 * - 成功：`last_status=success`、`last_error=null`（清空，避免历史失败
 *   信息误导站长）。
 * - 失败：`last_status=failed`、`last_error`（截断到 500 字符，与表字段
 *   长度一致），并写两条 `custom_schedule.task_failed` 计数
 *   （`tag=''` 全局聚合 + `tag=(string)$taskId` 该任务专属）。
 *
 * `last_run_at` 不在本类里改——语义上"最近一次被派发的时间"由分发器/
 * 立即执行在认领时写入，与"最近一次真正开始执行的时间"对自定义任务这种
 * 单 Job 即完成的场景是同一个时刻，不需要拆成两个字段。
 */
final class RunJob
{
    /**
     * @param array{task_id: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        $taskId = (int) $data['task_id'];
        $now    = date('Y-m-d H:i:s');

        $task = Db::name('custom_schedule_task')->where('id', $taskId)->find();
        if ($task === null) {
            // 任务在认领之后、Job 真正跑之前被删除：没有行可以回写状态，
            // 直接丢弃，不是异常场景。
            $job->delete();

            return;
        }

        try {
            $entry = CustomScheduleActionRegistry::get((string) $task['action_type']);
            /** @var \app\common\service\schedule\action\CustomScheduleActionInterface $handler */
            $handler = app($entry['handler']);
            $param   = (array) json_decode((string) $task['param'], true);

            $handler->execute($param);

            Db::name('custom_schedule_task')->where('id', $taskId)->update([
                'last_status' => 'success',
                'last_error'  => null,
                'updated_at'  => $now,
            ]);
        } catch (Throwable $e) {
            Log::record(sprintf(
                'custom_schedule.run task_id=%d action_type=%s 执行失败：%s',
                $taskId,
                (string) $task['action_type'],
                $e->getMessage(),
            ), 'error');

            Db::name('custom_schedule_task')->where('id', $taskId)->update([
                'last_status' => 'failed',
                'last_error'  => mb_substr($e->getMessage(), 0, 500),
                'updated_at'  => $now,
            ]);

            /** @var MetricsService $metrics */
            $metrics = app(MetricsService::class);
            $metrics->incrementCounter(MetricsService::METRIC_CUSTOM_SCHEDULE_TASK_FAILED, '');
            $metrics->incrementCounter(MetricsService::METRIC_CUSTOM_SCHEDULE_TASK_FAILED, (string) $taskId);
        } finally {
            $job->delete();
        }
    }
}
