<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/follow/following`、`GET /api/follow/followers` 查询参数形状
 * 校验（阶段 9 任务包 9E「关注 + 私信 + 动态流」计划）。`user_id` 可选，
 * 缺省时查当前登录用户自己。
 */
final class FollowListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'user_id'  => 'integer|gt:0',
        'page'     => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'user_id.integer'  => 'user_id 必须是整数',
        'user_id.gt'       => 'user_id 必须大于 0',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
