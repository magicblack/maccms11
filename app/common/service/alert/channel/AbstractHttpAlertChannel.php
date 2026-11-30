<?php

declare(strict_types=1);

namespace app\common\service\alert\channel;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\http\SafeHttpClient;
use app\common\service\http\SafeHttpResponse;
use Throwable;

/**
 * 外部 HTTP 渠道共用的出站与错误归类。子类只负责拼 URL / 请求体 / 判定响应。
 */
abstract class AbstractHttpAlertChannel implements AlertChannelDriverInterface
{
    /** 响应体上限：渠道响应都是几十字节的小 JSON，64 KiB 绰绰有余，防止对端返回超大响应。 */
    private const MAX_RESPONSE_BYTES = 65536;

    /**
     * @param array<string, mixed> $config `ConfigService::get('monitor')` 的完整返回值
     */
    public function __construct(
        protected readonly array $config,
        protected readonly SafeHttpClient $http,
    ) {
    }

    /**
     * POST 并把异常归一为 reason。成功（2xx）返回响应，失败返回 reason 字符串。
     * POST 不跟随重定向（`SafeHttpClient::post()`），3xx 原样返回——渠道地址配成会重定向的地址属配置错误，按 `client_error` 处理。
     *
     * @param array<string, string> $headers
     */
    protected function post(string $url, string $body, array $headers): SafeHttpResponse|string
    {
        try {
            $response = $this->http->post($url, $body, $headers, self::MAX_RESPONSE_BYTES, self::CONNECT_TIMEOUT, self::TOTAL_TIMEOUT);
        } catch (BlockedUrlException) {
            return 'host_blocked';
        } catch (NetworkException $e) {
            return self::reasonForKind($e->kind);
        } catch (ResponseTooLargeException) {
            return 'server_error';
        } catch (Throwable) {
            return 'connection_failed';
        }

        if ($response->status < 200 || $response->status >= 300) {
            return 'client_error';
        }

        return $response;
    }

    /**
     * @return array{ok: bool, reason: string}
     */
    protected static function fail(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }

    /**
     * @return array{ok: bool, reason: string}
     */
    protected static function success(): array
    {
        return ['ok' => true, 'reason' => 'ok'];
    }

    /**
     * 钉钉 / 企业微信：HTTP 2xx 之后还要看响应 JSON 的 `errcode`。非 JSON 或缺 `errcode` 视为对端异常（`server_error`），
     * `errcode != 0` 视为请求被拒（`client_error`）；上游 `errmsg` 一律不带出。
     *
     * @return array{ok: bool, reason: string}
     */
    protected static function judgeErrcode(SafeHttpResponse $response): array
    {
        $data = json_decode($response->body, true);
        if (!is_array($data) || !array_key_exists('errcode', $data)) {
            return self::fail('server_error');
        }

        return (int) $data['errcode'] === 0 ? self::success() : self::fail('client_error');
    }

    protected static function reasonForKind(NetworkErrorKind $kind): string
    {
        return match ($kind) {
            NetworkErrorKind::Timeout          => 'timeout',
            NetworkErrorKind::ClientError      => 'client_error',
            NetworkErrorKind::ServerError      => 'server_error',
            NetworkErrorKind::ConnectionFailed => 'connection_failed',
        };
    }

    protected function configString(string $key): string
    {
        return trim((string) ($this->config[$key] ?? ''));
    }
}
