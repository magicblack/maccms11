<?php

declare(strict_types=1);

namespace app\common\job\Integrity;

use app\common\service\database\ClaimOutcome;
use app\common\service\security\IntegrityManifestService;
use app\common\service\security\IntegrityScanService;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 文件完整性异步比对（队列 `integrity.scan`，阶段 18「安全巡检」计划
 * 任务包 18K-A「A3 文件完整性」）：读对象存储清单 + 本地重新遍历算
 * sha256，分三类（`modified`/`missing`/`extra`）落库。
 *
 * **崩溃恢复**：只读比对，重来一遍不会产生副作用，`RecoveredFromCrash`
 * 与 `ClaimedFresh` 走同一条执行路径（同 12D `BackupJob` 的"安全重来
 * 一遍"，不同 `RestoreJob` 的"绝不自动重跑"）——见
 * `IntegrityScanService` 类文档。
 *
 * **清单在任务登记之后被删除/替换的边界情形**：`trigger()` 只在登记时
 * 检查过一次清单存在，出队执行时清单理论上可能已被下一次
 * `integrity:manifest` 覆盖（清单只保留最新一份，见
 * `IntegrityManifestService::generate()`）——这不是竞态漏洞：`load()`
 * 读到的就是"当前这一份"，`complete()` 会把这份清单自己的
 * `generated_at`/`include_vendor` 落进任务行，比对结果对应的是哪一份
 * 清单永远可追溯，不存在读到一半、前后不一致的清单内容（对象存储单个
 * key 的一次 `read()` 是原子的）。若清单在登记之后被整个删除（理论上
 * 需要一次没有配套的手工对象存储操作，本仓库没有暴露删除清单的入口），
 * `load()` 返回 `null`，按失败处理，不会静默产出一份"全部 extra"的
 * 误导结果。
 *
 * **对象存储在任务已排队、执行期间才变得不可达（阶段 18Q 缺陷修复第
 * 3 条）**：`manifestService->load()` 这时会抛
 * {@see \app\common\service\security\IntegrityStorageUnreachableException}
 * （`RuntimeException` 的子类），被下方的 `catch (Throwable $e)` 原样
 * 接住——标记任务 `failed` 并记录 `$e->getMessage()`（固定的中文描述，
 * 不含对象存储内部路径/凭据），`$job->delete()`，**不重新抛出、不触发
 * 队列重试**。这条 catch 分支在本次修复前就已经这样写，之前缺的只是
 * 一条专门验证这个路径的测试，不是这里的逻辑。
 */
final class ScanJob
{
    public function __construct(
        private readonly IntegrityScanService $scanService,
        private readonly IntegrityManifestService $manifestService,
    ) {
    }

    /**
     * @param array{scan_id: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        $scanId = (int) $data['scan_id'];

        $claim = $this->scanService->claim($scanId);
        if ($claim === ClaimOutcome::AlreadyFinished) {
            $job->delete();

            return;
        }

        if ($claim === ClaimOutcome::RecoveredFromCrash) {
            Log::record("integrity.scan scan_id={$scanId} 检测到上一次执行异常终止（worker 被杀/重启），安全重来一遍", 'warning');
            $this->scanService->restartAfterCrash($scanId);
        }

        try {
            $manifest = $this->manifestService->load();
            if ($manifest === null) {
                $this->scanService->markFailed($scanId, '清单不存在或已损坏，无法比对');
                $job->delete();

                return;
            }

            $localFiles = $this->manifestService->scanLocalFiles($manifest['include_vendor']);

            $this->scanService->complete(
                $scanId,
                $manifest['generated_at'],
                $manifest['include_vendor'],
                $manifest['files'],
                $localFiles,
            );

            $job->delete();
        } catch (Throwable $e) {
            Log::record("integrity.scan scan_id={$scanId} 执行失败：" . $e->getMessage(), 'error');
            $this->scanService->markFailed($scanId, $e->getMessage());
            $job->delete();
        }
    }
}
