<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\service\http\NetworkException;
use CurlHandle;

/**
 * 生产默认底层传输：curl（阶段 16「AI 与数据分析」计划任务包 16C）。同
 * `app\common\service\seo\CurlSeoPushTransport`/
 * `app\common\service\webpush\CurlPushTransport` 的既有做法——
 * `CURLOPT_RESOLVE` 把连接钉死在调用方已完成 SSRF 校验的 IP 上，避免 DNS
 * rebinding；不跟随重定向（AI 接口不应该重定向，跟随反而绕开了对新目标
 * 的 SSRF 校验）。
 *
 * **测试环境护栏**：`send()` 第一件事是检查 `app_env`，等于 `testing` 就
 * 立即抛 `AiTestEnvironmentBlockedException`，绝不会走到 `curl_exec()`
 * ——同 `app\common\service\mail\NativeSmtpSocketFactory` 的既定思路，
 * 是「测试绝不真调外部 AI」的最后一道防线：就算测试代码忘了把
 * `AiDriverInterface` 的绑定换成假实现，本类也会拒绝真的发起请求。
 * `app_env` 读取用 ThinkPHP 原生的 `App::env`（`docker/test/compose.yml`
 * 里 `PHP_APP_ENV=testing` 落到这个配置键，同 `tests/Pest.php`
 * `isTestEnvironment()` 用的是同一份框架机制，不是测试专用的假途径）。
 */
final class CurlAiTransport implements AiOutboundTransportInterface, AiStreamTransportInterface
{
    /** AI 响应体上限：1 MB（防御性——正常补全文本远小于此，防止服务商异常返回超大响应体）。 */
    public const MAX_RESPONSE_BYTES = 1024 * 1024;

    /**
     * @param int $maxResponseBytes 响应体读取上限；默认 1MB 不变。图片生成的 `b64_json`
     *                              响应动辄数 MB，由图片客户端显式放宽。
     */
    public function __construct(private readonly int $maxResponseBytes = self::MAX_RESPONSE_BYTES)
    {
    }

    public function send(
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
    ): AiHttpResponse {
        if ((string) app()->env->get('app_env') === 'testing') {
            throw new AiTestEnvironmentBlockedException();
        }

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
                if (strlen($responseBody) < $this->maxResponseBytes) {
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

        return new AiHttpResponse($status, $responseBody);
    }

    /**
     * 流式响应体累计上限：16 MB。每个增量 chunk 带 JSON 外壳，约 200 字节/token，
     * `max_output_tokens` 上限 32000 时约 6 MB，留出余量。
     */
    public const MAX_STREAM_BYTES = 16 * 1024 * 1024;

    /** ：测试环境护栏同 `send()`，之后交给 `CurlAiStreamRunner`。 */
    public function stream(
        string $url,
        string $host,
        string $ip,
        array $headers,
        string $body,
        float $connectTimeout,
        float $totalTimeout,
        float $idleTimeout,
        callable $onChunk,
    ): int {
        if ((string) app()->env->get('app_env') === 'testing') {
            throw new AiTestEnvironmentBlockedException();
        }

        return (new CurlAiStreamRunner())->run($url, $host, $ip, $headers, $body, $connectTimeout, $totalTimeout, $idleTimeout, $onChunk, self::MAX_STREAM_BYTES);
    }

    /** CURLOPT_RESOLVE 对 IPv6 字面量要求带方括号。 */
    private function curlResolveIp(string $ip): string
    {
        return str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    }
}
