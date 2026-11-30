<?php

declare(strict_types=1);

namespace app\common\service\mail;

use app\common\service\http\NetworkException;

/**
 * SMTP 生产实现（阶段 10「通知体系」计划任务包 10B，v11 取舍 6：「邮件
 * 默认驱动 SMTP……直接 SMTP over TLS」）。用 PHP 内置 `stream_socket_client()`
 * 手写协议对话，**不引入 composer 依赖**（`symfony/mailer`/`phpmailer` 等
 * 均未引入——见交付报告「设计取舍」：SMTP 协议本身不复杂，内置流函数
 * 完全够用，没有必要为此新增一个需要长期跟随升级的第三方依赖）。
 *
 * **测试环境护栏**：底层连接建立这一步交给 `SmtpSocketFactoryInterface`
 * （独立审核 P0-2 返工：原来直接写在本类 `send()` 开头，现在挪到默认实现
 * `NativeSmtpSocketFactory::connect()` 里，见该类文档）——「测试绝不真连
 * 外部 SMTP」的最后一道防线仍然生效，且本类的构造器默认值就是那个生产
 * 实现，不需要调用方显式接线。
 *
 * SSRF 地址校验**不**在本类里做——那是 `MailService::deliver()`/
 * `testConnection()` 在调用 `MailerInterface::send()` 之前统一做的一步
 * （对所有驱动一视同仁，不是 SMTP 特有的协议细节），见该方法文档。
 *
 * **连接钉死在已校验的 IP 上**（独立审核 10B P0-2 返工）：真正的连接目标
 * 是 `$config->connectIp`（`MailHostGuard::assertAllowedForSend()` 校验过
 * 的那个 IP），不是再对 `$config->host` 做一次独立 DNS 解析——否则校验
 * 完成到真正连接之间，攻击者控制的权威 DNS 完全可以把同一个主机名答成
 * 另一个地址（DNS rebinding / TOCTOU），SSRF 校验就形同虚设。
 * `$config->host` 只用于 TLS SNI，具体钉 IP 的逻辑在
 * `SmtpSocketFactoryInterface::connect()` 里，见该接口文档。
 */
final class SmtpMailer implements MailerInterface
{
    private const IO_TIMEOUT_SECONDS = 15;

    public function __construct(private readonly SmtpSocketFactoryInterface $socketFactory = new NativeSmtpSocketFactory())
    {
    }

    public function send(MailerConfig $config, MailMessage $message): void
    {
        $scheme = $config->encryption === 'ssl' ? 'ssl' : 'tcp';
        $stream = $this->socketFactory->connect($scheme, $config->connectIp, $config->port, $config->host);

        stream_set_timeout($stream, self::IO_TIMEOUT_SECONDS);

        try {
            $this->expect($stream, $config->host, [220]);
            $caps = $this->ehlo($stream, $config->host);

            // ：`tls` 强制 STARTTLS；`auto` 照 v10 PHPMailer `SMTPAutoTLS`（`PHPMailer.php:1893`），
            // 服务器 EHLO 宣告了 STARTTLS 才升级，否则明文继续。
            if ($config->encryption === 'tls' || ($config->encryption === 'auto' && array_key_exists('STARTTLS', $caps))) {
                $this->command($stream, $config->host, 'STARTTLS', [220]);
                if (@stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw NetworkException::connectionFailed($config->host, 'STARTTLS 协商失败');
                }
                $caps = $this->ehlo($stream, $config->host);
            }

            if ($config->username !== '') {
                $this->authenticate($stream, $config, $caps);
            }

            $this->command($stream, $config->host, 'MAIL FROM:<' . $config->fromAddress . '>', [250]);
            $this->command($stream, $config->host, 'RCPT TO:<' . $message->to . '>', [250, 251]);
            $this->command($stream, $config->host, 'DATA', [354]);

            $payload = $this->buildPayload($config, $message);
            $this->rawWrite($stream, $config->host, $payload . "\r\n.\r\n");
            $this->expect($stream, $config->host, [250]);

            $this->command($stream, $config->host, 'QUIT', [221]);
        } finally {
            fclose($stream);
        }
    }

    /**
     * 发 EHLO，返回服务器宣告的扩展：键为大写扩展名，值为其参数（如 `AUTH` => `['LOGIN', 'PLAIN']`）。
     *
     * @param resource $stream
     *
     * @return array<string, list<string>>
     */
    private function ehlo($stream, string $host): array
    {
        $lines = $this->command($stream, $host, 'EHLO ' . (gethostname() !== false ? gethostname() : 'localhost'), [250]);

        $caps = [];
        foreach (array_slice($lines, 1) as $line) {
            $parts = preg_split('/[\s=]+/', strtoupper(trim(substr($line, 4)))) ?: [];
            $name  = (string) array_shift($parts);
            if ($name !== '') {
                $caps[$name] = array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
            }
        }

        return $caps;
    }

