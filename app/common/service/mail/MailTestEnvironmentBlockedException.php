<?php

declare(strict_types=1);

namespace app\common\service\mail;

use RuntimeException;

/**
 * `SmtpMailer`（生产实现）在测试环境下被直接调用（未通过容器注入假实现
 * 替换）时抛出——阶段 10「通知体系」计划任务包 10B 硬性要求：「测试绝不
 * 真发邮件、绝不真连外部 SMTP……要有一条测试证明未注入假实现时测试环境
 * 拒绝出站」。
 *
 * 不归入 `app\common\service\http\NetworkErrorKind` 任何一类——这不是一次
 * 网络失败，是一个安全护栏主动拦截，语义上更接近 `BlockedUrlException`
 * （请求根本不会发出）。`app\common\job\Mail\SendJob::fire()` 顶层
 * `catch (Throwable)` 兜底会捕获它（记日志 + 删除任务），不会让 worker
 * 反复原样重投——同 8B 遗留 P2 的既定教训。
 */
final class MailTestEnvironmentBlockedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('测试环境（app_env=testing）禁止 SmtpMailer 发起真实 SMTP 出站，请通过容器注入 MailerInterface 假实现');
    }
}
