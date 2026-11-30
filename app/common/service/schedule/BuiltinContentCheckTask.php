<?php

declare(strict_types=1);

namespace app\common\service\schedule;

/**
 * 内置停用的资源检测定时任务。
 *
 * v10 首次运行定时任务时把 `content_check` 登记进 `timming.php`：停用、间隔 300 秒、参数 `auto_disable=0`
 * （只检测记日志，不自动下架），站长在后台定时任务列表里直接看得到、点启用即可。v11 没有「首跑登记」，
 * 改由迁移 `20261103169301_seed_builtin_content_check_task` 播种同样一行。
 *
 * 两处复用同一份定义：
 *   - 迁移播种 {@see self::row()}；
 *   - v10 数据迁移 `migration\step\CustomScheduleTaskStep` 用 {@see self::isPristine()} 认出这一行：
 *     站长没动过时视为出厂数据，不触发「目标表已有数据」护栏，由 v10 `timming.php` 里同名的 `content_check`
 *     按名称覆盖（v10 站点首跑后一定有这一项，迁入后状态、参数与 v10 一致）。站长改过（启用、改参数）就是
 *     站长数据，照常受护栏保护。
 */
final class BuiltinContentCheckTask
{
    public const NAME = 'content_check';

    /** v10 `Timming.php` `ensureBuiltinTasks()` 的 `des`，原文照搬（v10 定时任务描述只有这一种语言）。 */
    public const DESCRIPTION = '内容资源可用性检测（播放地址/漫画章节/封面）';

    public const INTERVAL_SEC = 300;

    /** @var array<string, int> */
    public const PARAM = ['auto_disable' => 0];

    /**
     * @return array<string, mixed> `custom_schedule_task` 的一行（不含自增 id）
     */
    public static function row(string $now): array
    {
        return [
            'name'          => self::NAME,
            'description'   => self::DESCRIPTION,
            'action_type'   => 'content_check',
            'param'         => json_encode(self::PARAM),
            'schedule_type' => 'interval',
            'interval_sec'  => self::INTERVAL_SEC,
            'weeks'         => null,
            'hours'         => null,
            'status'        => 0,
            'last_run_at'   => null,
            'last_status'   => null,
            'last_error'    => null,
            'next_run_at'   => $now,
            'created_by'    => 0,
            'created_at'    => $now,
            'updated_at'    => $now,
        ];
    }

    /**
     * 是否仍是播种时的样子（站长没有启用、改参数、改周期，也从没执行过）。
     *
     * @param array<string, mixed> $row `custom_schedule_task` 的一行
     */
    public static function isPristine(array $row): bool
    {
        $param = is_string($row['param'] ?? null) ? json_decode($row['param'], true) : ($row['param'] ?? null);

        return ($row['name'] ?? null)            === self::NAME
            && ($row['description'] ?? null)     === self::DESCRIPTION
            && ($row['action_type'] ?? null)     === 'content_check'
            && $param                            === self::PARAM
            && ($row['schedule_type'] ?? null)   === 'interval'
            && (int) ($row['interval_sec'] ?? 0) === self::INTERVAL_SEC
            && ($row['weeks'] ?? null)           === null
            && ($row['hours'] ?? null)           === null
            && (int) ($row['status'] ?? 1)       === 0
            && ($row['last_run_at'] ?? null)     === null
            && (int) ($row['created_by'] ?? -1)  === 0;
    }
}
