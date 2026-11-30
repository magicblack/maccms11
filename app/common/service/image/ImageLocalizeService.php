<?php

declare(strict_types=1);

namespace app\common\service\image;

use app\common\enum\ErrorCode;
use app\common\enum\ImageSyncFailureReason;
use app\common\exception\ApiException;
use app\common\job\Image\LocalizeJob;
use app\common\service\collect\ImageSyncFailureRecorder;
use app\common\service\collect\RemoteImageFetcher;
use app\common\service\database\ClaimOutcome;
use app\common\util\Clock;
use RuntimeException;
use think\facade\Db;
use think\facade\Queue;
use Throwable;

/**
 * 图片本地化异步任务登记 + 状态机 + 分批执行（阶段 18T「图片本地化与
 * 附件台账工具」计划 §1.2，对应 v10 `Images::sync`）。写法照抄 18K-B
 * `MalwareScanService`/`MalwareCleanService`：登记任务行、投递队列
 * `image.localize`、只读查询、状态机的条件更新，`ClaimOutcome` 复用
 * 12D 的枚举；本类同时也是真正分批执行的地方（供
 * {@see \app\common\job\Image\LocalizeJob} 调用），与
 * `MalwareScanService::runScan()` 把扫描逻辑放在同一个类而不是 Job 里
 * 是同一个理由：Job 只负责状态机三态裁决与异常兜底，业务逻辑不进
 * Controller/Job（规范第九章）。
 *
 * **同一时间只允许一个本地化任务运行**（照 18K-B `malware_scan` 的
 * 单飞写法）：`trigger()` 发现已有 `queued`/`running` 的任务时拒绝 422
 * `image_localize_already_running`。
 *
 * **崩溃恢复语义同 `MalwareScanService`（安全重来一遍），不同
 * `MalwareCleanService`（绝不自动重跑）**：本地化的每一步写回都是
 * "仅当字段仍等于原远程 URL 才写"的条件更新（同 `ImageJob`），且失败/
 * 成功的记录（`ImageSyncFailureRecorder`）本身是幂等 upsert/delete，
 * 重新跑一遍不会产生"覆盖了崩溃之后才发生的改动"这类风险，因此
 * `LocalizeJob` 对 `ClaimOutcome::RecoveredFromCrash` 与 `ClaimedFresh`
 * 走同一条执行路径——已经处理过的部分会被重新处理一次（例如已本地化的
 * 字段这次因为不再等于原远程 URL 而被跳过、计为"未成功"，不会覆盖成
 * 别的值，也不会重复下载），代价是进度计数可能因为重跑而与"实际处理
 * 的记录数"不完全一致，可接受（同 18K-A `ScanJob`）。
 */
final class ImageLocalizeService
{
    public const STATUS_QUEUED  = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_DONE    = 2;
    public const STATUS_FAILED  = 3;

    private const TABLE = 'image_localize_task';

    /** 分批执行的块大小，与 18K-B `MalwareCleanService::CHUNK_SIZE` 同一数量级。 */
    private const CHUNK_SIZE = 500;

    /** 单条正文允许处理的远程图片数上限（计划文档 §1.2），超出部分跳过并计数。 */
    private const MAX_CONTENT_IMAGES = 50;

    public function __construct(
        private readonly RemoteImageFetcher $fetcher,
        private readonly ImageSyncFailureRecorder $recorder,
        private readonly Clock $clock,
    ) {
    }

