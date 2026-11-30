<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `DELETE /admin/users` 请求体校验（阶段 19「运维支撑与合规收尾」计划
 * 任务包 19S）。`ids` 规则照抄 `UserBatchStatusValidate`（`user.id` 是
 * `integer unsigned`，上限按该列宽）。命中财务足迹的 id 由
 * `AdminUserService::batchDelete()` 跳过并计入响应 `blocked`，不在这里
 * 拦截——形状校验与业务护栏是两层不同的关注点。
 */
final class UserBatchDeleteValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'ids'   => 'require|array|min:1|max:1000|is_list',
        'ids.*' => 'require|strict_pos_int|between:1,4294967295',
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
    ];
}
