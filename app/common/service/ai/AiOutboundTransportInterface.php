<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\service\http\NetworkException;

/**
 * AI 调用的底层传输步骤（阶段 16「AI 与数据分析」计划任务包 16C）。不复用
 * `app\common\service\http\HttpTransportInterface`——那份接口只有 `GET`、
 * 方法签名不含请求体，AI 补全调用恒是 `POST` 且携带 JSON 请求体，同
 * `app\common\service\seo\SeoPushTransportInterface`/
 * `app\common\service\webpush\PushTransportInterface` 类文档的既定权衡。
 * SSRF 校验仍然复用 `SafeHttpClient::validateForSend()`（同一套地址判定），
 * 不重新发明。
 *
 * 可构造器注入，供测试用固定夹具模拟"成功/4xx/5xx/超时/连接失败/响应体
 * 不可解析"等场景，不发起真实网络请求。
 */
interface AiOutboundTransportInterface
{
    /**
     * @param array<string,string> $headers 请求头（不含 Host——由实现自行按
     *                                       $host 设置）；$ip 是调用方已完成
     *                                       SSRF 校验的目标地址，真实实现
     *                                       应当把连接钉死在这个 IP 上，
     *                                       避免 DNS rebinding
     *
     * @throws NetworkException 超时（kind=Timeout）或其它连接层失败
     *                          （kind=ConnectionFailed）
     * @throws AiTestEnvironmentBlockedException 生产实现的测试环境护栏
     */
    public function send(
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
    ): AiHttpResponse;
}
