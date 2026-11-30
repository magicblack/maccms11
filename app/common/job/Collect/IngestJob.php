<?php

declare(strict_types=1);

namespace app\common\job\Collect;

use app\common\service\collect\CollectImageDispatcher;
use app\common\service\collect\CollectIngestService;
use app\common\service\collect\CollectRunOverrides;
use app\common\service\collect\CollectRunService;
use app\common\service\ConfigService;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;
use think\queue\Job;
use Throwable;

/**
 * 采集入库任务（队列 `collect.ingest`，阶段 8「采集与数据交换」计划 8B）：
 * 入库 `collect.fetch` 抓到的一页条目，逐条经 `CollectIngestService` 走
 * 过滤/去重/opt/uprule/播放源管线，计数写回 `collect_run`，图片同步
 * 生效的条目（{@see CollectImageSyncPolicy}）额外投递 `collect.image`。
 *
 * 出队即先查 `collect_run.status`，已取消则直接退出、不写库（同
 * `FetchJob`，验收标准 5）。单条条目内部异常已由
 * `CollectIngestService::ingestItem()` 兜底捕获返回 `failed`，不会让一条
 * 脏数据带崩整页。
 *
 * 8B 遗留 P2（8E 补）：`completePage()` 成功推进页码后，投递下一页
 * `FetchJob` 若抛异常（如队列后端瞬时不可用），此前 `fire()` 没有顶层
 * 异常兜底，会让 run 永久停在 `running`——`resume()` 只接受
 * `failed`/`cancelled`，站长完全没有恢复手段。`fire()` 现在整体包一层
 * `catch(Throwable)`：按 8B 既定口径（`FetchJob`/`markFailed()` 对不可
 * 重试错误的处理方式）把 run 标记为 `failed` 并写 `last_error`，交给
 * 站长显式「续采」——不在 Job 内部自动重试整页入库，因为入库很可能已经
 * 部分生效，重跑整页有重复计数风险；`markFailed()` 本身是条件更新
 * （`WHERE status=running`），与其它并发路径竞争不会破坏状态机。
 *
 * @phpstan-type IngestJobData array{run_id: int, page: int, items: array<int, array<string, string>>}
 */
final class IngestJob
{
    public function __construct(
        private readonly CollectRunService $runService,
        private readonly CollectIngestService $ingestService,
        private readonly CollectImageDispatcher $imageDispatcher,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @param IngestJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        $runId = (int) $data['run_id'];

        try {
            $this->process($job, $runId, (int) $data['page'], $data['items']);
        } catch (Throwable $e) {
            Log::record("collect.ingest run_id={$runId} 顶层异常兜底：" . $e->getMessage(), 'error');
            $this->runService->markFailed($runId, $e->getMessage());
            $job->delete();
        }
    }

    /**
     * @param array<int, array<string, string>> $items
     */
    private function process(Job $job, int $runId, int $page, array $items): void
    {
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

        // ：本次运行按次覆盖的入库设置（v10 `vod_data()` 读 `$param['opt']` 等），只影响本次，不写回资源站。
        $collect = self::applyRunOverrides($collect, (array) json_decode((string) $run['param'], true));

        $inserted = 0;
        $updated  = 0;
        $skipped  = 0;
        $failed   = 0;

        foreach ($items as $item) {
            $result = $this->ingestService->ingestItem($collect, $item);

            switch ($result['outcome']) {
                case CollectIngestService::OUTCOME_INSERTED:
                    ++$inserted;

                    break;
                case CollectIngestService::OUTCOME_UPDATED:
                    ++$updated;

                    break;
                case CollectIngestService::OUTCOME_SKIPPED:
                    ++$skipped;

                    break;
                default:
                    ++$failed;

                    break;
            }

            $this->maybeDispatchImage($collect, $result);
        }

        // 独立审核第二轮返工 P1-1：`completePage()` 现在是一次带 WHERE 条件的
        // 幂等更新，未生效（页码不衔接/run 已不是 running）时返回 false——
        // "是否投递下一页" 的责任从 `FetchJob` 移到这里，跟着这个返回值走，
        // 迟到/重复的页不会把已经 done/failed/cancelled 的 run 又续上。
        $effective = $this->runService->completePage($runId, $page, $inserted, $updated, $skipped, $failed);
        if ($effective && $page < (int) $run['total_pages']) {
            $this->dispatchNextPage($run, $runId, $page + 1);
        }
        $job->delete();
    }

    /**
     * @param array<string, mixed> $collect `collect` 表原始行（json 列是字符串）
     * @param array<string, mixed> $param   `collect_run.param` 快照
     *
     * @return array<string, mixed>
     */
    private static function applyRunOverrides(array $collect, array $param): array
    {
        foreach (CollectRunOverrides::INGEST_KEYS as $key) {
            if (array_key_exists($key, $param)) {
                $collect[$key] = $key === 'filter_from' ? json_encode(array_values((array) $param[$key]), JSON_UNESCAPED_UNICODE) : (int) $param[$key];
            }
        }

        return $collect;
    }

    /**
     * ：后台发起的 run 按 `collect.page_interval_seconds` 隔几秒再抓下一页（v10 `app.collect_timespan`，
     * `Collect.php:1243-1272` 的 `mac_jump($url, collect_timespan)`；`empty()` 时取 3，所以 0 也是 3 秒）。
     * 计划任务发起的 run 立即投递：v10 计划任务走 `api.php`，`ENTRANCE == 'api'` 时直接抓下一页（`Collect.php:1226-1237`）。
     * `param` 里没有 `trigger` 的 run 按后台发起处理。
     *
     * @param array<string, mixed> $run
     */
    private function dispatchNextPage(array $run, int $runId, int $nextPage): void
    {
        $data  = ['run_id' => $runId, 'page' => $nextPage];
        $param = json_decode((string) $run['param'], true);
        if (is_array($param) && ($param['trigger'] ?? null) === CollectRunService::TRIGGER_SCHEDULE) {
            Queue::push(FetchJob::class, $data, 'collect.fetch');

            return;
        }

        $seconds = (int) ($this->configService->get('collect')['page_interval_seconds'] ?? 3);
        if ($seconds <= 0) {
            $seconds = 3;
        }
        Queue::later($seconds, FetchJob::class, $data, 'collect.fetch');
    }

    /**
     * @param array<string, mixed>                                                   $collect
     * @param array{outcome: string, id: ?int, mid: ?int, pic_url: ?string, message: ?string} $result
     */
    private function maybeDispatchImage(array $collect, array $result): void
    {
        // sync_pic_opt：0=跟随全局（按内容类型读 `collect.sync_pic_<类型>`，）1=开启 2=关闭。
        $this->imageDispatcher->dispatchIngestResult((int) $collect['sync_pic_opt'], $result);
    }
}
