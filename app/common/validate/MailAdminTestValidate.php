<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/config/mail/test` 请求体形状校验（阶段 10「通知体系」计划
 * 任务包 10B「邮件通道」）：连通性测试邮件的收件地址。 起可选，没给时用 `config.mail.test_to`（照 v10）。
 */
final class MailAdminTestValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'to' => 'email|max:150',
    ];

    /** @var array<string, string> */
    protected $message = [
        'to.email' => 'to 必须是合法邮箱地址',
        'to.max'   => 'to 最多 150 字',
    ];
}
