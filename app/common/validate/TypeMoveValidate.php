<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/types/move` 入参校验。`ids` 规则同 {@see TypeDeleteValidate}。
 */
final class TypeMoveValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'ids'    => 'require|array|min:1|is_list',
        'ids.*'  => 'require|strict_pos_int|between:1,65535',
        'target' => 'require|strict_pos_int|between:1,65535',
    ];

    /** @var array<string, string> */
    protected $message = [
        'ids.require'           => 'ids 不能为空',
        'ids.array'             => 'ids 必须是数组',
        'ids.min'               => 'ids 不能为空数组',
        'ids.is_list'           => 'ids 必须是数组（不能是对象）',
        'ids.*.require'         => 'ids 元素不能为空',
        'ids.*.strict_pos_int'  => 'ids 元素必须是正整数',
        'ids.*.between'         => 'ids 元素必须在 1-65535 之间',
        'target.require'        => 'target 不能为空',
        'target.strict_pos_int' => 'target 必须是正整数',
        'target.between'        => 'target 必须在 1-65535 之间',
    ];
}
