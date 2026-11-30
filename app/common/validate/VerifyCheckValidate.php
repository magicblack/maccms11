<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\service\captcha\VerifyChallengeService;
use think\Validate;

/**
 * `POST /api/verify/check` 请求体形状校验（阶段 19「运维支撑与合规
 * 收尾」计划任务包 19C「图形验证码与找回密码」）。`type` 取值集合见
 * `VerifyChallengeService::TYPES`。
 */
final class VerifyCheckValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'type'         => 'require|string',
        'captcha_id'   => 'require|string|max:64',
        'captcha_code' => 'require|string|max:20',
    ];

    /** @var array<string, string> */
    protected $message = [
        'type.require'         => 'type 不能为空',
        'captcha_id.require'   => 'captcha_id 不能为空',
        'captcha_code.require' => 'captcha_code 不能为空',
    ];

    public function __construct()
    {
        parent::__construct();

        $this->rule['type'] .= '|in:' . implode(',', VerifyChallengeService::TYPES);
    }
}
