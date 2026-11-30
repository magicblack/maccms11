<?php

declare(strict_types=1);

namespace app\common\service\webpush;

use app\common\service\http\NetworkException;

/**
 * Web Push 投递的底层传输步骤（阶段 10「通知体系」计划任务包 10D）。
 *
 * 不复用 `app\common\service\http\HttpTransportInterface`——那份接口只有
 * `GET`，且方法签名不含请求体；Web Push 恒是 `POST` 且携带加密后的二进制
 * 正文，扩充该接口签名会连带破坏全部既有实现（8A/8B/8C/8E 的假传输测试
 * 夹具与生产实现），代价与收益不成比例，见 `WebPushSender` 类文档。
 * SSRF 校验仍然复用 `SafeHttpClient::validateForSend()`（同一套地址判定），
 * 不重新发明。
 *
 * 可构造器注入，供测试用固定夹具模拟"成功/410 订阅失效/4xx/5xx/超时"等
 * 场景，不发起真实网络请求。
 */
interface PushTransportInterface
{
    /**
     * @param array<string,string> $headers 请求头（不含 Host——由实现自行按
     *                                       $host 设置）；$ip 是调用方已完成
     *                                       SSRF 校验的目标地址，真实实现
     *                                       应当把连接钉死在这个 IP 上（同
     *                                       `CurlHttpTransport` 的既有做法，
     *                                       避免 DNS rebinding）
     *
     * @throws NetworkException 超时（kind=Timeout）或其它连接层失败
     *                          （kind=ConnectionFailed）
     */
    public function send(
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
    ): PushHttpResponse;
}
