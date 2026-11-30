<?php

declare(strict_types=1);

namespace app\common\service\template;

/**
 * `ThemeGate` 单次检查的结果（阶段 19「模板/主题管理」计划任务包 TPL-1）。
 * `$errors` 原样透传给 API 响应的 `message`（沿用 v10 `ThemeGen` 控制器
 * "原样回显每条错误"的原则，不是笼统的"保存失败"）。
 */
final class ThemeGateResult
{
    /**
     * @param array<int, string> $errors
     */
    private function __construct(public readonly bool $passed, public readonly array $errors)
    {
    }

    public static function ok(): self
    {
        return new self(true, []);
    }

    /**
     * @param array<int, string> $errors
     */
    public static function fail(array $errors): self
    {
        return new self(false, $errors);
    }
}
