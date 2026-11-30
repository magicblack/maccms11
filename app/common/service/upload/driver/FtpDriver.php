<?php

declare(strict_types=1);

namespace app\common\service\upload\driver;

use app\common\service\ConfigService;

/**
 * FTP 上传驱动：登录后进入 `api_ftp_path`，逐级建目录，把文件按
 * 上传 key 写上去，返回 `api_ftp_url . '/' . key`。
 *
 * 走 libcurl 的 ftp 协议，不用 PHP `ftp` 扩展（部署镜像与测试镜像都没装，libcurl 都带 ftp）。被动模式、二进制传输，同 v10 `ftp_pasv=1`、`FTP_BINARY`。
 * 超时：建连阶段（含问候与登录）{@see self::CONNECT_TIMEOUT} 秒；连续 {@see self::LOW_SPEED_TIME} 秒低于 {@see self::LOW_SPEED_LIMIT} 字节/秒即中止；
 * 总上限 {@see self::TOTAL_TIMEOUT} 秒（v10 30 秒连接超时；v11 在请求内同步推送，建连收紧到 5 秒）。
 *
 * 失败一律返回 null（v10 不看 `put` 结果照样返回 FTP 地址，页面显示坏图，偏离类别 3），由 `UploadService::publish()` 回落对象存储并记日志。
 */
final class FtpDriver implements UploadDriverInterface
{
    private const CONNECT_TIMEOUT = 5;

    private const LOW_SPEED_LIMIT = 1024;

    private const LOW_SPEED_TIME = 10;

    private const TOTAL_TIMEOUT = 120;

    /** 主机名、IPv4 或方括号 IPv6；挡住 `user@host`、`host/path` 一类会改变 URL 含义的写法。 */
    private const HOST_PATTERN = '/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)*|\[[0-9A-Fa-f:.]+\])$/';

    public function __construct(private readonly ConfigService $configService)
    {
    }

    public function submit(string $key, string $bytes, string $mime): ?string
    {
        $config = $this->configService->get('upload');
        $host   = trim((string) $config['api_ftp_host']);
        $base   = (string) $config['api_ftp_url'];
        if ($host === '' || preg_match(self::HOST_PATTERN, $host) !== 1 || preg_match('#^https?://#i', $base) !== 1) {
            return null;
        }

        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            return null;
        }
        fwrite($stream, $bytes);
        rewind($stream);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => 'ftp://' . $host . ':' . (int) $config['api_ftp_port'] . '/' . self::remotePath((string) $config['api_ftp_path'], $key),
            CURLOPT_USERPWD        => (string) $config['api_ftp_user'] . ':' . (string) $config['api_ftp_pwd'],
            CURLOPT_PROTOCOLS      => CURLPROTO_FTP,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_UPLOAD         => true,
            CURLOPT_INFILE         => $stream,
            CURLOPT_INFILESIZE     => strlen($bytes),
            CURLOPT_TRANSFERTEXT   => false,
            // 逐级建目录（CWD 失败就 MKD 再 CWD），同 v10 `Ftp::mkdirs()`
            CURLOPT_FTP_CREATE_MISSING_DIRS => true,
            CURLOPT_CONNECTTIMEOUT          => self::CONNECT_TIMEOUT,
            CURLOPT_LOW_SPEED_LIMIT         => self::LOW_SPEED_LIMIT,
            CURLOPT_LOW_SPEED_TIME          => self::LOW_SPEED_TIME,
            CURLOPT_TIMEOUT                 => self::TOTAL_TIMEOUT,
            CURLOPT_RETURNTRANSFER          => true,
        ]);
        $ok = curl_exec($ch) !== false && curl_errno($ch) === 0;
        curl_close($ch);
        fclose($stream);

        return $ok ? $base . '/' . $key : null;
    }

    /**
     * `path` + key 的 URL 路径部分，每段单独编码。`path` 以 `/` 开头时首段写 `%2F`（curl 从根目录起算），否则相对登录目录，同 v10 `chdir(path)`。
     */
    private static function remotePath(string $path, string $key): string
    {
        $segments = array_values(array_filter(
            explode('/', str_replace('\\', '/', trim($path) . '/' . $key)),
            static fn (string $s): bool => $s !== '' && $s !== '.',
        ));
        $encoded = implode('/', array_map('rawurlencode', $segments));

        return str_starts_with(trim($path), '/') ? '%2F' . $encoded : $encoded;
    }
}
