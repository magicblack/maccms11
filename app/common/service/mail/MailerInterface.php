<?php

declare(strict_types=1);

namespace app\common\service\mail;

use app\common\service\http\NetworkException;

/**
 * 邮件发送驱动接口（阶段 10「通知体系」计划任务包 10B，可注入假实现——
 * 测试永远不注入生产的 `SmtpMailer`，改用实现本接口的 fake，从根上保证
 * 测试绝不真实出站）。
 *
 * `MailService` 只依赖本接口，不知道也不关心具体驱动；容器默认绑定见
 * `app\AppService::register()`（`MailerInterface::class => SmtpMailer::class`，
 * 同 9A `FrameSink`/`SubscriptionSourceFactory` 的既定绑定手法），测试用
 * `$app->bind(MailerInterface::class, fn () => new FakeMailer(...))` 覆盖
 * （先 `$app->delete()` 清缓存，同仓库既有 `SafeHttpClient` 换绑手法）。
 */
interface MailerInterface
{
    /**
     * @throws NetworkException 连接/协议层错误，按 `NetworkErrorKind` 分类
     *                          （`Timeout`/`ServerError`/`ConnectionFailed`
     *                          可重试；`ClientError` 覆盖 SMTP 5xx 永久拒绝、
     *                          认证失败——不可重试），供调用方（`SendJob`）
     *                          决定是否重试
     * @throws MailTestEnvironmentBlockedException 测试环境护栏（生产实现
     *                          `SmtpMailer` 在 `app_env=testing` 时的最后
     *                          一道防线；本接口在此声明，是为了让任何驱动
     *                          都可以实现同样的护栏，也让 `SendJob` 侧的
     *                          `catch` 分支对 `MailerInterface` 这个抽象
     *                          类型本身就是可达的，不依赖具体实现）
     */
    public function send(MailerConfig $config, MailMessage $message): void;
}
