<?php

declare(strict_types=1);

namespace app\common\job\Collect;

use app\common\enum\ImageSyncFailureReason;
use app\common\service\collect\CollectIngestService;
use app\common\service\collect\ImageSyncFailureRecorder;
use app\common\service\collect\RemoteImageFetcher;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 采集图片下载任务（队列 `collect.image`，阶段 8「采集与数据交换」计划 8B，
 * v11 取舍 6）：下载远程图片 → 校验真实类型 → 上传默认磁盘 → 条件更新
 * 内容表字段——仅当该字段当前值仍等于原始远程 URL 才写回，避免覆盖下载
 * 期间管理员手动改过的值（验收标准 6）。失败（含 SSRF 拦截、超限、非图片
 * 内容、网络错误）一律保留远程 URL，不写 v10 那种 `#err` 标记，也不影响
 * `collect_run` 的计数（图片是最佳努力的后台补充下载，不是入库主流程的
 * 一部分）。
 *
 * **阶段 18T 接入 `ImageSyncFailureRecorder`**：失败时 upsert 一行
 * `image_sync_failure`（供后台内容列表 `pic=sync_failed` 筛选），成功时
 * 清除该行——记录器与 `app\common\job\Image\LocalizeJob` 共用，内容字段
 * 本身仍不写任何标记（v11 有意不写 v10 的 `#err`，见
 *  §1.1/§5）。
 *
 * @phpstan-type ImageJobData array{mid: int, id: int, field: string, url: string}
 */
final class ImageJob
{
    private const TABLE_BY_MID = [
        CollectIngestService::MID_VOD   => 'vod',
        CollectIngestService::MID_ART   => 'art',
        CollectIngestService::MID_MANGA => 'manga',
        8                               => 'actor',
        9                               => 'role',
        11                              => 'website',
    ];

    public function __construct(
        private readonly RemoteImageFetcher $fetcher,
        private readonly ImageSyncFailureRecorder $recorder,
    ) {
    }

    /**
     * @param ImageJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        $mid   = (int) $data['mid'];
        $id    = (int) $data['id'];
        $field = (string) $data['field'];
        $url   = (string) $data['url'];

        $table = self::TABLE_BY_MID[$mid] ?? null;
        if ($table === null) {
            $job->delete();

            return;
        }

        try {
            $path = $this->fetcher->fetch($url, $mid);
        } catch (Throwable $e) {
            Log::record("collect.image mid={$mid} id={$id} 下载失败，保留远程 URL：" . $e->getMessage(), 'warning');
            $this->recorder->recordFailure($mid, $id, $field, $url, ImageSyncFailureReason::classify($e));
            $job->delete();

            return;
        }

        // 条件更新：字段当前值仍等于下发任务时的原始远程 URL 才写回，
        // 下载期间管理员已经手动改过字段的情况下不覆盖。
        Db::name($table)->where('id', $id)->where($field, $url)->update([$field => $path]);
        $this->recorder->clearFailure($mid, $id, $field);

        $job->delete();
    }
}
