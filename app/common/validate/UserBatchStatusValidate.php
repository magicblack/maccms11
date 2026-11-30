<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PUT /admin/users/batch-status` 请求体校验（阶段 18R「列表筛选参数与
 * 批量操作」计划 #19 节）。`ids` 规则照抄 `VodIdsValidate`（`user.id` 是
 * `integer unsigned`，上限按该列宽）；`status` 沿用
 * `AdminUserService::ALLOWED_STATUS_VALUES` 的会员三态语义（0=待激活
 * 1=正常 2=封禁），与分类切片的 `TypeStatusValidate`（两态 0/1）不是
 * 同一枚举，不能直接复用。
 */
final class UserBatchStatusValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'ids'    => 'require|array|min:1|max:1000|is_list',
        'ids.*'  => 'require|strict_pos_int|between:1,4294967295',
        'status' => 'require|strict_uint|in:0,1,2',
    ];

    /** @var array<string, string> */
    protected $message = [
        'ids.require'          => 'ids 不能为空',
        'ids.array'            => 'ids 必须是数组',
        'ids.min'              => 'ids 不能为空数组',
        'ids.max'              => 'ids 最多 1000 项',
        'ids.is_list'          => 'ids 必须是数组（不能是对象）',
        'ids.*.require'        => 'ids 元素不能为空',
        'ids.*.strict_pos_int' => 'ids 元素必须是正整数',
        'ids.*.between'        => 'ids 元素超出范围',
        'status.require'       => 'status 不能为空',
        'status.strict_uint'   => 'status 必须是非负整数',
        'status.in'            => 'status 只能是 0、1 或 2',
    ];
}
