<?php

declare(strict_types=1);

namespace app\common\service\schedule;

use InvalidArgumentException;
use RuntimeException;

/**
 * `custom_schedule_task.next_run_at` 的纯函数计算（阶段 19「自定义定时
 * 任务」设计文档第 4 节）。不做任何 I/O，供单测直接注入固定时刻验证。
 *
 * 两种 `schedule_type`：
 * - `interval`：`next_run_at = $now + interval_sec`；带 `weeks`时若该时刻的星期不在 `weeks` 内，
 *   顺延到之后第一个命中星期的 `00:00:00`——v10 `api/controller/Timming.php:58-59` 的判定是「星期命中且距上次
 *   ≥ interval」，同时满足两者的最早时刻就是这个。**只用于"认领之后
 *   算下一次"**——新建任务时的初始 `next_run_at` 是"立即到期"
 *   （`= 当前时间`，同 `ExtSyncJobService::persist()` 新建时的既定惯例），
 *   由 `CustomScheduleTaskService` 直接赋值，不经过本函数（本函数的
 *   `$now + interval_sec` 公式在创建时套用会得到"要等一整个周期才第一次
 *   执行"，与设计文档第 4 节"首次创建时基准时刻取立即到期"矛盾）。
 * - `weekly_hourly`：从 `$now` 起，按小时逐格向未来扫描（最多 168 格，
 *   覆盖一整周），返回第一个"星期数在 `weeks` 内、小时数在 `hours` 内"的
 *   整点（`HH:00:00`）。**扫描起点是 `$now` 所在小时的下一个整点，不含
 *   当前小时本身**——与 `ScheduleService::nextHourlyAt()`"候选时刻若
 *   `<= now` 则前移一个周期"同一思路：如果允许返回当前小时（哪怕它本身
 *   命中），认领发生后立刻用同一个 `$now`（此时仍在同一小时内）再次调用
 *   本函数会算出同一个已经过去的整点，`next_run_at<=now()` 恒成立，
 *   造成同一小时内被分发器反复认领的紧密循环，与 v10"同一自然小时内只
 *   执行一次"的既定语义矛盾。这也意味着：本函数用于计算**新建任务**的
 *   初始 `next_run_at` 时，即便创建时刻恰好落在一个命中窗口内，也不会
 *   立即到期，而是等到下一个命中的整点——这是设计文档第 4 节明确的
 *   "从当前时刻向未来找下一个命中时刻"算法在创建场景下的直接结果，是
 *   相对 v10"从未执行过就立即执行一次"的一处已知、文档化的简化（两种
 *   写法在"站长可持续观察到的调度节奏"上等价，差异只体现在"新建后的
 *   第一次"）。
 */
final class CustomScheduleNextRunCalculator
{
    /** 覆盖一整周（7 天 × 24 小时），保证 weeks/hours 任意合法组合都能在这个范围内命中。 */
    private const MAX_SCAN_HOURS = 168;

    /**
     * 入参刻意用宽泛的 `array<string, mixed>`（而不是精确的 array shape）：
     * 调用方既可能传规范化后的完整行（DB 查出来的 `custom_schedule_task`
     * 一整行，含本函数用不到的其它列），也可能传只挑出几个键的最小结构
     * （如 `CustomScheduleTaskService` 创建时），两种形状都要接受，用哪几
     * 个键完全由 `schedule_type` 决定。
     *
     * @param array<string, mixed> $task
     */
    public static function next(array $task, int $now): string
    {
        return match ($task['schedule_type']) {
            'interval'      => date('Y-m-d H:i:s', self::firstDueFrom($task['weeks'] ?? null, $now + (int) $task['interval_sec'])),
            'weekly_hourly' => self::nextWeeklyHourly((string) $task['weeks'], (string) $task['hours'], $now),
            default         => throw new InvalidArgumentException('未知的 schedule_type：' . (string) ($task['schedule_type'] ?? '')),
        };
    }

    /**
     * `interval` 型的星期过滤：`$ts` 当天的星期命中（或没有 `weeks`）时原样返回，否则返回之后第一个命中星期的
     * 当天零点。保存任务时用 `$ts = now` 算初始到期时刻（今天命中立即到期），认领后用 `$ts = now + interval_sec`。
     */
    public static function firstDueFrom(mixed $weeksCsv, int $ts): int
    {
        if (!is_string($weeksCsv) || $weeksCsv === '') {
            return $ts;
        }
        $weeks = array_map('intval', explode(',', $weeksCsv));
        if (in_array((int) date('w', $ts), $weeks, true)) {
            return $ts;
        }

        $midnight = (int) mktime(0, 0, 0, (int) date('n', $ts), (int) date('j', $ts), (int) date('Y', $ts));
        for ($day = 1; $day <= 7; ++$day) {
            $candidate = (int) mktime(0, 0, 0, (int) date('n', $midnight), (int) date('j', $midnight) + $day, (int) date('Y', $midnight));
            if (in_array((int) date('w', $candidate), $weeks, true)) {
                return $candidate;
            }
        }

        // weeks 已由 assertWeeksCsv() 保证非空且元素在 0-6，7 天内必然命中。
        throw new RuntimeException('无法在 7 天内找到匹配的星期，weeks 可能非法：' . $weeksCsv);
    }

    private static function nextWeeklyHourly(string $weeksCsv, string $hoursCsv, int $now): string
    {
        $weeks = array_map('intval', explode(',', $weeksCsv));
        $hours = array_map('intval', explode(',', $hoursCsv));

        $hourStart = (int) mktime(
            (int) date('G', $now),
            0,
            0,
            (int) date('n', $now),
            (int) date('j', $now),
            (int) date('Y', $now),
        );
        // 从下一个整点开始扫描（不含当前小时），理由见类文档。
        $candidateBase = $hourStart + 3600;

        for ($i = 0; $i < self::MAX_SCAN_HOURS; ++$i) {
            $ts = $candidateBase + $i * 3600;
            if (in_array((int) date('w', $ts), $weeks, true) && in_array((int) date('G', $ts), $hours, true)) {
                return date('Y-m-d H:i:00', $ts);
            }
        }

        // assertParam() 已保证 weeks/hours 均为非空的合法子集，理论上
        // 168 小时（覆盖一整周的全部星期×小时组合）内必然命中，到不了这里。
        throw new RuntimeException('无法在 168 小时内找到匹配的星期+小时组合，weeks/hours 可能为空');
    }
}
