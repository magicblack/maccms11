<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/follows` 查询参数形状校验（阶段 9 任务包 9E，权限点
 * `social.read`）。全部筛选条件可选。
 */
final class AdminFollowListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'user_id'    => 'integer|gt:0',
        'follow_uid' => 'integer|gt:0',
        'status'     => 'integer|in:0,1',
        'mutual'     => 'integer|in:0,1',
        'page'       => 'integer|egt:1',
        'per_page'   => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'user_id.integer'    => 'user_id 必须是整数',
        'user_id.gt'         => 'user_id 必须大于 0',
        'follow_uid.integer' => 'follow_uid 必须是整数',
        'follow_uid.gt'      => 'follow_uid 必须大于 0',
        'status.integer'     => 'status 必须是整数',
        'status.in'          => 'status 只能是 0 或 1',
        'mutual.integer'     => 'mutual 必须是整数',
        'mutual.in'          => 'mutual 只能是 0 或 1',
        'page.integer'       => 'page 必须是整数',
        'page.egt'           => 'page 不能小于 1',
        'per_page.integer'   => 'per_page 必须是整数',
        'per_page.between'   => 'per_page 必须在 1 到 100 之间',
    ];
}
