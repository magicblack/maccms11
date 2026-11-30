<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/vods/posters` 查询参数：`per_page` 上限 200（拒绝式，越界 422；v10 `ResourceHub::poster()` 是钳制，
 * issue 指定改为拒绝），`filter` 只认 v10 的三个取值。
 */
final class VodPosterListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,200',
        'filter'   => 'in:all,recommended,not_recommended',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 200 之间',
        'filter.in'        => 'filter 取值不合法',
    ];
}
