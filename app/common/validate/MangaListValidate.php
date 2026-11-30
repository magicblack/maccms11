<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/mangas` 查询参数中"形状简单、用 think-validate 声明式规则就能
 * 表达"的那部分：`page`/`per_page`/`order`/`repeat`。其余筛选字段走
 * `MangaListFilter::fromArray()` 统一校验（阶段 3B「漫画」计划，与
 * `ArtListValidate` 同一口径），不在这里重复声明。
 */
final class MangaListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
        'order'    => 'in:updated_at,id,hits,hits_day,hits_week,hits_month',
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
