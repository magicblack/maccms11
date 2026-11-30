<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/auth/find-password` 请求体形状校验（阶段 19「运维支撑与
 * 合规收尾」计划任务包 19C「图形验证码与找回密码」，v10 事实：
 * `User::findpass()`）。密码是否一致、强度是否达标、密保问题/答案是否
 * 匹配均在 `app\common\service\UserFindPasswordService::findByQuestion()`
 * 判断，这里只做「必填 + 形状」校验。
 */
final class FindPasswordValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'name'         => 'require|string',
        'question'     => 'require|string|max:255',
        'answer'       => 'require|string|max:255',
        'password'     => 'require|string',
        'password2'    => 'require|string',
        'captcha_id'   => 'require|string|max:64',
        'captcha_code' => 'require|string|max:20',
    ];

    /** @var array<string, string> */
    protected $message = [
        'name.require'         => 'name 不能为空',
        'question.require'     => 'question 不能为空',
        'answer.require'       => 'answer 不能为空',
        'password.require'     => 'password 不能为空',
        'password2.require'    => 'password2 不能为空',
        'captcha_id.require'   => 'captcha_id 不能为空',
        'captcha_code.require' => 'captcha_code 不能为空',
    ];
}
