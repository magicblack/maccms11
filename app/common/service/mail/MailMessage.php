<?php

declare(strict_types=1);

namespace app\common\service\mail;

/**
 * 一封待发邮件的收件人/主题/正文（阶段 10「通知体系」计划任务包 10B）。
 *
 * `$body` 是纯文本正文；`$html` 非 null 时另带 HTML 正文，`SmtpMailer` 发 `multipart/alternative`
 * 。
 */
final class MailMessage
{
    public function __construct(
        public readonly string $to,
        public readonly string $subject,
        public readonly string $body,
        public readonly ?string $html = null,
    ) {
    }
}
