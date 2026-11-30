<?php

declare(strict_types=1);

namespace app\common\job\ContentQuality;

use app\common\service\ContentQualityService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 内容质量分批量重算任务（队列 `content_quality.rebuild`，阶段 16
 * 「AI 与数据分析」计划任务包 16E）：`php think quality:rebuild` 按
 * 游标分页把内容 id 切成不超过 `config.content_quality.rebuild_batch_size`
 * 条一批，逐批 `Queue::push()` 到这里，真正的重算在
 * `ContentQualityService::rebuildBatch()`。
 *
 * **不套用 8B `DataReplaceJob`/`RestoreJob` 那套「claim + 崩溃后拒绝
 * 自动重跑」状态机**：那一套是为不可幂等的破坏性状态迁移设计的（原值
 * 只能记一次，重跑会覆盖回溯依据）。本任务恰恰相反——
 * `rebuildBatch()` 是纯读当前内容行 + 当前权重配置算出分数再
 * `INSERT ... ON DUPLICATE KEY UPDATE` 覆盖写，同一批 id 被重复投递
 * 十次，结果与投递一次完全相同（`ContentQualityServiceTest` 有一条
 * 用例证明"同样输入跑两次分数相同"）。所以这里不需要条件更新守护
 * 状态迁移，只需要 8B 遗留 P2 教训的另外那一半：**`fire()` 顶层
 * `catch (Throwable)` 兜底**，任何未预料异常也必须让任务干净退出
 * （`delete()`），不能让 think-queue 的 worker 因未捕获异常反复原样
 * 重投——同 `app\common\job\Seo\PushJob` 的既定写法。
 *
 * @phpstan-type RebuildJobData array{mid: int, rids: array<int, int>}
 */
final class RebuildJob
{
    public function __construct(private readonly ContentQualityService $contentQualityService)
    {
    }

    /**
     * @param RebuildJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        try {
            $mid  = (int) $data['mid'];
            $rids = array_map('intval', $data['rids']);

            $this->contentQualityService->rebuildBatch($mid, $rids);
        } catch (Throwable $e) {
            Log::record('content_quality.rebuild 未预期异常：' . $e->getMessage(), 'error');
        } finally {
            $job->delete();
        }
    }
}
