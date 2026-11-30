<?php

declare(strict_types=1);

namespace app\common\job\Collect;

use app\common\service\collect\CollectIngestService;
use app\common\service\collect\CollectRunService;
use app\common\service\collect\CollectSourceClient;
use app\common\service\http\CredentialMask;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;
use think\queue\Job;
use Throwable;

/**
 * 采集抓页任务（队列 `collect.fetch`，阶段 8「采集与数据交换」计划 8B，
 * v11 取舍 1/2；重试分类见独立审核第二轮返工 P1-2）：抓一页 → 投
 * `collect.ingest`（本页条目）。「未到最后一页时投下一页」的责任已经移到
 * `IngestJob`（见该类，P1-1：跟着 `CollectRunService::completePage()` 的
 * 幂等返回值走）。
 *
 * 出队即先查 `collect_run.status`：已取消则直接退出，不发起任何请求、不写
 * 任何库（验收标准 5）。网络错误按 `NetworkErrorKind` 分类：
 * `Timeout`/`ServerError`/`ConnectionFailed` 且尝试次数未达上限（3 次）时
 * `release()` 延迟重新入队（同一页重试，`collect_run` 只记 `last_error`，
 * `status` 保持 `running`）；`ClientError`（4xx）、解析失败
 * （`CollectParseException`）、出站拦截（`BlockedUrlException`）、响应体
 * 超限（`ResponseTooLargeException`），以及可重试错误耗尽重试次数，一律
 * `markFailed` 并删除任务——恢复靠站长显式调用「续采」（`current_page`
 * 停在上一次成功完成的页，续采从下一页重新投递）。
 *
 * @phpstan-type FetchJobData array{run_id: int, page: int}
 */
final class FetchJob
{
    /** 可重试网络错误的最大尝试次数（含首次），第 3 次仍失败直接 markFailed。 */
    private const MAX_ATTEMPTS = 3;

    /** 每次重试的延迟秒数按尝试次数线性增长（30/60/90...）。 */
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private readonly CollectRunService $runService,
        private readonly CollectSourceClient $sourceClient,
    ) {
    }

    /**
     * @param FetchJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        $runId = (int) $data['run_id'];
        $page  = (int) $data['page'];

        if ($this->runService->isCancelled($runId)) {
            $job->delete();

            return;
        }

        $run     = $this->runService->findRaw($runId);
        $collect = Db::name('collect')->where('id', $run['collect_id'])->find();
        if ($collect === null) {
            $this->runService->markFailed($runId, '资源站配置不存在（可能已被删除）');
            $job->delete();

            return;
        }

        $runParams = (array) json_decode((string) $run['param'], true);

        try {
            $result = $this->sourceClient->fetchPage($collect, $this->buildFetchParams($runParams, (int) $collect['mid']), $page);
        } catch (NetworkException $e) {
            $retryable = in_array($e->kind, [
                NetworkErrorKind::Timeout,
                NetworkErrorKind::ServerError,
                NetworkErrorKind::ConnectionFailed,
            ], true);

            if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
                Log::record("collect.fetch run_id={$runId} page={$page} 网络错误将重试（第 {$job->attempts()} 次尝试）：" . CredentialMask::mask($e->getMessage()), 'warning');
                $this->runService->recordTransientError($runId, $e->getMessage());
                $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

                return;
            }

            Log::record("collect.fetch run_id={$runId} page={$page} 失败：" . CredentialMask::mask($e->getMessage()), 'warning');
            $this->runService->markFailed($runId, $e->getMessage());
            $job->delete();

            return;
        } catch (Throwable $e) {
            Log::record("collect.fetch run_id={$runId} page={$page} 失败：" . CredentialMask::mask($e->getMessage()), 'warning');
            $this->runService->markFailed($runId, $e->getMessage());
            $job->delete();

            return;
        }

        $totalPages = max(1, $result['pagecount']);
        if ($page === 1) {
            $this->runService->setTotalPages($runId, $totalPages);
        }

        Queue::push(IngestJob::class, [
            'run_id' => $runId,
            'page'   => $page,
            'items'  => $result['list'],
        ], 'collect.ingest');

        $job->delete();
    }

    /**
     * @param array<string, mixed> $runParams
     *
     * @return array{ac: string, t?: int, h?: int, ids?: array<int, int|string>, wd?: string}
     */
    private function buildFetchParams(array $runParams, int $mid): array
    {
        $mode = (string) ($runParams['ac'] ?? 'all');

        $params = ['ac' => in_array($mid, [
            CollectIngestService::MID_ART,
            CollectIngestService::MID_MANGA,
            CollectIngestService::MID_ACTOR,
            CollectIngestService::MID_ROLE,
            CollectIngestService::MID_WEBSITE,
        ], true) ? 'detail' : 'videolist'];

        if ($mode === 'hours' && !empty($runParams['h'])) {
            $params['h'] = (int) $runParams['h'];
        }
        if ($mode === 'ids' && !empty($runParams['ids'])) {
            $params['ids'] = (array) $runParams['ids'];
        }
        // ：远端分类与关键词（v10 `Collect.php:189-200` 原样转给远端）。
        if (!empty($runParams['t'])) {
            $params['t'] = (int) $runParams['t'];
        }
        if (is_string($runParams['wd'] ?? null) && $runParams['wd'] !== '') {
            $params['wd'] = $runParams['wd'];
        }

        return $params;
    }
}
