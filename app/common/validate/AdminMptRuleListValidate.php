<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/plugins/mpt/rules` 查询参数形状校验（阶段 18「插件体系」
 * 计划任务包 18D「mpt（会员付费点播）」）。出现本表之外的查询键由控制器
 * `array_diff_key()` 拦截 422。
 */
final class AdminMptRuleListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'scope_type' => 'string|in:type,topic',
        'status'     => 'integer|in:0,1',
        'page'       => 'integer|egt:1',
        'per_page'   => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'scope_type.in'    => 'scope_type 只能是 type 或 topic',
        'status.in'        => 'status 只能是 0 或 1',
        'page.egt'         => 'page 不能小于 1',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
