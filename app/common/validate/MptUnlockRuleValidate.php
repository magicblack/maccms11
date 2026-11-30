<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/mpt/rules/unlock` 请求体形状校验（阶段 18「插件体系」计划
 * 任务包 18D「mpt（会员付费点播）」）。`rule_id` 是否存在、是否禁用由
 * `app\common\service\plugin\mpt\MptRuleService::unlock()` 判断。
 */
final class MptUnlockRuleValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'rule_id' => 'require|integer|egt:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'rule_id.require' => 'rule_id 不能为空',
        'rule_id.egt'     => 'rule_id 不能小于 1',
    ];
}
