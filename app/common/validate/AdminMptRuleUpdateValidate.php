<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PUT /admin/plugins/mpt/rules/{id}` 请求体形状校验（阶段 18「插件体系」
 * 计划任务包 18D「mpt（会员付费点播）」）。`scope_type`/`scope_id` 一经
 * 创建不可变，本表只接受 `points`/`status`。
 */
final class AdminMptRuleUpdateValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'points' => 'integer|egt:1',
        'status' => 'integer|in:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'points.egt' => 'points 不能小于 1',
        'status.in'  => 'status 只能是 0 或 1',
    ];
}
