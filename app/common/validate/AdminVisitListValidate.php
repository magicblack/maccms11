<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/visits` 查询参数形状校验。全部可选。
 */
final class AdminVisitListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'user_id'  => 'integer|gt:0',
        'days'     => 'integer|between:0,36500',
        'referer'  => 'max:255',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'user_id.integer'  => 'user_id 必须是整数',
        'user_id.gt'       => 'user_id 必须大于 0',
        'days.integer'     => 'days 必须是整数',
        'days.between'     => 'days 必须在 0 到 36500 之间',
        'referer.max'      => 'referer 过长',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