    /**
     * 登记一次本地化任务并投递队列 `image.localize`。`mid` 必须落在
     * v10 模块清单（`ImageFieldScope::LOCALIZE_TABLES`）内，否则 422
     * `validation_failed`（复用形状校验同一个错误码，不新增）。
     *
     * @return array<string, mixed>
     */
    public function trigger(int $mid, string $field, string $scope, ?string $date, string $mode, ?int $requestedBy): array
    {
        if (!ImageFieldScope::isLocalizeSupported($mid)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $running = Db::name(self::TABLE)->whereIn('status', [self::STATUS_QUEUED, self::STATUS_RUNNING])->count();
        if ($running > 0) {
            throw new ApiException(ErrorCode::ImageLocalizeAlreadyRunning);
        }

        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name(self::TABLE)->insertGetId([
            'status'       => self::STATUS_QUEUED,
            'mid'          => $mid,
            'field'        => $field,
            'scope'        => $scope,
            'scope_date'   => $date,
            'mode'         => $mode,
            'requested_by' => $requestedBy,
            'created_at'   => $now,
        ]);

        Queue::push(LocalizeJob::class, ['task_id' => $id], 'image.localize');

        return $this->detail($id);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name(self::TABLE);
        $total = (clone $query)->count();
        $rows  = $query->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(fn (array $row): array => $this->format($row), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        return $this->format($this->findRaw($id));
    }

    public function claim(int $id): ClaimOutcome
    {
        $now = date('Y-m-d H:i:s');

        $affected = Db::name(self::TABLE)
            ->where('id', $id)
            ->where('status', self::STATUS_QUEUED)
            ->update(['status' => self::STATUS_RUNNING, 'started_at' => $now]);
        if ($affected > 0) {
            return ClaimOutcome::ClaimedFresh;
        }

        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if ($row === null || (int) $row['status'] !== self::STATUS_RUNNING) {
            return ClaimOutcome::AlreadyFinished;
        }

        return ClaimOutcome::RecoveredFromCrash;
    }

    public function restartAfterCrash(int $id): void
    {
        Db::name(self::TABLE)->where('id', $id)->where('status', self::STATUS_RUNNING)
            ->update(['started_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * 真正的分批执行：按候选记录 id 升序分块，每块提交后立即累加写回
     * `processed`/`succeeded`/`failed`/`skipped_images`——中途失败时这些
     * 数字反映"已经真正落地"的部分（同 18K-B `MalwareCleanService::
     * execute()`）。
     */
    public function execute(int $id): void
    {
        $task  = $this->findRaw($id);
        $table = ImageFieldScope::tableForMid((int) $task['mid']);
        if ($table === null) {
            throw new RuntimeException('image_localize_task.mid 不在 ImageFieldScope 白名单内：' . $task['mid']);
        }

        $field = (string) $task['field'];
        $ids   = $this->collectCandidateIds($table, (int) $task['mid'], $field, (string) $task['scope'], $task['scope_date'] !== null ? (string) $task['scope_date'] : null, (string) $task['mode']);

        Db::name(self::TABLE)->where('id', $id)->update(['total' => count($ids)]);

        $processed     = 0;
        $succeeded     = 0;
        $failed        = 0;
        $skippedImages = 0;

        foreach (array_chunk($ids, self::CHUNK_SIZE) as $chunk) {
            /** @var list<array<string, mixed>> $rows */
            $rows = Db::name($table)->field(['id', $field])->whereIn('id', $chunk)->select()->toArray();

            foreach ($rows as $row) {
                $rid = (int) $row['id'];

                if ($field === 'pic') {
                    $ok = $this->processPicRow($table, (int) $task['mid'], $rid, (string) $row['pic']);
                } else {
                    ['succeeded' => $ok, 'skipped_images' => $skipped] = $this->processContentRow($table, (int) $task['mid'], $rid, (string) $row['content']);
                    $skippedImages += $skipped;
                }

                ++$processed;
                if ($ok) {
                    ++$succeeded;
                } else {
                    ++$failed;
                }
            }

            Db::name(self::TABLE)->where('id', $id)->update([
                'processed'      => $processed,
                'succeeded'      => $succeeded,
                'failed'         => $failed,
                'skipped_images' => $skippedImages,
            ]);
        }
    }

    /**
     * @return list<int>
     */
    private function collectCandidateIds(string $table, int $mid, string $field, string $scope, ?string $date, string $mode): array
    {
        $query = Db::name($table);

        if ($field === 'pic') {
            $query->whereRaw("(pic LIKE 'http://%' OR pic LIKE 'https://%')");
        } else {
            $query->whereRaw("content LIKE '%<img%' AND (content LIKE '%http://%' OR content LIKE '%https://%')");
        }

        if ($scope === 'date' && $date !== null) {
            $query->whereRaw('DATE(updated_at) = ?', [$date]);
        }

        $failureTable = 'image_sync_failure';
        if ($mode === 'skip_failed') {
            $query->whereRaw(
                "NOT EXISTS (SELECT 1 FROM `{$failureTable}` f WHERE f.mid = ? AND f.rid = `{$table}`.id AND f.field = ?)",
                [$mid, $field],
            );
        } elseif ($mode === 'skip_today_failed') {
            // v10 opt=2（Images.php:111）：只跳过「今天」失败的，更早的失败与没有失败记录的照常处理。今天按执行时刻算（v10 每页请求时取 date()）。
            $query->whereRaw(
                "NOT EXISTS (SELECT 1 FROM `{$failureTable}` f WHERE f.mid = ? AND f.rid = `{$table}`.id AND f.field = ? AND DATE(f.failed_at) = ?)",
                [$mid, $field, date('Y-m-d', (int) $this->clock->now())],
            );
        } elseif ($mode === 'retry_failed') {
            $query->whereRaw(
                "EXISTS (SELECT 1 FROM `{$failureTable}` f WHERE f.mid = ? AND f.rid = `{$table}`.id AND f.field = ?)",
                [$mid, $field],
            );
        }

        return array_values(array_map(static fn (array $row): int => (int) $row['id'], $query->field(['id'])->order('id', 'asc')->select()->toArray()));
    }

    /**
     * `field=pic`：条件写回同 `ImageJob`——仅当当前值仍等于原远程地址
     * 才写。下载失败写入失败记录；成功（无论是否真的写回）清除失败记录，
     * 因为下载本身已经成功，字段没写回只是并发编辑导致的正常避让，不是
     * 图片同步失败。
     */
    private function processPicRow(string $table, int $mid, int $rid, string $currentUrl): bool
    {
        if (!preg_match('#^https?://#i', $currentUrl)) {
            return true;
        }

        try {
            $path = $this->fetcher->fetch($currentUrl, $mid);
        } catch (Throwable $e) {
            $this->recorder->recordFailure($mid, $rid, 'pic', $currentUrl, ImageSyncFailureReason::classify($e));

            return false;
        }

        $affected = Db::name($table)->where('id', $rid)->where('pic', $currentUrl)->update(['pic' => $path]);
        $this->recorder->clearFailure($mid, $rid, 'pic');

        return $affected > 0;
    }

    /**
     * `field=content`：找出正文里全部 `<img src="http(s)://...">` 远程
     * 地址（上限 {@see MAX_CONTENT_IMAGES}，超出部分跳过并计数），逐个
     * 下载，全部处理完后一次性条件写回；写回前正文已被改动则放弃写回，
     * 计为失败（不写入 `image_sync_failure`——这不是下载失败，是并发
     * 编辑）。同一行同时命中多个远程图片时，`image_sync_failure` 的
     * 唯一键 `(mid, rid, field)` 只能记一条，取最后一个失败的地址。
     *
     * @return array{succeeded: bool, skipped_images: int}
     */
    private function processContentRow(string $table, int $mid, int $rid, string $content): array
    {
        preg_match_all('/<img\b[^>]*\bsrc=["\'](https?:\/\/[^"\']+)["\']/i', $content, $matches);
        /** @var list<string> $urls */
        $urls = array_values(array_unique($matches[1]));

        $skippedImages = 0;
        if (count($urls) > self::MAX_CONTENT_IMAGES) {
            $skippedImages = count($urls) - self::MAX_CONTENT_IMAGES;
            $urls          = array_slice($urls, 0, self::MAX_CONTENT_IMAGES);
        }

        if ($urls === []) {
            return ['succeeded' => true, 'skipped_images' => $skippedImages];
        }

        $newContent   = $content;
        $anyFailed    = false;
        $failedUrl    = null;
        $failedReason = null;

        foreach ($urls as $url) {
            try {
                $path       = $this->fetcher->fetch($url, $mid);
                $newContent = str_replace($url, $path, $newContent);
            } catch (Throwable $e) {
                $anyFailed    = true;
                $failedUrl    = $url;
                $failedReason = ImageSyncFailureReason::classify($e);
            }
        }

        if ($anyFailed && $failedUrl !== null && $failedReason !== null) {
            $this->recorder->recordFailure($mid, $rid, 'content', $failedUrl, $failedReason);
        } else {
            $this->recorder->clearFailure($mid, $rid, 'content');
        }

        if ($newContent !== $content) {
            $affected = Db::name($table)->where('id', $rid)->where('content', $content)->update(['content' => $newContent]);
            if ($affected === 0) {
                // 写回前正文已被改动：放弃写回，计为失败（不是下载失败，
                // 不写 image_sync_failure，见方法文档）。
                return ['succeeded' => false, 'skipped_images' => $skippedImages];
            }
        }

        return ['succeeded' => !$anyFailed, 'skipped_images' => $skippedImages];
    }

    public function markDone(int $id): void
    {
        Db::name(self::TABLE)->where('id', $id)->where('status', self::STATUS_RUNNING)->update([
            'status'      => self::STATUS_DONE,
            'finished_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function markFailed(int $id, string $message): void
    {
        Db::name(self::TABLE)
            ->where('id', $id)
            ->whereIn('status', [self::STATUS_QUEUED, self::STATUS_RUNNING])
            ->update([
                'error_message' => $message,
                'status'        => self::STATUS_FAILED,
                'finished_at'   => date('Y-m-d H:i:s'),
            ]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        $status = match ((int) $row['status']) {
            self::STATUS_QUEUED  => 'queued',
            self::STATUS_RUNNING => 'running',
            self::STATUS_DONE    => 'done',
            self::STATUS_FAILED  => 'failed',
            default              => 'unknown',
        };

        return [
            'id'             => (int) $row['id'],
            'status'         => $status,
            'mid'            => (int) $row['mid'],
            'field'          => (string) $row['field'],
            'scope'          => (string) $row['scope'],
            'date'           => $row['scope_date'],
            'mode'           => (string) $row['mode'],
            'total'          => $row['total']          !== null ? (int) $row['total'] : null,
            'processed'      => $row['processed']      !== null ? (int) $row['processed'] : null,
            'succeeded'      => $row['succeeded']      !== null ? (int) $row['succeeded'] : null,
            'failed'         => $row['failed']         !== null ? (int) $row['failed'] : null,
            'skipped_images' => $row['skipped_images'] !== null ? (int) $row['skipped_images'] : null,
            'error_message'  => $row['error_message'],
            'created_at'     => $row['created_at'],
            'started_at'     => $row['started_at'],
            'finished_at'    => $row['finished_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function findRaw(int $id): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }
}
