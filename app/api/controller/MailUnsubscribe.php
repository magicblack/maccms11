<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\mail\MailService;
use app\common\util\ApiResponse;
use app\common\validate\MailUnsubscribeValidate;
use think\App;
use think\Response;

/**
 * 邮件退订链接落地页（docs/contracts/admin-mail.md，阶段 10「通知体系」
 * 计划任务包 10B「邮件通道」）。公开端点，不需要登录——身份完全来自
 * 令牌本身（HMAC 签名 + TTL，见
 * `app\common\service\mail\MailUnsubscribeTokenService`），不接受明文
 * `uid` 参数。只做「校验形状 → 调用 Service → 出参」。
 */
final class MailUnsubscribe extends BaseController
{
    public function __construct(App $app, private readonly MailService $mailService)
    {
        parent::__construct($app);
    }

    public function show(): Response
    {
        $query = $this->request->get();
        $this->validate($query, MailUnsubscribeValidate::class);

        $this->mailService->unsubscribe((string) $query['token']);

        return ApiResponse::ok(['unsubscribed' => true], (string) $this->request->traceId);
    }
}
