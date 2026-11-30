<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/mail/unsubscribe` 查询参数形状校验（阶段 10「通知体系」计划
 * 任务包 10B「邮件通道」）。令牌本身的签名/TTL/uid 校验在
 * `app\common\service\mail\MailUnsubscribeTokenService::verify()`，这里
 * 只保证 `token` 非空。
 */
final class MailUnsubscribeValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'token' => 'require|max:512',
    ];

    /** @var array<string, string> */
    protected $message = [
        'token.require' => 'token 不能为空',
        'token.max'     => 'token 最多 512 字',
    ];
}
