<?php

declare(strict_types=1);

namespace app\common\service\aichat\external;

use app\common\service\ConfigService;
use Throwable;

/**
 * 站外目录同步：对每个已启用数据源建（或更新）一个 `federation_recent` 任务（v10 是 `feed_recent`，v11 与 8E 共用 `ext_sync_job`，见 {@see ExternalSourceRepository}；间隔 `max(300, ext_sync_interval)`），
 * 然后执行到期任务——抓 `fetchRecent(limit 20)`、条目写 `ext_source_item`、记 `ext_sync_log`、顺延下次运行；数据源未启用 -> 记失败日志并 `retry+1`，
 * 抛异常 -> 记失败日志（消息即异常消息）并 `retry+1`。没有到期任务返回 `{total:0, success:0, msg:'no due jobs'}`，否则 `{total, success, msg:'ok'}`（v10 字面量）。
 *
 * **与 v10 的差异**：数据源 code 被 8E 资源站占用（同 code、`type` 不是 `federation`）时不建任务；已有的该 code 任务到期时记失败日志
 * `provider code in use`、`retry+1`，不出站、不落库（`ext_source_item` 按 code 归属，落进去会混进 8E 资源站名下）。v10 没有 8E。
 *
 * 数据源自身失败（网络错误、响应不合规）按 v10 返回空数组，所以会记一条「sync ok、0 条」成功日志——v10 同，不修。
 * 触发入口两个，与 v10 相同：后台按钮 `POST /admin/ai-search/sync`（v10 `System::aisearchsync`，先检查站外目录总开关），
 * 与定时任务 `ext_sync_run` 的 `provider` 形态（v10 `Timming::extsync`，不检查总开关；，见 `ExtSyncRunAction`）。
 */
final class ExternalSyncRunner
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly ExternalSourceRegistry $registry,
        private readonly ExternalSourceRepository $repo,
    ) {
    }

    /**
     * @return array{total: int, success: int, msg: string}
     */
    public function runDueJobs(string $providerCode = ''): array
    {
        $providers = $this->registry->enabled();
        $interval  = max(300, (int) $this->configService->get('ai_search')['ext_sync_interval']);
        $taken     = [];
        foreach ($providers as $code => $provider) {
            if (!$this->repo->saveProviderSnapshot($code, $provider->label(), true, $this->registry->snapshotConf($code))) {
                $taken[$code] = true;

                continue;
            }
            $this->repo->upsertSyncJob($code, $interval);
        }

        $jobs = $this->repo->getDueSyncJobs($providerCode);
        if ($jobs === []) {
            return ['total' => 0, 'success' => 0, 'msg' => 'no due jobs'];
        }

        $total   = 0;
        $success = 0;
        foreach ($jobs as $job) {
            $total++;
            $jobId = (int) $job['id'];
            $code  = strtolower((string) $job['provider_code']);
            $every = (int) $job['interval_sec'];
            $retry = (int) $job['retry'];
            if (isset($taken[$code])) {
                $this->repo->addSyncLog($jobId, $code, false, 'provider code in use', 0, 0);
                $this->repo->updateJobSchedule($jobId, $every, $retry + 1);

                continue;
            }
            if (!isset($providers[$code])) {
                $this->repo->addSyncLog($jobId, $code, false, 'provider not enabled', 0, 0);
                $this->repo->updateJobSchedule($jobId, $every, $retry + 1);

                continue;
            }
            try {
                $rows  = $providers[$code]->fetchRecent(['limit' => 20]);
                $saved = $this->repo->saveItems($code, $rows);
                $this->repo->addSyncLog($jobId, $code, true, 'sync ok', count($rows), $saved);
                $this->repo->updateJobSchedule($jobId, $every, 0);
                $success++;
            } catch (Throwable $e) {
                $this->repo->addSyncLog($jobId, $code, false, $e->getMessage(), 0, 0);
                $this->repo->updateJobSchedule($jobId, $every, $retry + 1);
            }
        }

        return ['total' => $total, 'success' => $success, 'msg' => 'ok'];
    }
}
