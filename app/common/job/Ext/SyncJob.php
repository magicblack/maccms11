<?php

declare(strict_types=1);

namespace app\common\job\Ext;

use app\common\service\aichat\external\ExternalSourceRepository;
use app\common\service\collect\CollectParseException;
use app\common\service\collect\CollectSourceClient;
use app\common\service\ext\ExtProviderService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 外部数据源同步任务（队列 `ext.sync`，阶段 8「采集与数据交换」计划任务
 * 包 8E，v11 取舍 1/11）：按 `ext_sync_job` 指向的 `ext_provider.conf`
 * （maccms 协议资源站，复用 8B `CollectSourceClient::fetchPage()`，把
 * `conf` 直接拼成 `collect` 行同形状的数组）拉一页数据，标准化写入
 * `ext_source_item`，执行结果落 `ext_sync_log`。
 *
 * 定位区别于 8B 的 `collect.fetch`/`collect.ingest`：这里"定期拉一页做
 * 索引"，不是把资源站整站分页采集完，所以不复用 `collect_run` 状态机、
 * 也不会在本 Job 内部递归投递下一页——下一次执行由
 * `php think collect:dispatch-due` 按 `next_run_at` 重新调度。
 *
 * 去重：`ext_source_item` 唯一键 `(provider_code, item_key)`
 * （`database/migrations/20260910000012_create_collect_tables.php` 已建
 * `uk_provider_item`），逐条 `INSERT ... ON DUPLICATE KEY UPDATE`
 * （think-orm `duplicate()`，与 `SearchService::resolveOrderedIds()`/
 * `TypeI18n::upsert()` 同一写法），不先查后插，天然防并发双插。
 *
 * 网络错误分类严格照 8B `FetchJob` 口径：`NetworkErrorKind` 的
 * Timeout/ServerError/ConnectionFailed 且尝试次数未达上限（3 次）时
 * `release()` 延迟重试；`ClientError`/解析失败/`BlockedUrlException`/
 * 响应体超限，以及可重试错误耗尽重试次数，一律记 `ext_sync_log`
 * 失败并 `retry+1` 后删除任务。`fire()` 顶层 `catch(Throwable)` 兜底
 * （8B 遗留 P2 同一教训：任何未预料异常也必须让任务干净退出，不能让
 * think-queue 的 worker 因未捕获异常而反复原样重投同一个任务）。
 *
 * @phpstan-type SyncJobData array{job_id: int}
 */
final class SyncJob
{
    private const MAX_ATTEMPTS         = 3;
    private const RETRY_DELAY_SECONDS  = 30;
    private const TITLE_MAX_LENGTH     = 255;
    private const SNIPPET_MAX_LENGTH   = 500;
    private const URL_MAX_LENGTH       = 500;
    private const RELEASE_DATE_MAX_LEN = 20;

    public function __construct(private readonly CollectSourceClient $sourceClient)
    {
    }

