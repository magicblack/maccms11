<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `DELETE /admin/types` 入参校验（分类切片计划）。
 *
 * 独立审核第一轮 P1.2：`ids` 元素本身也要校验——之前只检查了 `ids` 是数组，
 * 元素是什么（嵌套数组、0、负数、非数字字符串）都会被 Service 层的
 * `intval()` 静默强转。
 *
 * 独立审核第二轮 P1：think-validate 内置 `integer` 规则不严格（`1.5`/`"1.5"`/
 * `"1e3"` 都能通过），改用 `app\common\validate\ConcernsStrictIntegers` 提供的
 * 严格正整数规则；`ids` 额外要求是 list——JSON 对象 `{"a":1}` 解码成 PHP
 * 关联数组后 `is_array()` 仍为真，不加 `is_list` 会被当成合法数组放行。
 *
 * 独立审核第三轮 P3.4：`ids.*` 加上限 `between:1,65535`（与 `type.id` 的
 * smallint 一致），超大 id 现在在校验层就 422，不用等 Service 查不到再 404。
 */
final class TypeDeleteValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'ids'   => 'require|array|min:1|is_list',
        'ids.*' => 'require|strict_pos_int|between:1,65535',
    ];

    /** @var array<string, string> */
    protected $message = [
        'ids.require'          => 'ids 不能为空',
        'ids.array'            => 'ids 必须是数组',
        'ids.min'              => 'ids 不能为空数组',
        'ids.is_list'          => 'ids 必须是数组（不能是对象）',
        'ids.*.require'        => 'ids 元素不能为空',
        'ids.*.strict_pos_int' => 'ids 元素必须是正整数',
        'ids.*.between'        => 'ids 元素必须在 1-65535 之间',
    ];
}
