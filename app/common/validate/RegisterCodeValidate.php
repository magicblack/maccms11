<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/auth/register/code` 请求体形状校验（阶段 19「运维支撑与合规
 * 收尾」计划任务包 19R「注册短信/邮件验证」，v10 事实：`User::reg_msg()`）。
 * 对应开关（`config.user.reg_phone_sms`/`reg_email_sms`）是否开启由
 * `app\common\service\UserAuthService::sendRegisterCode()` 判断，这里只做
 * 形状校验。
 */
final class RegisterCodeValidate extends Validate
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
