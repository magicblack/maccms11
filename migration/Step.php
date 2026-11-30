<?php

declare(strict_types=1);

namespace migration;

/**
 * 迁移步骤接口（计划「做法」一节「步骤接口」）。`precheck()` 只读，不写目标/源库；
 * `run()` 幂等写入目标库（主数据 `INSERT ... ON DUPLICATE KEY UPDATE`，保留 v10 自增 id）。
 */
interface Step
{
    public function name(): string;

    public function precheck(Report $report): void;

    public function run(Report $report): void;
}
