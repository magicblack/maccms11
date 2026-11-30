<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/ip-blocks` 查询参数形状校验（阶段 17「监控与安全」计划
 * 任务包 17D）。出现本表之外的查询键由控制器 `array_diff_key()` 拦截
 * 422（同 `app\admin\controller\Audit::index()` 既定写法）。
 */
final class AdminIpBlocksListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'source'   => 'in:auto,manual',
        'active'   => 'integer|in:0,1',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'source.in'        => 'source 取值只能是 auto 或 manual',
        'active.integer'   => 'active 必须是整数',
        'active.in'        => 'active 取值只能是 0 或 1',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
