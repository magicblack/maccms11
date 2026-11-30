<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/vods` 查询参数中"形状简单、用 think-validate 声明式规则就能
 * 表达"的那部分：`page`/`per_page`/`order`/`repeat`。其余筛选字段（`recycle`
 * 在内）字段多、含跨字段规则（如 `player`/`downer` 的 `none` 特殊值），走
 * `VodListFilter::fromArray()` 统一校验（阶段 2C「影片后台列表筛选与批量
 * 操作」计划），不在这里重复声明。
 *
 * `Pagination` 是 `final class`，不能被继承，`page`/`per_page` 两条规则
 * 只能照抄一份（与其保持一致即可，不追求 DRY——这是 PHP `final` 的既有
 * 限制，不是设计选择）。
 */
final class VodListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
        'order'    => 'in:updated_at,id,hits,hits_day,hits_week,hits_month,level',
        'repeat'   => 'in:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
        'order.in'         => 'order 取值不合法',
        'repeat.in'        => 'repeat 只能是 0 或 1',
    ];
}
