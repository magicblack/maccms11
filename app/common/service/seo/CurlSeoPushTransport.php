<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\service\http\NetworkException;
use CurlHandle;

/**
 * 生产默认底层传输：curl（阶段 13「系统设置与外部整合」计划任务包 13E）。
 * 同 `app\common\service\http\CurlHttpTransport`/
 * `app\common\service\webpush\CurlPushTransport` 的既有做法——
 * `CURLOPT_RESOLVE` 把连接钉死在调用方已完成 SSRF 校验的 IP 上，避免 DNS
 * rebinding；不跟随重定向（推送端点不应该重定向，跟随反而绕开了对新
 * 目标的 SSRF 校验）。响应体按上限截断保留（百度需要解析 JSON body 才能
 * 判定业务是否成功，见 `SeoPushService::pushBaidu()`），不像 Web Push 那样
 * 直接丢弃。
 */
final class CurlSeoPushTransport implements SeoPushTransportInterface
{
    /** 推送端点响应体很小（百度返回的 JSON 只有几十字节），上限只是防御性的。 */
    private const MAX_RESPONSE_BYTES = 65536;

    public function send(
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
    ): SeoPushHttpResponse {
        $parts  = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
        $port   = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $ch = curl_init($url);
        if ($ch === false) {
            throw NetworkException::connectionFailed($url, '无法初始化 HTTP 请求');
        }

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $responseBody = '';

        curl_setopt_array($ch, [
            CURLOPT_RESOLVE           => [sprintf('%s:%d:%s', $host, $port, $this->curlResolveIp($ip))],
            CURLOPT_CUSTOMREQUEST     => 'POST',
            CURLOPT_POSTFIELDS        => $body,
            CURLOPT_HTTPHEADER        => $headerLines,
            CURLOPT_CONNECTTIMEOUT_MS => (int) round($connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS        => (int) round($totalTimeout * 1000),
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADER            => false,
            CURLOPT_RETURNTRANSFER    => false,
            CURLOPT_WRITEFUNCTION     => function (CurlHandle $ch, string $chunk) use (&$responseBody): int {
                if (strlen($responseBody) < self::MAX_RESPONSE_BYTES) {
                    $responseBody .= $chunk;
                }

                return strlen($chunk);
            },
        ]);

        curl_exec($ch);
        $errno  = curl_errno($ch);
        $error  = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw NetworkException::timeout($url);
        }
        if ($errno !== 0) {
            throw NetworkException::connectionFailed($url, $error !== '' ? $error : ('curl errno ' . $errno));
        }

        return new SeoPushHttpResponse($status, $responseBody);
    }

    /** CURLOPT_RESOLVE 对 IPv6 字面量要求带方括号。 */
    private function curlResolveIp(string $ip): string
    {
        return str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    }
}
