<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/lives` 查询参数的形状/范围校验（阶段 4D「前台与计数」计划）。
 * 只做 think-validate 能表达的类型/范围校验；未知顶层键的拒绝交给
 * `app\common\service\LivePublicService`。
 */
final class LivePublicListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'cate_id'  => 'integer|gt:0',
        'page'     => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'cate_id.integer'  => 'cate_id 必须是整数',
        'cate_id.gt'       => 'cate_id 必须大于 0',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
