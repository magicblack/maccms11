<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * v10 `application/api/validate/<Controller>.php`（ThinkPHP 5.0 `think\Validate`）
 * 在 `PublicApi` 家族里用到的规则子集的等价重实现（阶段 19L「v10 旧入口兼容」
 * 计划批次五，设计文档第 16 节）。只覆盖 G1 十一个控制器校验类实际出现的五种
 * 规则：`require`/`number`/`between`/`max`/`in`；批次七 G3 `Cash` 校验类另用到
 * `float`（`filter_var($value, FILTER_VALIDATE_FLOAT)`）与 `gt`（数值参数，`$value > $rule`）；`Order` 校验类另用 `egt`（`$value >= $rule`）。
 *
 * 语义逐条照抄v10 源码 `thinkphp/library/think/Validate.php`：
 *
 * 1. **遍历顺序是规则定义顺序**（`check()` 外层 `foreach ($rules ...)`），
 *    不是场景列表顺序；场景只决定"哪些字段参与"。场景名在类里没有定义、或
 *    定义成空数组时 `getScene()` 返回空，`!empty($scene)` 为假，**全部规则
 *    都参与校验**——调用方传 `null` 表达这种情况。
 * 2. **非 require 规则只在值非 null 且非空串时才执行**（`checkItem()`：
 *    `0 === strpos($info,'require') || (!is_null($value) && '' !== $value)`）。
 * 3. 一个字段多条规则按 `|` 顺序逐条判定，第一条失败即返回；`batch=false`，
 *    第一个失败字段即整体失败。
 * 4. `number` 是 `is_numeric()`；`between` 是 `$value >= $min && $value <= $max`
 *    （PHP 松散比较）；`max` 是 `mb_strlen((string)$value) <= $rule`（数组取
 *    `count()`）；`in` 是 `in_array($value, explode(',', $rule))`（松散比较）；
 *    `require` 是 `!empty($value) || '0' == $value`。
 * 5. 错误文案：自定义 `$message`（`字段.规则` 优先，其次整字段）→ 否则取
 *    `$typeMsg` 英文模板经 `thinkphp/lang/zh-cn.php` 翻译后替换
 *    `:attribute`/`:rule`/`:1`/`:2`（v10 `default_lang=zh-cn`）。
 *
 * 规则串里的 `between:0,PHP_INT_MAX` 由调用方直接写成字面量上限值（与 v10
 * 源码拼接 `PHP_INT_MAX` 的结果逐字节相同，文案里原样出现
 * `9223372036854775807`）。
 */
final class LegacyTp5Validator
{
    /** `thinkphp/lang/zh-cn.php` 对 `$typeMsg` 五个模板的译文。 */
    private const TYPE_MSG = [
        'require' => ':attribute不能为空',
        'number'  => ':attribute必须是数字',
        'between' => ':attribute只能在 :1 - :2 之间',
        'max'     => ':attribute长度不能超过 :rule',
        'in'      => ':attribute必须在 :rule 范围内',
        'float'   => ':attribute必须是浮点数',
        'gt'      => ':attribute必须大于 :rule',
        'egt'     => ':attribute必须大于等于 :rule',
    ];

    /**
     * @param array<string, string>      $rules    字段 => 规则串（保持 v10 定义顺序）
     * @param array<int, string>|null    $scene    参与校验的字段；`null`=全部规则参与
     * @param array<string, mixed>       $data     请求参数（v10 `$request->param()`）
     * @param array<string, string>      $messages v10 校验类的 `$message`
     *
     * @return string|null 通过返回 `null`，失败返回 v10 `getError()` 文案
     */
    public static function check(array $rules, ?array $scene, array $data, array $messages = []): ?string
    {
        foreach ($rules as $field => $ruleString) {
            if ($scene !== null && !in_array($field, $scene, true)) {
                continue;
            }

            $value = $data[$field] ?? null;

            foreach (explode('|', $ruleString) as $rule) {
                [$type, $arg] = str_contains($rule, ':') ? explode(':', $rule, 2) : [$rule, ''];

                if ($type !== 'require' && ($value === null || $value === '')) {
                    continue;
                }

                if (!self::passes($type, $arg, $value)) {
                    return self::message($field, $type, $arg, $messages);
                }
            }
        }

        return null;
    }

    private static function passes(string $type, string $arg, mixed $value): bool
    {
        return match ($type) {
            'require' => !empty($value) || $value === '0' || $value === 0,
            'number'  => is_numeric($value),
            'between' => self::between($value, $arg),
            'max'     => self::length($value) <= (int) $arg,
            'in'      => in_array($value, explode(',', $arg), false),
            'float'   => filter_var($value, FILTER_VALIDATE_FLOAT) !== false,
            'gt'      => is_numeric($arg) && $value > $arg,
            'egt'     => is_numeric($arg) && $value >= $arg,
            default   => throw new \InvalidArgumentException('不支持的 v10 校验规则：' . $type),
        };
    }

    private static function between(mixed $value, string $arg): bool
    {
        [$min, $max] = array_pad(explode(',', $arg), 2, '');

        if (!is_scalar($value)) {
            return false;
        }

        return $value >= $min && $value <= $max;
    }

    private static function length(mixed $value): int
    {
        if (is_array($value)) {
            return count($value);
        }

        return mb_strlen(is_scalar($value) ? (string) $value : '');
    }

    /**
     * @param array<string, string> $messages
     */
    private static function message(string $field, string $type, string $arg, array $messages): string
    {
        $msg = $messages[$field . '.' . $type] ?? $messages[$field] ?? self::TYPE_MSG[$type];

        if (!str_contains($msg, ':')) {
            return $msg;
        }

        $parts = str_contains($arg, ',') ? array_pad(explode(',', $arg), 3, '') : ['', '', ''];

        return str_replace(
            [':attribute', ':rule', ':1', ':2', ':3'],
            [$field, $arg, $parts[0], $parts[1], $parts[2]],
            $msg,
        );
    }
}
