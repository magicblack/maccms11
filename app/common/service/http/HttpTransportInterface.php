<?php

declare(strict_types=1);

namespace app\common\service\http;

/**
 * SafeHttpClient 的底层传输步骤（阶段 8「采集与数据交换」计划 8A，v11 取舍
 * 4）。可构造器注入，供测试用固定夹具模拟响应（含重定向、超大响应、
 * 超时/4xx/5xx），不发起真实网络请求（验收标准 2）。
 */
interface HttpTransportInterface
{
    /**
     * @param array<string,string> $headers 请求头（不含 Host——由实现自行按
     *                                       $host 设置）；$ip 是 SafeHttpClient
     *                                       已完成 SSRF 校验的目标地址，真实
     *                                       实现应当把连接钉死在这个 IP 上
     *                                       （而不是再次对 $host 做 DNS 解析），
     *                                       避免解析完成到真正连接之间目标
     *                                       又被改写（DNS rebinding）
     *
     * @throws NetworkException 超时（kind=Timeout）或其它连接层失败
     *                          （kind=ConnectionFailed）
     */
    public function send(
        string $method,
        string $url,
        string $host,
        string $ip,
        array $headers,
        float $connectTimeout,
        float $totalTimeout,
        int $maxBytes,
    ): HttpTransportResponse;
}
