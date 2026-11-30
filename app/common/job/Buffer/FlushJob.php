<?php

declare(strict_types=1);

namespace app\common\job\Buffer;

use app\common\buffer\BufferFlushService;
use think\db\exception\DuplicateException;
use think\facade\Log;
use think\queue\Job;

/**
 * 提前刷写队列任务（队列名 `buffer.flush`，2026-09-11 计划「阶段 2D」2D1
 * 「组件」）：`CounterBuffer::incr()` 在积压达到阈值时投递本任务。
 *
 * 未登记的 `name` 由 `BufferFlushService::flush()`（经 `BufferRegistry`）
 * 直接抛异常，不做动态拼接；异常向上抛给 think-queue 的 Worker，按队列失败
 * 任务的既定流程处理（重试/记入失败任务表），不在这里额外吞掉。
 *
 * 独立审核第一轮 P1-1 点 3：`flush()` 内部已经会捕获「被并发接管」的唯一键
 * 冲突信号并优雅返回（`aborted=true`——记 warning 即可，任务照常删除，
 * 不需要重试，因为接管方已经在处理同一批数据）；这里额外兜底捕获
 * `DuplicateException`（纵深防御），同样只记 warning、正常删除任务，不让
 * 这类信号被队列当成"任务失败"处理。
 *
 * @phpstan-type FlushJobData array{name: string}
 */
final class FlushJob
{
    public function __construct(private readonly BufferFlushService $flushService)
    {
    }

    /**
     * @param FlushJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        $name = (string) $data['name'];

        try {
            $result = $this->flushService->flush($name);
        } catch (DuplicateException $e) {
            Log::record("buffer.flush 队列任务 name={$name} 捕获到唯一键冲突（被并发接管），安全跳过：" . $e->getMessage(), 'warning');
            $job->delete();

            return;
        }

        if ($result['aborted']) {
            Log::record("buffer.flush 队列任务 name={$name} 中途安全中止（锁被并发接管）", 'warning');
        }

        $job->delete();
    }
}