    /**
     * 认证方式照 v10 PHPMailer `SMTP::authenticate()`（`extend/phpmailer/src/SMTP.php:461`）：服务器宣告了 AUTH 时
     * 按 CRAM-MD5 > LOGIN > PLAIN 取第一个它支持的，都不支持即失败；未宣告 AUTH 时用 LOGIN（v11 既有行为）。
     *
     * @param resource                    $stream
     * @param array<string, list<string>> $caps
     */
    private function authenticate($stream, MailerConfig $config, array $caps): void
    {
        $host   = $config->host;
        $method = 'LOGIN';
        if (array_key_exists('AUTH', $caps)) {
            $method = null;
            foreach (['CRAM-MD5', 'LOGIN', 'PLAIN'] as $candidate) {
                if (in_array($candidate, $caps['AUTH'], true)) {
                    $method = $candidate;
                    break;
                }
            }
            if ($method === null) {
                throw NetworkException::clientError($host . '（服务器宣告的认证方式都不受支持：' . implode(' ', $caps['AUTH']) . '）', 504);
            }
        }

        switch ($method) {
            case 'CRAM-MD5':
                $reply     = $this->command($stream, $host, 'AUTH CRAM-MD5', [334]);
                $challenge = (string) base64_decode(substr((string) end($reply), 4), true);
                $this->command($stream, $host, base64_encode($config->username . ' ' . hash_hmac('md5', $challenge, $config->password)), [235]);
                break;
            case 'PLAIN':
                $this->command($stream, $host, 'AUTH PLAIN', [334]);
                $this->command($stream, $host, base64_encode("\0" . $config->username . "\0" . $config->password), [235]);
                break;
            default:
                $this->command($stream, $host, 'AUTH LOGIN', [334]);
                $this->command($stream, $host, base64_encode($config->username), [334]);
                $this->command($stream, $host, base64_encode($config->password), [235]);
        }
    }

    /**
     * @param resource $stream
     * @param list<int> $expectedCodes
     *
     * @return list<string> 应答的全部行（去掉行尾 CRLF）
     */
    private function command($stream, string $host, string $line, array $expectedCodes): array
    {
        $this->rawWrite($stream, $host, $line . "\r\n");

        return $this->expect($stream, $host, $expectedCodes);
    }

    /**
     * @param resource $stream
     */
    private function rawWrite($stream, string $host, string $data): void
    {
        if (@fwrite($stream, $data) === false) {
            throw NetworkException::connectionFailed($host, '写入 SMTP 连接失败');
        }
    }

    /**
     * 读一个 SMTP 应答（可能是多行，`250-` 前缀表示后面还有续行，直到
     * `250 ` 这样第 4 个字符是空格的那一行才是结束）。3 位数字状态码不在
     * `$expectedCodes` 内一律判定为客户端错误（不可重试，同 SMTP 语义里
     * 「4xx 临时失败/5xx 永久失败」都不是"我方网络层问题"）——TLS 协商前
     * 拿到的错误码另按连接失败处理，见调用点。
     *
     * @param resource $stream
     * @param list<int> $expectedCodes
     *
     * @return list<string> 应答的全部行（去掉行尾 CRLF）
     */
    private function expect($stream, string $host, array $expectedCodes): array
    {
        $lastCode = 0;
        $lastText = '';
        $lines    = [];

        do {
            $line = fgets($stream, 512);
            if ($line === false) {
                $meta = stream_get_meta_data($stream);
                if ($meta['timed_out']) {
                    throw NetworkException::timeout($host);
                }

                throw NetworkException::connectionFailed($host, 'SMTP 连接被对端关闭');
            }

            $lastCode  = (int) substr($line, 0, 3);
            $lastText  = trim($line);
            $lines[]   = rtrim($line, "\r\n");
            $continues = strlen($line) > 3 && $line[3] === '-';
        } while ($continues);

        if (!in_array($lastCode, $expectedCodes, true)) {
            if ($lastCode >= 400 && $lastCode < 500) {
                throw NetworkException::serverError($host . '（' . $lastText . '）', $lastCode);
            }

            throw NetworkException::clientError($host . '（' . $lastText . '）', $lastCode !== 0 ? $lastCode : 500);
        }

        return $lines;
    }

    private function buildPayload(MailerConfig $config, MailMessage $message): string
    {
        $fromHeader = $config->fromName !== ''
            ? $this->encodeHeaderWord($config->fromName) . ' <' . $config->fromAddress . '>'
            : $config->fromAddress;

        $headers = [
            'From: ' . $fromHeader,
            'To: <' . $message->to . '>',
            'Subject: ' . $this->encodeHeaderWord($message->subject),
            'Date: ' . date('r'),
            'MIME-Version: 1.0',
        ];

        // 各部分一律 base64：编码后不会出现单独一行的 `.`，不需要 dot-stuffing。
        if ($message->html === null) {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: base64';

            return implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($message->body));
        }

        // ：v10 `isHTML(true)`；另附纯文本部分，不支持 HTML 的客户端也能读。
        $boundary  = '=_mac_' . bin2hex(random_bytes(12));
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        $parts     = '';
        foreach (['text/plain' => $message->body, 'text/html' => $message->html] as $type => $content) {
            $parts .= '--' . $boundary . "\r\n"
                . 'Content-Type: ' . $type . "; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($content));
        }

        return implode("\r\n", $headers) . "\r\n\r\n" . $parts . '--' . $boundary . "--\r\n";
    }

    /**
     * RFC 2047 编码：中文等非 ASCII 主题/发件人展示名不能直接放进邮件头。
     */
    private function encodeHeaderWord(string $value): string
    {
        if (preg_match('/^[\x20-\x7E]*$/', $value) === 1) {
            return $value;
        }

        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }
}
