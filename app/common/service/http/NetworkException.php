<?php

declare(strict_types=1);

namespace app\common\service\http;

use RuntimeException;
use Throwable;

/**
 * SafeHttpClient 的网络层错误，按 NetworkErrorKind 分类（阶段 8「采集与数据
 * 交换」计划 8A，v11 取舍 3/4）。区别于 BlockedUrlException（出站安全拦截，
 * 请求根本不会发出）与 ResponseTooLargeException（响应体超限）——本类覆盖
 * "请求确实发出去了，但没能拿到可用响应"的场景。
 *
 * ：消息里的地址先经 `CredentialMask` 打码——消息会被各调用方原样写进库与日志，查询串里的
 * appkey/token 等凭据不能以明文出现。
 */
final class NetworkException extends RuntimeException
{
    public function __construct(
        public readonly NetworkErrorKind $kind,
        string $message,
        public readonly ?int $statusCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function timeout(string $url, ?Throwable $previous = null): self
    {
        return new self(NetworkErrorKind::Timeout, (string) lang('http.timeout', ['url' => CredentialMask::mask($url)]), null, $previous);
    }

    public static function clientError(string $url, int $statusCode): self
    {
        return new self(NetworkErrorKind::ClientError, (string) lang('http.client_error', ['status' => $statusCode, 'url' => CredentialMask::mask($url)]), $statusCode);
    }

    public static function serverError(string $url, int $statusCode): self
    {
        return new self(NetworkErrorKind::ServerError, (string) lang('http.server_error', ['status' => $statusCode, 'url' => CredentialMask::mask($url)]), $statusCode);
    }

    public static function connectionFailed(string $url, string $reason, ?Throwable $previous = null): self
    {
        return new self(NetworkErrorKind::ConnectionFailed, (string) lang('http.connection_failed', ['reason' => CredentialMask::mask($reason), 'url' => CredentialMask::mask($url)]), null, $previous);
    }
}
