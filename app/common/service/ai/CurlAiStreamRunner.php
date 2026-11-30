<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\service\http\NetworkException;
use CurlHandle;
use Throwable;

/**
 * 流式 POST 的 curl 实现，由 `CurlAiTransport::stream()` 在测试环境护栏之后调用；本类不读环境、
 * 不在容器里绑定，测试直接构造它对 127.0.0.1 的假上游验证空闲上限（`tests/Unit/Ai/CurlAiStreamIdleTimeoutTest.php`）。
 *
 * 两个时间上限：整体墙钟（`CURLOPT_TIMEOUT_MS`）与空闲（两次收到响应体数据之间，含首字节之前）。空闲上限靠
 * `CURLOPT_XFERINFOFUNCTION` 实现——libcurl 在传输停滞时也会周期性（约每秒）回调它，返回非 0 即中止；
 * `CURLOPT_LOW_SPEED_TIME` 只有整秒精度且按平均速率判断，不用它。上游「建连成功但不响应」（`docker pause`）时，
 * 只有这一行能让调用在空闲上限内返回，否则要等满整体上限。
 *
 * 连接钉在调用方已做过 SSRF 校验的 IP 上（`CURLOPT_RESOLVE`）、不跟随重定向，同 `CurlAiTransport::send()`。
 */
final class CurlAiStreamRunner
{
    /**
     * @param array<string,string>   $headers
     * @param callable(string): void $onChunk
     *
     * @throws NetworkException
     */
    public function run(
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
        float $idleTimeout,
        callable $onChunk,
        int $maxResponseBytes,
    ): int {
        $parts  = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
        $port   = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        $ch = curl_init($url);
        if ($ch === false) {
            throw NetworkException::connectionFailed($url, '无法初始化 HTTP 请求');
        }

        $headerLines = ['Accept: text/event-stream'];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $lastDataAt    = microtime(true);
        $received      = 0;
        $idleExceeded  = false;
        $tooLarge      = false;
        $callbackError = null;

        curl_setopt_array($ch, [
            CURLOPT_RESOLVE           => [sprintf('%s:%d:%s', $host, $port, str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
            CURLOPT_CUSTOMREQUEST     => 'POST',
            CURLOPT_POSTFIELDS        => $body,
            CURLOPT_HTTPHEADER        => $headerLines,
            CURLOPT_CONNECTTIMEOUT_MS => (int) round($connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS        => (int) round($totalTimeout * 1000),
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADER            => false,
            CURLOPT_RETURNTRANSFER    => false,
            CURLOPT_NOPROGRESS        => false,
            CURLOPT_XFERINFOFUNCTION  => static function () use (&$lastDataAt, &$idleExceeded, $idleTimeout): int {
                if (microtime(true) - $lastDataAt > $idleTimeout) {
                    $idleExceeded = true;

                    return 1;
                }

                return 0;
            },
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $ch, string $chunk) use (&$lastDataAt, &$received, &$tooLarge, &$callbackError, $onChunk, $maxResponseBytes): int {
                $lastDataAt = microtime(true);
                $received += strlen($chunk);
                if ($received > $maxResponseBytes) {
                    $tooLarge = true;

                    return 0;
                }
                // 4xx/5xx 的响应体是 JSON 错误对象而不是事件流，不交给解析器；状态码由调用方判定。
                if ((int) curl_getinfo($ch, CURLINFO_HTTP_CODE) >= 400) {
                    return strlen($chunk);
                }
                try {
                    $onChunk($chunk);
                } catch (Throwable $e) {
                    $callbackError = $e;

                    return 0;
                }

                return strlen($chunk);
            },
        ]);

        curl_exec($ch);
        $errno  = curl_errno($ch);
        $error  = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($callbackError !== null) {
            throw $callbackError;
        }
        if ($tooLarge) {
            throw NetworkException::connectionFailed($url, 'AI 流式响应超过上限');
        }
        if ($idleExceeded || $errno === CURLE_OPERATION_TIMEDOUT) {
            throw NetworkException::timeout($url);
        }
        if ($errno !== 0) {
            throw NetworkException::connectionFailed($url, $error !== '' ? $error : ('curl errno ' . $errno));
        }

        return $status;
    }
}
