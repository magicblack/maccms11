<?php

declare(strict_types=1);

namespace app\common\service\upload\driver;

use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use Throwable;

/**
 * 七牛云上传驱动：生成上传凭证，查出该空间的上传域名，
 * 表单上传到同名 key，返回 `api_qiniu_url . '/' . key`。
 *
 * 不引入 SDK，算法照 v10 SDK 源码（与七牛文档「上传凭证」一致）：
 * - 凭证：putPolicy `{returnBody, scope: "<bucket>:<key>", deadline}` → `encodedPolicy = urlsafe_base64(json)` →
 *   `<ak>:urlsafe_base64(hmac_sha1(encodedPolicy, sk)):encodedPolicy`（`Auth::uploadToken()`/`sign()`/`signWithData()`）；
 * - 上传域名：`GET https://uc.qbox.me/v2/query?ak=&bucket=` 取 `up.src.main[0]`（`Zone::queryZone()`）；
 * - 表单：`token`、`key`、`crc32`、文件字段 `file`（`FormUploader::put()`）。
 *
 * 偏离：上传走 https（SDK 默认 http）；大于 4 MB 也用表单上传（SDK 走分片，七牛表单上传单文件上限 1 GB，v11 上传上限 100 MB）；
 * 失败返回 null（v10 不看结果照样返回地址），由 `UploadService::publish()` 回落对象存储。HTTP 一律走 `SafeHttpClient`。
 */
final class QiniuDriver implements UploadDriverInterface
{
    public const UC_HOST = 'https://uc.qbox.me';

    public const QUERY_CONNECT_TIMEOUT = 5.0;

    public const QUERY_TOTAL_TIMEOUT = 10.0;

    public const UPLOAD_CONNECT_TIMEOUT = 5.0;

    public const UPLOAD_TOTAL_TIMEOUT = 120.0;

    /** 凭证有效期，同 v10 `$expires = 3600`。 */
    private const TOKEN_EXPIRES = 3600;

    /** v10 `Qiniu.php:23` 的 returnBody，原样保留。 */
    private const RETURN_BODY = '{"newName":"$(key)","hash":"$(etag)","fsize":$(fsize),"bucket":"$(bucket)","oldName":"$(fname)","width":"$(imageInfo.width)","height":"$(imageInfo.height)"}';

    private const HOST_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)+$/';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SafeHttpClient $http,
    ) {
    }

    public function submit(string $key, string $bytes, string $mime): ?string
    {
        $config = $this->configService->get('upload');
        $bucket = (string) $config['api_qiniu_bucket'];
        $ak     = (string) $config['api_qiniu_accesskey'];
        $sk     = (string) $config['api_qiniu_secretkey'];
        $base   = (string) $config['api_qiniu_url'];
        if ($bucket === '' || $ak === '' || $sk === '' || preg_match('#^https?://#i', $base) !== 1) {
            return null;
        }

        try {
            $upHost = $this->upHost($ak, $bucket);
            if ($upHost === null) {
                return null;
            }

            $boundary = 'i703' . bin2hex(random_bytes(12));
            $body     = self::multipart($boundary, [
                'token' => self::uploadToken($ak, $sk, $bucket, $key),
                'key'   => $key,
                'crc32' => sprintf('%u', crc32($bytes)),
            ], basename($key), $mime === '' ? 'application/octet-stream' : $mime, $bytes);

            $response = $this->http->post(
                'https://' . $upHost . '/',
                $body,
                ['Content-Type' => 'multipart/form-data; boundary=' . $boundary],
                SafeHttpClient::MAX_PAGE_BYTES,
                self::UPLOAD_CONNECT_TIMEOUT,
                self::UPLOAD_TOTAL_TIMEOUT,
            );
        } catch (Throwable) {
            return null;
        }

        $result = json_decode($response->body, true);
        if ($response->status !== 200 || !is_array($result) || ($result['newName'] ?? $result['key'] ?? null) !== $key) {
            return null;
        }

        return $base . '/' . $key;
    }

    /** 上传凭证，同 v10 SDK `Auth::uploadToken()`。 */
    public static function uploadToken(string $ak, string $sk, string $bucket, string $key): string
    {
        $policy  = (string) json_encode(['returnBody' => self::RETURN_BODY, 'scope' => $bucket . ':' . $key, 'deadline' => time() + self::TOKEN_EXPIRES]);
        $encoded = self::urlSafeBase64($policy);

        return $ak . ':' . self::urlSafeBase64(hash_hmac('sha1', $encoded, $sk, true)) . ':' . $encoded;
    }

    private static function urlSafeBase64(string $data): string
    {
        return strtr(base64_encode($data), '+/', '-_');
    }

    /** 该空间的上传域名（v10 SDK `Zone::queryZone()` 的 `up.src.main[0]`）；查不到或不是主机名形态返回 null。 */
    private function upHost(string $ak, string $bucket): ?string
    {
        $response = $this->http->get(
            self::UC_HOST . '/v2/query?ak=' . rawurlencode($ak) . '&bucket=' . rawurlencode($bucket),
            SafeHttpClient::MAX_PAGE_BYTES,
            [],
            self::QUERY_CONNECT_TIMEOUT,
            self::QUERY_TOTAL_TIMEOUT,
            false,
        );
        $zone = json_decode($response->body, true);
        $host = is_array($zone) ? ($zone['up']['src']['main'][0] ?? null) : null;

        return is_string($host) && preg_match(self::HOST_PATTERN, $host) === 1 ? $host : null;
    }

    /** @param array<string, string> $fields */
    private static function multipart(string $boundary, array $fields, string $filename, string $mime, string $bytes): string
    {
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"" . addcslashes($filename, "\"\\") . "\"\r\n"
            . "Content-Type: {$mime}\r\n\r\n{$bytes}\r\n--{$boundary}--\r\n";

        return $body;
    }
}
