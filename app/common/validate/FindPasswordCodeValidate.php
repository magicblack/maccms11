<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/auth/find-password/code` 请求体形状校验（阶段 19「运维
 * 支撑与合规收尾」计划任务包 19C「图形验证码与找回密码」，v10 事实：
 * `User::findpass_msg()`）。
 */
final class FindPasswordCodeValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'channel' => 'require|string|in:email,phone',
        'target'  => 'require|string|max:255',
    ];

    /** @var array<string, string> */
    protected $message = [
        'channel.require' => 'channel 不能为空',
        'channel.in'      => 'channel 取值不合法',
        'target.require'  => 'target 不能为空',
    ];
}
