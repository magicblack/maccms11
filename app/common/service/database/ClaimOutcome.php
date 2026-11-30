<?php

declare(strict_types=1);

namespace app\common\service\database;

/**
 * `BackupTaskService::claim()` 的裁决结果（阶段 12「后台管理全集」计划
 * 任务包 12D 独立审核返工）：队列重投时，任何 `$job->attempts()` 取值
 * 都必须先经过这道裁决，不能只在首次投递时检查状态。
 *
 * 部署是单个 worker 进程串行消费（`deploy/docker-compose.yml` 未配置
 * 多副本），`retry_after` 触发的重投前提是**上一个 worker 进程已经终止**
 * （容器重启/重新部署、内存超限被杀、宿主 OOM）——不存在"上一个执行体
 * 还活着、两边真并发"的情形，所以不需要心跳/租约机制去区分"活着"与
 * "已死"：只要重投时状态还是 `running`，就一定意味着上一次执行异常
 * 终止了。
 */
enum ClaimOutcome
{
    /** 任务原本是 queued，本次投递成功把它转成 running，可以正常执行。 */
    case ClaimedFresh;

    /**
     * 任务已经是 running——上一次执行没有正常结束（worker 被杀/重启，
     * 既没有 `delete()` 也没有 `release()`），本次是 `retry_after` 到期后
     * 的重新投递。`BackupJob`/`RestoreJob` 对这个结果的处理**不同**：
     * 备份可以安全重来一遍（幂等的确定性覆盖写）；还原绝不能自动重跑
     * （半途终止的还原可能已经改动了数据，盲目重跑会抹掉终止后产生的
     * 新数据），必须直接判失败，交给人工确认数据库状态后重新发起。
     */
    case RecoveredFromCrash;

    /** 任务已经是 done/failed，或任务行已经不存在，无需再处理。 */
    case AlreadyFinished;
}
