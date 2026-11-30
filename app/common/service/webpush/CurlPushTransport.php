<?php

declare(strict_types=1);

namespace app\common\service\webpush;

use app\common\service\http\NetworkException;
use CurlHandle;

/**
 * 生产默认底层传输：curl（阶段 10「通知体系」计划任务包 10D）。同
 * `app\common\service\http\CurlHttpTransport` 的既有做法——`CURLOPT_RESOLVE`
 * 把连接钉死在调用方已完成 SSRF 校验的 IP 上，避免 DNS rebinding；不跟随
 * 重定向（Web Push 端点不应该重定向，跟随反而绕开了对新目标的 SSRF 校验）。
 * 响应体本身不承载业务信息，读取但不保留（避免推送服务返回异常大响应体
 * 时占用内存——虽然预期中这类响应体都很小）。
 */
final class CurlPushTransport implements PushTransportInterface
{
    private const MAX_RESPONSE_BYTES = 65536;

    public function send(
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
    ): PushHttpResponse {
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

        $responseHeaders = [];
        $received        = 0;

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
            CURLOPT_WRITEFUNCTION     => function (CurlHandle $ch, string $chunk) use (&$received): int {
                $received += strlen($chunk);
                if ($received > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }

                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => function (CurlHandle $ch, string $line) use (&$responseHeaders): int {
                $trimmed = trim($line);
                if ($trimmed !== '' && str_contains($trimmed, ':')) {
                    [$name, $value]                           = explode(':', $trimmed, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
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
        if ($errno !== 0 && $errno !== CURLE_WRITE_ERROR) {
            throw NetworkException::connectionFailed($url, $error !== '' ? $error : ('curl errno ' . $errno));
        }

        return new PushHttpResponse($status, $responseHeaders);
    }

    /** CURLOPT_RESOLVE 对 IPv6 字面量要求带方括号。 */
    private function curlResolveIp(string $ip): string
    {
        return str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    }
}
