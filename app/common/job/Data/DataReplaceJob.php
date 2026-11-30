<?php

declare(strict_types=1);

namespace app\common\job\Data;

use app\common\service\data\DataReplaceTaskService;
use app\common\service\database\ClaimOutcome;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 批量数据操作任务（队列 `data.replace`，阶段 12「后台管理全集」计划
 * 任务包 12E，v11 取舍 5）：`POST /admin/data-replace`/`POST /admin/
 * batch-player` 登记的任务在这里真正执行替换。
 *
 * **裁定：批量替换绝不自动重跑**，任何 `$job->attempts()` 取值都先
 * `claim()`（`DataReplaceTaskService::claim()`，与 12D
 * `BackupTaskService::claim()` 完全同构的三态裁决）：
 * - `AlreadyFinished`：任务已经结束或不存在，`delete()` 退出。
 * - `ClaimedFresh`：正常首次执行（部署是单 worker 进程消费 `data`
 *   连接，见 `config/queue.php`，不存在两个执行体并发处理同一个仍在
 *   合法执行的任务的情形）。
 * - `RecoveredFromCrash`：上一次执行异常终止（worker 被杀/重启）。
 *   **直接 `markFailed()` + `delete()`，不执行任何真正的替换**——原因
 *   同 12D `RestoreJob`（见该类文档），但这里多一层理由：批量替换的
 *   原值记录（`data_replace_task_row`）只能在第一次真正执行时写入，
 *   一旦允许"崩溃后安全重来一遍"，第二次执行会把原值记录覆盖成"第一次
 *   替换后的值"，人工回溯（v11 取舍 5 明确不做自动回滚，原值记录是
 *   唯一的回溯依据）就彻底失效了；`contains` 匹配模式下重跑还可能因为
 *   `replace_value` 本身包含 `search_value` 子串而把数据二次污染
 *   （字段末尾追加类替换的经典陷阱）。运维应确认当前数据状态后，重新
 *   发起一次 `preview` + 提交（会拿到全新的、覆盖当前数据实况的指纹）。
 *
 * 与 `RestoreJob` 相同的已知限制：`execute()` 最后一块的分块事务提交
 * 成功、但还没来得及 `markDone()` 之前进程被杀，任务会被下一次投递
 * 判定为 `RecoveredFromCrash` 并标记失败——即使数据实际上已经全部替换
 * 完成。这是刻意的保守取舍（宁可运维多看一眼确认，不做"重跑一次反正是
 * 幂等"的假设），不是 bug；独立审核第一轮返工项 1 之后，`execute()`
 * 本身也不再保证"全部块要么都提交、要么都不提交"——中途某一块失败时，
 * 之前已提交的块保留其真实结果（不回滚），`markFailed()` 之前累计写入
 * 的 `replaced_count`/`skipped_count` 就是"已经真正落地"的部分，运维
 * 应据此判断，不要凭任务状态是 `failed` 就假设"什么都没做"。
 *
 * 不涉及对象存储/网络 I/O（纯 DB 内操作），因此不需要
 * `ObjectStorageErrorClassifier` 那一层网络错误分类重试——`execute()`
 * 内的任何异常（含 `ApiException`：阶段一命中行数在提交后增长超过上限）
 * 一律直接标记失败，不重试。
 */
final class DataReplaceJob
{
    public function __construct(
        private readonly DataReplaceTaskService $taskService,
    ) {
    }

    /**
     * @param array{task_id: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        $taskId = (int) $data['task_id'];

        $claim = $this->taskService->claim($taskId);
        if ($claim === ClaimOutcome::AlreadyFinished) {
            $job->delete();

            return;
        }

        if ($claim === ClaimOutcome::RecoveredFromCrash) {
            $message = '上一次执行异常终止（worker 被杀/重启），为避免覆盖已记录的原值/重复写入数据，'
                . '本次不自动重试；请人工确认当前数据状态后重新预览并提交';
            Log::record("data.replace task_id={$taskId} {$message}", 'warning');
            $this->taskService->markFailed($taskId, $message);
            $job->delete();

            return;
        }

        try {
            $result = $this->taskService->execute($taskId);
            $this->taskService->markDone($taskId, $result);
            $job->delete();
        } catch (Throwable $e) {
            Log::record("data.replace task_id={$taskId} 失败：" . $e->getMessage(), 'warning');
            $this->taskService->markFailed($taskId, $e->getMessage());
            $job->delete();
        }
    }
}
