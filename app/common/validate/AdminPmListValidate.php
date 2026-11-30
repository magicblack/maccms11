<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/pm` 查询参数形状校验（阶段 9 任务包 9E，权限点
 * `social.read`）。全部筛选条件可选。
 */
final class AdminPmListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'from_uid' => 'integer|gt:0',
        'to_uid'   => 'integer|gt:0',
        'is_read'  => 'integer|in:0,1',
        'status'   => 'integer|in:0,1',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'from_uid.integer' => 'from_uid 必须是整数',
        'from_uid.gt'      => 'from_uid 必须大于 0',
        'to_uid.integer'   => 'to_uid 必须是整数',
        'to_uid.gt'        => 'to_uid 必须大于 0',
        'is_read.integer'  => 'is_read 必须是整数',
        'is_read.in'       => 'is_read 只能是 0 或 1',
        'status.integer'   => 'status 必须是整数',
        'status.in'        => 'status 只能是 0 或 1',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
