<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `DELETE /admin/task-logs` 的 `ids` 入参校验（阶段 18「部署编排」计划
 * 任务包 18S，前端缺口 #2）。同 `GbookIdsValidate` 口径：body `ids` 必填、
 * 去重后逐项必须是正整数、最多 1000 项。删除「待领取」（`status=1`）的
 * 记录等于让会员丢掉未领奖励——本类只管形状，不做额外拦截，见
 * `app\common\service\task\TaskService::adminDeleteLogs()` 类文档。
 */
final class TaskLogIdsValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'ids'   => 'require|array|min:1|max:1000|is_list',
        'ids.*' => 'require|strict_pos_int|between:1,9223372036854775807',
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
