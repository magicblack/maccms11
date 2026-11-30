<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/auth/find-password/reset` 请求体形状校验（阶段 19「运维
 * 支撑与合规收尾」计划任务包 19C「图形验证码与找回密码」，v10 事实：
 * `User::findpass_reset()`）。
 */
final class FindPasswordResetValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'channel'   => 'require|string|in:email,phone',
        'target'    => 'require|string|max:255',
        'code'      => 'require|string|max:20',
        'password'  => 'require|string',
        'password2' => 'require|string',
    ];

    /** @var array<string, string> */
    protected $message = [
        'channel.require'   => 'channel 不能为空',
        'channel.in'        => 'channel 取值不合法',
        'target.require'    => 'target 不能为空',
        'code.require'      => 'code 不能为空',
        'password.require'  => 'password 不能为空',
        'password2.require' => 'password2 不能为空',
    ];
}