    /**
     * @param SyncJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        try {
            $this->process($job, (int) $data['job_id']);
        } catch (Throwable $e) {
            Log::record('ext.sync job_id=' . $data['job_id'] . ' 未预期异常：' . $e->getMessage(), 'error');
            $job->delete();
        }
    }

    private function process(Job $job, int $jobId): void
    {
        $syncJob = Db::name('ext_sync_job')->where('id', $jobId)->find();
        if ($syncJob === null) {
            $job->delete();

            return;
        }

        // 联合同步任务由 ExternalSyncRunner 执行，不归本 Job：不记日志、不动 retry，直接丢弃（例如自定义调度动作误投了它的 id）。
        if ((string) $syncJob['type'] === ExternalSourceRepository::FEDERATION_JOB_TYPE) {
            $job->delete();

            return;
        }

        $provider = Db::name('ext_provider')->where('code', $syncJob['provider_code'])->find();
        if ($provider === null || (int) $provider['enabled'] !== 1 || (string) $provider['type'] !== ExtProviderService::TYPE_API) {
            $this->writeLog($jobId, (string) $syncJob['provider_code'], false, '数据源不存在、已停用或接入方式不是 api', 0, 0);
            $this->bumpRetry($jobId, true);
            $job->delete();

            return;
        }

        $conf   = (array) json_decode((string) $provider['conf'], true);
        $source = [
            'url'    => (string) ($conf['url'] ?? ''),
            'type'   => (int) ($conf['collect_type'] ?? 1),
            'appid'  => (string) ($conf['appid'] ?? ''),
            'appkey' => (string) ($conf['appkey'] ?? ''),
            'param'  => (string) ($conf['param'] ?? ''),
        ];
        $mid = (int) ($conf['mid'] ?? 0);

        $param = (array) json_decode((string) $syncJob['param'], true);
        $page  = max(1, (int) ($param['page'] ?? 1));

        try {
            $result = $this->sourceClient->fetchPage($source, ['ac' => 'list'], $page);
        } catch (NetworkException $e) {
            $retryable = in_array($e->kind, [
                NetworkErrorKind::Timeout,
                NetworkErrorKind::ServerError,
                NetworkErrorKind::ConnectionFailed,
            ], true);

            if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
                Log::record("ext.sync job_id={$jobId} 网络错误将重试（第 {$job->attempts()} 次尝试）：" . $e->getMessage(), 'warning');
                $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

                return;
            }

            $this->writeLog($jobId, (string) $syncJob['provider_code'], false, $e->getMessage(), 0, 0);
            $this->bumpRetry($jobId, true);
            $job->delete();

            return;
        } catch (BlockedUrlException|ResponseTooLargeException|CollectParseException $e) {
            $this->writeLog($jobId, (string) $syncJob['provider_code'], false, $e->getMessage(), 0, 0);
            $this->bumpRetry($jobId, true);
            $job->delete();

            return;
        }

        $now     = date('Y-m-d H:i:s');
        $success = 0;
        foreach ($result['list'] as $item) {
            $itemKey = (string) ($item['remote_id'] ?? '');
            if ($itemKey === '') {
                continue;
            }

            $itemUrl = $source['url'] . (str_contains($source['url'], '?') ? '&' : '?') . 'ac=detail&ids=' . rawurlencode($itemKey);

            /** @var \think\db\Query $query */
            $query = Db::name('ext_source_item');
            $query->duplicate(['mid', 'title', 'subtitle', 'snippet', 'url', 'cover', 'score', 'release_date', 'payload', 'updated_at'])->insert([
                'provider_code' => (string) $syncJob['provider_code'],
                'item_key'      => $itemKey,
                'mid'           => $mid,
                'title'         => mb_substr((string) ($item['name'] ?? ''), 0, self::TITLE_MAX_LENGTH),
                'subtitle'      => mb_substr((string) ($item['en'] ?? ''), 0, self::TITLE_MAX_LENGTH),
                'snippet'       => mb_substr((string) ($item['content'] ?? ''), 0, self::SNIPPET_MAX_LENGTH),
                'url'           => mb_substr($itemUrl, 0, self::URL_MAX_LENGTH),
                'cover'         => mb_substr((string) ($item['pic'] ?? ''), 0, self::URL_MAX_LENGTH),
                'score'         => 0,
                'release_date'  => mb_substr((string) ($item['year'] ?? ''), 0, self::RELEASE_DATE_MAX_LEN),
                'payload'       => json_encode($item, JSON_UNESCAPED_UNICODE),
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
            ++$success;
        }

        $this->writeLog($jobId, (string) $syncJob['provider_code'], true, 'ok', count($result['list']), $success);
        $this->bumpRetry($jobId, false);
        $job->delete();
    }

    private function writeLog(int $jobId, string $providerCode, bool $success, string $msg, int $total, int $successCount): void
    {
        Db::name('ext_sync_log')->insert([
            'job_id'        => $jobId,
            'provider_code' => $providerCode,
            'status'        => $success ? 1 : 0,
            'msg'           => mb_substr($msg, 0, 1000),
            'total'         => $total,
            'success'       => $successCount,
            'created_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    private function bumpRetry(int $jobId, bool $failed): void
    {
        Db::name('ext_sync_job')->where('id', $jobId)->update([
            'retry' => $failed ? Db::raw('retry + 1') : 0,
        ]);
    }
}
