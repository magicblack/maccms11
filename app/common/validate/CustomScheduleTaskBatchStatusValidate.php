<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PUT /admin/custom-schedule-tasks/batch-status` 请求体校验。`ids` 规则照抄 `UserBatchStatusValidate`；
 * `status` 两态（0=停用 1=启用），同 `custom_schedule_task.status`。
 */
final class CustomScheduleTaskBatchStatusValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'ids'    => 'require|array|min:1|max:1000|is_list',
        'ids.*'  => 'require|strict_pos_int|between:1,4294967295',
        'status' => 'require|strict_uint|in:0,1',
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
        'status.in'            => 'status 只能是 0 或 1',
    ];
}
