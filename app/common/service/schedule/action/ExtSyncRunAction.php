<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Ext\SyncJob;
use app\common\service\aichat\external\ExternalSyncRunner;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;
use think\facade\Queue;

/**
 * `action_type=ext_sync_run`（对应 v10 `timming.php` 的 `extsync`）。`param` 恰好一个键，二选一：
 *
 * - `provider`：字符串，`trim` 后不超过 32 字符（与 `POST /admin/ai-search/sync` 同一上限），
 *   可以为空 = 全部数据源。执行 {@see ExternalSyncRunner::runDueJobs()}——为已启用数据源建任务、执行到期任务，
 *   原样返回 `{total, success, msg}`，与 v10 `Timming::extsync()`（`application/api/controller/Timming.php:158-168`）
 *   同口径：v10 定时器不检查站外目录总开关，这里也不检查（只有后台同步按钮检查）。
 * - `job_id`（v11 形态）：给某一条 8E 资源站 `ext_sync_job` 另接一条自定义调度节奏，直接投递同一个队列 `ext.sync`
 *   的 `app\common\job\Ext\SyncJob`，不新增出站请求路径。`job_id` 是否真实存在留给 `execute()` 判定（两层校验思路同
 *   `CollectRunAction`），不在 `assertParam()` 里查库。
 */
final class ExtSyncRunAction implements CustomScheduleActionInterface
{
    use ConcernsStrictIntegers;

    private const PROVIDER_MAX_LENGTH = 32;

    public function assertParam(array $raw): array
    {
        if (count($raw) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('provider', $raw)) {
            $provider = $raw['provider'];
            if (!is_string($provider) || mb_strlen(trim($provider)) > self::PROVIDER_MAX_LENGTH) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            return ['provider' => trim($provider)];
        }

        if (!array_key_exists('job_id', $raw) || !$this->strictPosInt($raw['job_id'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ['job_id' => (int) $raw['job_id']];
    }

    public function execute(array $param): array
    {
        if (array_key_exists('provider', $param)) {
            return app()->make(ExternalSyncRunner::class)->runDueJobs((string) $param['provider']);
        }

        $jobId = (int) $param['job_id'];

        $exists = Db::name('ext_sync_job')->where('id', $jobId)->find();
        if ($exists === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        Queue::push(SyncJob::class, ['job_id' => $jobId], 'ext.sync');

        return ['job_id' => $jobId, 'queued' => true];
    }
}
