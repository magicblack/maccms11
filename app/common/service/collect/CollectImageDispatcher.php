<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\job\Collect\ImageJob;
use think\facade\Queue;

/**
 * 入库后投递封面下载任务（队列 `collect.image`，{@see ImageJob}）：资源站采集（`IngestJob`）与站外入库
 * （`api.php/receive/*`、`/api/ingest/*`，）共用。照 v10 `Collect::*_data()` 的 `syncImages()`——资源站行的
 * `sync_pic_opt`（receive 没有资源站行，恒为 0 = 跟随全站 `collect.sync_pic_<类型>`）决定是否下载，见 {@see CollectImageSyncPolicy}。
 * 只处理 http(s) 外链；下载失败保留外链，由 `ImageJob` 记失败台账。
 */
final class CollectImageDispatcher
{
    public function __construct(private readonly CollectImageSyncPolicy $policy)
    {
    }

    /**
     * @return bool 是否投递了任务
     */
    public function dispatch(int $syncPicOpt, int $mid, int $id, string $picUrl): bool
    {
        if ($id <= 0 || !$this->policy->enabled($syncPicOpt, $mid)) {
            return false;
        }
        if (preg_match('#^https?://#i', $picUrl) !== 1) {
            return false;
        }

        Queue::push(ImageJob::class, ['mid' => $mid, 'id' => $id, 'field' => 'pic', 'url' => $picUrl], 'collect.image');

        return true;
    }

    /**
     * `CollectIngestService::ingestItem()` 的结果：只有新增或更新、且带了封面地址时才投递。
     *
     * @param array{outcome: string, id: ?int, mid: ?int, pic_url: ?string, message: ?string} $result
     */
    public function dispatchIngestResult(int $syncPicOpt, array $result): bool
    {
        if (!in_array($result['outcome'], [CollectIngestService::OUTCOME_INSERTED, CollectIngestService::OUTCOME_UPDATED], true)) {
            return false;
        }
        if ($result['pic_url'] === null || $result['id'] === null || $result['mid'] === null) {
            return false;
        }

        return $this->dispatch($syncPicOpt, $result['mid'], $result['id'], $result['pic_url']);
    }
}
