<?php

declare(strict_types=1);

namespace app\common\job\System;

use app\common\service\system\MigrationStatusService;
use think\queue\Job;

/**
 * 后台「执行数据库迁移」（队列 `system.migrate`，）。任务体在 {@see MigrationStatusService::execute()}；
 * 无论结果都 `delete()`，不交给队列重投（迁移不自动重试，见该类文档）。
 */
final class MigrateJob
{
    public function __construct(private readonly MigrationStatusService $service)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function fire(Job $job, array $data): void
    {
        try {
            $this->service->execute($job->attempts() === 1);
        } finally {
            $job->delete();
        }
    }
}
