<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/links` 查询参数校验（阶段 18R「列表筛选参数与批量操作」
 * 计划 #20 节）。出现本表之外的查询键由控制器 `array_diff_key()` 拦截
 * 422（口径同 `AdminOrdersListValidate`/`CouponListValidate`——`link`
 * 字段少且都是标量，不用 `VodListFilter` 那种值对象）。
 */
final class LinkListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'status'   => 'integer|in:0,1',
        'wd'       => 'string|max:100',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'status.in'        => 'status 只能是 0 或 1',
        'wd.max'           => 'wd 长度不能超过 100',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
