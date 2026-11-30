<?php

declare(strict_types=1);

namespace app\common\service\contentbatch;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Content\BatchJob;
use app\common\service\ArtService;
use app\common\service\MangaService;
use app\common\service\VodService;
use app\common\service\WebsiteService;
use think\facade\Db;
use think\facade\Queue;

/**
 * 内容按筛选批量的后台任务。
 *
 * - {@see submit()}：同步校验（非法请求照旧 422、不建任务），登记 `content_batch_task` 并投递队列 `content.batch`；
 *   `dry_run: true` 只返回命中数（前端彻底删除二次确认用）。
 * - {@see runSlice()}：队列执行体，一次处理 {@see SLICE_CHUNKS} 块，每块提交后推进 `cursor_id`；没处理完返回 `false` 由 Job 重投。
 *
 * 已知限制：某块已提交、`cursor_id` 尚未写入时 worker 被杀，重投后这一块会再执行一次。`set`/回收/删除/改播放来源重复执行结果不变；
 * `replace` 只有「替换值里包含查找值」时会叠加替换一次。
 */
final class ContentBatchTaskService
{
    public const QUEUE_NAME = 'content.batch';

    /** 每次投递处理的块数（每块 1000 行，见各服务 BATCH_CHUNK_SIZE）。 */
    public const SLICE_CHUNKS = 5;

    public const STATUS_QUEUED  = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_DONE    = 2;
    public const STATUS_FAILED  = 3;

    private const STATUS_TEXT = [0 => 'queued', 1 => 'running', 2 => 'done', 3 => 'failed'];

    private const SERVICES = [
        'vod'     => VodService::class,
        'art'     => ArtService::class,
        'manga'   => MangaService::class,
        'website' => WebsiteService::class,
    ];

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function submit(string $resource, array $data, ?int $adminId): array
    {
        $dryRun = false;
        if (array_key_exists('dry_run', $data)) {
            if (!is_bool($data['dry_run'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $dryRun = $data['dry_run'];
            unset($data['dry_run']);
        }

        $matched = $this->service($resource)->prepareFilterBatch($data);
        if ($dryRun) {
            return ['matched' => $matched];
        }

        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name('content_batch_task')->insertGetId([
            'resource'   => $resource,
            'status'     => self::STATUS_QUEUED,
            'request'    => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'matched'    => $matched,
            'created_by' => $adminId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Queue::push(BatchJob::class, ['task_id' => $id], self::QUEUE_NAME);

        return $this->detail($resource, $id);
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(string $resource, int $id): array
    {
        $row = Db::name('content_batch_task')->where('id', $id)->where('resource', $resource)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->format($row);
    }

    /**
     * 执行一片；返回 `true` 表示任务已结束（done/failed/不存在），`false` 表示还要继续投递。
     */
    public function runSlice(int $id): bool
    {
        $row = Db::name('content_batch_task')->where('id', $id)->find();
        if ($row === null || in_array((int) $row['status'], [self::STATUS_DONE, self::STATUS_FAILED], true)) {
            return true;
        }

        $data = json_decode((string) $row['request'], true);
        if (!is_array($data)) {
            $this->markFailed($id, 'request 无法解析');

            return true;
        }
        if ((int) $row['status'] === self::STATUS_QUEUED) {
            Db::name('content_batch_task')->where('id', $id)->update(['status' => self::STATUS_RUNNING, 'updated_at' => date('Y-m-d H:i:s')]);
        }

        $service = $this->service((string) $row['resource']);
        $cursor  = (int) $row['cursor_id'];
        for ($i = 0; $i < self::SLICE_CHUNKS; ++$i) {
            $slice  = $service->runFilterBatchSlice($data, $cursor, 1);
            $cursor = $slice['cursor'];
            Db::name('content_batch_task')->where('id', $id)->update([
                'cursor_id'  => $cursor,
                'processed'  => Db::raw('processed + ' . $slice['processed']),
                'updated'    => Db::raw('updated + ' . $slice['updated']),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            if ($slice['done']) {
                $now = date('Y-m-d H:i:s');
                Db::name('content_batch_task')->where('id', $id)->update(['status' => self::STATUS_DONE, 'finished_at' => $now, 'updated_at' => $now]);

                return true;
            }
        }

        return false;
    }

    public function markFailed(int $id, string $message): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('content_batch_task')->where('id', $id)->update([
            'status' => self::STATUS_FAILED, 'error_message' => mb_substr($message, 0, 500), 'finished_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function requeue(int $id): void
    {
        Queue::push(BatchJob::class, ['task_id' => $id], self::QUEUE_NAME);
    }

    private function service(string $resource): FilterBatchable
    {
        $class = self::SERVICES[$resource] ?? null;
        if ($class === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        /** @var FilterBatchable $service */
        $service = app($class);

        return $service;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        $matched   = (int) $row['matched'];
        $processed = (int) $row['processed'];
        $updated   = (int) $row['updated'];

        return [
            'task_id'       => (int) $row['id'],
            'status'        => self::STATUS_TEXT[(int) $row['status']] ?? 'failed',
            'matched'       => $matched,
            'processed'     => $processed,
            'updated'       => $updated,
            'skipped'       => max(0, $processed - $updated),
            'error_message' => $row['error_message'] === null ? null : (string) $row['error_message'],
            'created_at'    => (string) $row['created_at'],
            'finished_at'   => $row['finished_at'] === null ? null : (string) $row['finished_at'],
        ];
    }
}
