<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/notifications` 查询参数形状校验（阶段 10「通知体系」计划
 * 任务包 10A）。`user_id=0` 可用于单独筛出广播行。
 */
final class NotifyAdminListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'user_id'  => 'integer|egt:0',
        'type'     => 'max:20',
        'is_read'  => 'integer|in:0,1',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
        'keyword'  => 'max:100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'user_id.integer'  => 'user_id 必须是整数',
        'user_id.egt'      => 'user_id 不能小于 0',
        'type.max'         => 'type 长度不能超过 20',
        'is_read.integer'  => 'is_read 必须是整数',
        'is_read.in'       => 'is_read 取值只能是 0 或 1',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
        'keyword.max'      => 'keyword 最多 100 字',
    ];
}
