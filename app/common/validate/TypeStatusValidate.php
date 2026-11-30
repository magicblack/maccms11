<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PATCH /admin/types/status` 批量启停入参校验（分类切片计划）。
 *
 * 独立审核第一轮 P1.2：`ids.*` 校验同 app\common\validate\TypeDeleteValidate。
 * 独立审核第二轮 P1：改用严格整数规则（见 ConcernsStrictIntegers），`ids`
 * 额外要求是 list，`status` 也不能是 `"1.0"` 这类通过宽松 `in:` 比较的伪整数。
 *
 * 独立审核第三轮 P3.4：`ids.*` 加上限 `between:1,65535`（与 `type.id` 的
 * smallint 一致）。`status` 已经是 `require`，`""`/`null` 已经会被 `require`
 * 挡住（不是本轮 P2.1 的缺口，见「实施修订」第三轮记录）。
 */
final class TypeStatusValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'ids'    => 'require|array|min:1|is_list',
        'ids.*'  => 'require|strict_pos_int|between:1,65535',
        'status' => 'require|strict_uint|in:0,1',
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
        'status.require'       => 'status 不能为空',
        'status.strict_uint'   => 'status 必须是非负整数',
        'status.in'            => 'status 只能是 0 或 1',
    ];
}
