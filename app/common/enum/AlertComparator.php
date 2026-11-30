<?php

declare(strict_types=1);

namespace app\common\enum;

/**
 * 告警规则的比较符白名单枚举（阶段 17「监控与安全」计划任务包 17C，
 * 计划原文：「阈值与比较符必须是白名单枚举，不接受表达式——表达式等于在
 * 后台开了一个求值器」）。四选一，`AlertRuleService` 建/改规则时按本枚举
 * 的 `values()` 校验，未登记的值一律 422。
 */
enum AlertComparator: string
{
    case Gt  = 'gt';
    case Gte = 'gte';
    case Lt  = 'lt';
    case Lte = 'lte';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * 观测值是否满足本比较符与阈值构成的条件（v10 `AlertEngine::compare()`，`AlertEngine.php:160-174`）。
     */
    public function satisfiedBy(float $value, float $threshold): bool
    {
        return match ($this) {
            self::Gt  => $value > $threshold,
            self::Gte => $value >= $threshold,
            self::Lt  => $value < $threshold,
            self::Lte => $value <= $threshold,
        };
    }
}
