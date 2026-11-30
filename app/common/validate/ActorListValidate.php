<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/actors` 查询参数校验（阶段 4A「演员与角色后台」计划，与
 * `ArtListValidate` 同一口径）：`page`/`per_page`/`recycle`。计划未要求
 * 更多筛选字段，未知参数一律 422（think-validate 默认不放行未声明规则的
 * 键——本类只声明这三个，其余键留给控制器按需扩展）。
 */
final class ActorListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
        'recycle'  => 'in:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
        'recycle.in'       => 'recycle 只能是 0 或 1',
    ];
}
