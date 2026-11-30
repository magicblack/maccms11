<?php

declare(strict_types=1);

namespace app\common\service\http;

use CurlHandle;

/**
 * 生产默认底层传输：curl。用 `CURLOPT_RESOLVE` 把连接钉死在 SafeHttpClient
 * 已完成 SSRF 校验的 IP 上（Host/SNI 仍用原始域名），避免"DNS 解析通过校验"
 * 到"真正建立连接"之间目标又被重新解析成私网地址（DNS rebinding／TOCTOU）。
 *
 * 响应体大小上限在 `CURLOPT_WRITEFUNCTION` 里逐块核对，一旦累计超过
 * `$maxBytes` 立即返回 0 中止传输，不会先整个下载完再事后判定。
 *
 * 阶段 19「支付驱动对齐」计划任务包 19B：额外实现 `HttpBodyTransportInterface`，
 * 供 `SafeHttpClient::post()` 发送带请求体的请求（微信支付 XML 统一下单、
 * JeePay JSON 统一下单）；`send()`/`sendWithBody()` 共用同一个私有实现，
 * 只是请求体是否为空的差异。
 *
 * ：额外实现 `HttpStreamTransportInterface`，响应体逐块写进调用方的流（大文件下载），体积上限同样逐块核对。
 *
 * `$verifyTls`：默认校验 TLS 证书（peer + host，与 curl 默认值相同）。只有 JeePay 照 v10 `Jeepay.php:243-248`
 * 的 `verify_ssl` 开关会用 {@see withoutTlsVerification()} 拿到关闭校验的副本；SSRF 钉 IP、超时、体积上限不受影响。
 */
final class CurlHttpTransport implements HttpTransportInterface, HttpBodyTransportInterface, HttpStreamTransportInterface
{
    public function __construct(private readonly bool $verifyTls = true)
    {
    }

    public function withoutTlsVerification(): self
    {
        return new self(false);
    }

    public function send(
        string $method,
        string $url,
        string $host,
        string $ip,
        array $headers,
        float $connectTimeout,
        float $totalTimeout,
        int $maxBytes,
    ): HttpTransportResponse {
        return $this->doSend($method, $url, $host, $ip, $headers, '', $connectTimeout, $totalTimeout, $maxBytes);
    }

    public function sendWithBody(
        string $method,
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
        int $maxBytes,
    ): HttpTransportResponse {
        return $this->doSend($method, $url, $host, $ip, $headers, $body, $connectTimeout, $totalTimeout, $maxBytes);
    }

    public function sendToStream(
        string $method,
        string $url,
        string $host,
        string $ip,
        array $headers,
        $sink,
        float $connectTimeout,
        float $totalTimeout,
        int $maxBytes,
    ): HttpTransportResponse {
        return $this->doSend($method, $url, $host, $ip, $headers, '', $connectTimeout, $totalTimeout, $maxBytes, $sink);
    }

    /**
     * @param array<string,string> $headers
     * @param resource|null        $sink    非 null 时响应体写进这个流，返回值的 `body` 为空串
     */
    private function doSend(
        string $method,
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
        int $maxBytes,
        $sink = null,
    ): HttpTransportResponse {
        if ($method === '') {
            throw NetworkException::connectionFailed($url, (string) lang('http.empty_method'));
        }

        $parts  = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
        $port   = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $ch = curl_init($url);
        if ($ch === false) {
            throw NetworkException::connectionFailed($url, (string) lang('http.init_failed'));
        }

        $responseBody    = '';
        $received        = 0;
        $truncated       = false;
        $responseHeaders = [];

        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $options = [
            CURLOPT_RESOLVE           => [sprintf('%s:%d:%s', $host, $port, $this->curlResolveIp($ip))],
            CURLOPT_CUSTOMREQUEST     => $method,
            CURLOPT_HTTPHEADER        => $headerLines,
            CURLOPT_CONNECTTIMEOUT_MS => (int) round($connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS        => (int) round($totalTimeout * 1000),
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER    => $this->verifyTls,
            CURLOPT_SSL_VERIFYHOST    => $this->verifyTls ? 2 : 0,
            CURLOPT_HEADER            => false,
            CURLOPT_RETURNTRANSFER    => false,
            CURLOPT_WRITEFUNCTION     => function (CurlHandle $ch, string $chunk) use (&$responseBody, &$received, &$truncated, $maxBytes, $sink): int {
                if ($truncated) {
                    return 0;
                }

                $received += strlen($chunk);
                if ($received > $maxBytes) {
                    $truncated = true;

                    return 0;
                }
                if ($sink === null) {
                    $responseBody .= $chunk;
                } elseif (fwrite($sink, $chunk) !== strlen($chunk)) {
                    return 0;
                }

                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => function (CurlHandle $ch, string $line) use (&$responseHeaders): int {
                $trimmed = trim($line);
                if ($trimmed !== '' && str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $name           = strtolower(trim($name));
                    // 同名头后者覆盖前者；只有 Set-Cookie 一次响应常有多条且各不相同，用换行拼起来全部保留
                    $responseHeaders[$name] = $name === 'set-cookie' && isset($responseHeaders[$name])
                        ? $responseHeaders[$name] . "\n" . trim($value)
                        : trim($value);
                }

                return strlen($line);
            },
        ];

        // 只有真的带请求体时才设置 CURLOPT_POSTFIELDS——curl 一旦设置该项，
        // 即便传空字符串也会强制把请求方法改写成 POST，GET 调用（`$body`
        // 恒为 `''`）绝不能触碰这个选项。
        if ($body !== '') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        curl_setopt_array($ch, $options);

        curl_exec($ch);
        $errno  = curl_errno($ch);
        $error  = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($truncated) {
            // 由 CURLOPT_WRITEFUNCTION 主动中止（返回 0），curl 会报
            // CURLE_WRITE_ERROR，这是预期行为，不当作传输错误上抛。
        } elseif ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw NetworkException::timeout($url);
        } elseif ($errno !== 0) {
            throw NetworkException::connectionFailed($url, $error !== '' ? $error : ('curl errno ' . $errno));
        }

        return new HttpTransportResponse($status, $responseHeaders, $responseBody, $truncated);
    }

    /** CURLOPT_RESOLVE 对 IPv6 字面量要求带方括号。 */
    private function curlResolveIp(string $ip): string
    {
        return str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    }
}
