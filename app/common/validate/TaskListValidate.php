<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/tasks` 查询参数。
 */
final class TaskListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'status'   => 'integer|in:0,1',
        'type'     => 'integer|in:1,2',
        'wd'       => 'string|max:100',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'status.in'        => 'status 只能是 0 或 1',
        'type.in'          => 'type 只能是 1（每日）或 2（新手）',
        'wd.max'           => 'wd 长度不能超过 100',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
