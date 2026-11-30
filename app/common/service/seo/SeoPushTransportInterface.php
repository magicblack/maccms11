<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\service\http\NetworkException;

/**
 * SEO 推送的底层传输步骤（阶段 13「系统设置与外部整合」计划任务包 13E）。
 * 不复用 `app\common\service\http\HttpTransportInterface`——那份接口只有
 * `GET`、方法签名不含请求体；SEO 推送恒是 `POST` 且携带请求体（百度是
 * 纯文本 URL 列表，Bing/IndexNow 是 JSON），扩充该接口签名会连带影响
 * 全部既有实现，代价与收益不成比例，同
 * `app\common\service\webpush\PushTransportInterface` 类文档的既定权衡。
 * SSRF 校验仍然复用 `SafeHttpClient::validateForSend()`（同一套地址判定），
 * 不重新发明。
 *
 * 可构造器注入，供测试用固定夹具模拟"成功/4xx/5xx/超时/连接失败/响应体
 * 不可解析"等场景，不发起真实网络请求。
 */
interface SeoPushTransportInterface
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
     */
    public function send(
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
    ): SeoPushHttpResponse;
}
