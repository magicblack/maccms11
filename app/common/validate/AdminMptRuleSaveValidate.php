<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/plugins/mpt/rules` 请求体形状校验（阶段 18「插件体系」
 * 计划任务包 18D「mpt（会员付费点播）」）。`scope_id` 是否命中真实的
 * `type`/`topic` 行、`(scope_type, scope_id)` 是否已存在规则，由
 * `app\common\service\plugin\mpt\MptRuleService::createRule()` 判断。
 */
final class AdminMptRuleSaveValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'scope_type' => 'require|string|in:type,topic',
        'scope_id'   => 'require|integer|egt:1',
        'points'     => 'require|integer|egt:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'scope_type.require' => 'scope_type 不能为空',
        'scope_type.in'      => 'scope_type 只能是 type 或 topic',
        'scope_id.require'   => 'scope_id 不能为空',
        'scope_id.egt'       => 'scope_id 不能小于 1',
        'points.require'     => 'points 不能为空',
        'points.egt'         => 'points 不能小于 1',
    ];
}
