<?php

declare(strict_types=1);

namespace app\common\job\Seo;

use app\common\service\seo\SeoPushService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 批量推送的逐页接力。
 *
 * 载荷 `{batch: <SeoPushBatchRequest，page 已是下一页、all_pages=true>, admin_id: ?int}`。
 * 本页仍走 `SeoPushService::registerBatch()`：单页事务、按当日配额截断；满页时由它再投下一页，
 * 所以一页一个 job，不在一个 job 里循环全部页。
 *
 * 失败（含参数在接力途中变得不合法，例如站点主域被改成不可用）只记日志、删掉 job，不重试——
 * 重试只会对着同一个不可用状态反复失败；已登记的页不受影响，站长修好后重新发起即可。
 */
final class BatchPageJob
{
    public function __construct(private readonly SeoPushService $seoPushService)
    {
    }

    /**
     * @param array{batch: array<string, mixed>, admin_id?: int|null} $data
     */
    public function fire(Job $job, array $data): void
    {
        $batch = $data['batch'];
        try {
            $this->seoPushService->registerBatch($batch, isset($data['admin_id']) ? (int) $data['admin_id'] : null);
        } catch (Throwable $e) {
            Log::record(sprintf(
                'seo.push batch page 接力失败 module=%s page=%s：%s',
                (string) ($batch['module'] ?? ''),
                (string) ($batch['page'] ?? ''),
                $e->getMessage(),
            ), 'error');
        }
        $job->delete();
    }
}
