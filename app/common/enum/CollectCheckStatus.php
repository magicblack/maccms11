<?php

declare(strict_types=1);

namespace app\common\enum;

/**
 * 资源站健康检测状态（阶段 18M「资源站健康检测」计划 §3.1）：`collect`
 * 表 `check_status` 列的取值只能来自本枚举，禁止在业务代码里裸写整数
 * 字面量 0/1/2。手动检测（`POST /admin/collects/{id}/test-connection`）
 * 与自动检测（`collect:health-check` 命令投递的 `collect.health_check`
 * 队列任务）共用 `CollectService::recordCheckResult()` 落库，均以本枚举
 * 作为唯一取值来源。
 */
enum CollectCheckStatus: int
{
    /** 从未检测过——`checked_at` 恒为 NULL，是迁移后所有历史资源站的初始状态。 */
    case Unknown = 0;
    /** 最近一次检测成功。 */
    case Ok = 1;
    /** 最近一次检测失败，具体归类见 `check_error`（`CollectCheckError`）。 */
    case Failed = 2;

    /**
     * @return array<int, int>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): int => $case->value, self::cases());
    }
}
