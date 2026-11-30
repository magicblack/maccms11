<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/roles` 查询参数校验（阶段 4A「演员与角色后台」计划）：
 * `page`/`per_page`/`recycle`/`vod_id`（筛选同一影片内的角色，传入时按
 * `sort ASC` 返回）。
 */
final class RoleListValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
        'recycle'  => 'in:0,1',
        'vod_id'   => 'strict_pos_int',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page.integer'          => 'page 必须是整数',
        'page.egt'              => 'page 不能小于 1',
        'per_page.integer'      => 'per_page 必须是整数',
        'per_page.between'      => 'per_page 必须在 1 到 100 之间',
        'recycle.in'            => 'recycle 只能是 0 或 1',
        'vod_id.strict_pos_int' => 'vod_id 必须是正整数',
    ];
}
