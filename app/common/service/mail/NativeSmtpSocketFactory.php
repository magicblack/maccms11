<?php

declare(strict_types=1);

namespace app\common\service\mail;

use app\common\service\http\NetworkException;

/**
 * `SmtpSocketFactoryInterface` 生产实现（阶段 10「通知体系」计划任务包
 * 10B「邮件通道」，独立审核 P0-2 返工新增）：真正的 `stream_socket_client()`
 * 连接，钉死在调用方已校验过的 IP 上（见接口文档「连接目标」段落）。
 *
 * **测试环境护栏**：`connect()` 第一件事是检查 `app_env`，等于 `testing`
 * 就立即抛 `MailTestEnvironmentBlockedException`，绝不会往下走到
 * `stream_socket_client()`——这是「测试绝不真连外部 SMTP」的最后一道
 * 防线：就算测试代码忘了把 `SmtpMailer` 的依赖换成假实现，本类也会拒绝
 * 真的发起连接。`app_env` 读取用 ThinkPHP 原生的 `App::env`（`docker/
 * test/compose.yml` 里 `PHP_APP_ENV=testing` 落到这个配置键，同
 * `tests/Pest.php` `isTestEnvironment()` 用的是同一份框架机制，不是测试
 * 专用的假途径）。用全局 `app()` 而不是构造器注入 `App`——本类要能作为
 * `SmtpMailer` 构造器参数的默认值表达式（`new NativeSmtpSocketFactory()`），
 * PHP 8.1 "new in initializers" 只接受常量表达式作为默认值的构造参数，
 * 传不了 `app()` 这种函数调用结果。
 */
final class NativeSmtpSocketFactory implements SmtpSocketFactoryInterface
{
    private const CONNECT_TIMEOUT_SECONDS = 10.0;

    public function connect(string $scheme, string $connectIp, int $port, string $sniHost): mixed
    {
        if ((string) app()->env->get('app_env') === 'testing') {
            throw new MailTestEnvironmentBlockedException();
        }

        $remote = sprintf('%s://%s:%d', $scheme, $this->formatConnectAddress($connectIp), $port);

        // TLS 证书校验仍然按原始域名走（`peer_name`/`SNI_server_name`），
        // 即便连接目标是已校验过的 IP——两者分别对应"连去哪"和"证书应该
        // 认哪个域名"，缺一不可。这个 context 会一路带到调用方后续的
        // `stream_socket_enable_crypto()`（STARTTLS 场景）：操作的是同一个
        // `$stream` 资源，复用同一个 context，不需要重新构造。做法照抄
        // `app\common\service\http\CurlHttpTransport`（`CURLOPT_RESOLVE`
        // 把连接钉在校验过的 IP，Host/SNI 仍用原始域名）。
        $context = stream_context_create([
            'ssl' => [
                'peer_name'        => $sniHost,
                'SNI_enabled'      => true,
                'SNI_server_name'  => $sniHost,
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);

        $stream = @stream_socket_client($remote, $errno, $errstr, self::CONNECT_TIMEOUT_SECONDS, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            $errstr = (string) $errstr;
            throw NetworkException::connectionFailed($sniHost, $errstr !== '' ? $errstr : ('errno=' . $errno));
        }

        return $stream;
    }

    /** `stream_socket_client()` 的 URI 形式要求 IPv6 字面量带方括号。 */
    private function formatConnectAddress(string $ip): string
    {
        return str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    }
}
