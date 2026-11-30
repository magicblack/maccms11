<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/auth/register/check` 请求体形状校验（阶段 19「运维支撑与
 * 合规收尾」计划任务包 19C「图形验证码与找回密码」，v10 事实：
 * `User::regcheck()`）。`captcha_id` 是否必填取决于 `type` 是否为
 * `captcha`，由 `app\common\service\UserAuthService::registerCheck()`
 * 判断，这里只做形状校验。
 */
final class RegisterCheckValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'type'       => 'require|string|in:name,email,captcha',
        'value'      => 'require|string|max:64',
        'captcha_id' => 'string|max:64',
    ];

    /** @var array<string, string> */
    protected $message = [
        'type.require'  => 'type 不能为空',
        'type.in'       => 'type 取值不合法',
        'value.require' => 'value 不能为空',
    ];
}
