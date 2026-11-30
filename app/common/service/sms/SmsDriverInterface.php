<?php

declare(strict_types=1);

namespace app\common\service\sms;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;

/**
 * 短信发送驱动接口（阶段 10「通知体系」计划任务包 10C「短信通道」）：
 * `AliyunSmsDriver`/`TencentSmsDriver` 均实现本接口，`SmsService` 按
 * `config.sms.driver` 的值在两者间显式 `match()`（见该类
 * `resolveDriver()`），不做配置值拼类名的动态实例化。
 *
 * 两个实现均经由 `app\common\service\http\SafeHttpClient` 发起出站
 * 请求（构造器注入，同 `app\common\service\collect\CollectSourceClient`
 * 的既定手法）——测试用可注入的假 DNS 解析器/假传输构造
 * `new SafeHttpClient($fakeResolver, $fakeTransport)`，不需要额外的
 * "测试环境护栏"（`SafeHttpClient` 本身就是全仓库唯一的出站安全边界，
 * 与 `app\common\service\mail\SmtpMailer` 绕开它直连裸 socket 的情形
 * 不同，见该类文档）。
 */
interface SmsDriverInterface
{
    /**
     * @throws NetworkException  连接/协议/服务商业务层错误，按
     *                           `NetworkErrorKind` 分类（`Timeout`/
     *                           `ServerError`/`ConnectionFailed` 可重试；
     *                           `ClientError` 覆盖服务商返回的非 `OK`
     *                           业务错误码——不可重试），供调用方
     *                           （`app\common\job\Sms\SendJob`）决定是否
     *                           重试
     * @throws BlockedUrlException SSRF 拦截（服务商域名解析到私网/回环/
     *                           链路本地/保留地址），`SafeHttpClient` 内部
     *                           抛出
     */
    public function send(SmsConfig $config, SmsMessage $message): void;
}
