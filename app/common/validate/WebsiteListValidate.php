<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/websites` 查询参数中"形状简单、用 think-validate 声明式规则
 * 就能表达"的那部分：`page`/`per_page`/`order`/`recycle`/`repeat`（阶段 18R「列表
 * 筛选参数与批量操作」计划新增 `order`，口径同 `VodListValidate`）。其余
 * 筛选字段（`type_id`/`status`/`audit`/`wd`/`pic`）走
 * `WebsiteListFilter::fromArray()` 统一校验，不在这里重复声明。
 */
final class WebsiteListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
        'recycle'  => 'in:0,1',
        'repeat'   => 'in:0,1',
        'order'    => 'in:updated_at,id,hits,hits_day,hits_week,hits_month',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
        'recycle.in'       => 'recycle 只能是 0 或 1',
        'repeat.in'        => 'repeat 只能是 0 或 1',
        'order.in'         => 'order 取值不合法',
    ];
}
