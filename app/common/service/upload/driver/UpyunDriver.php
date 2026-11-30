<?php

declare(strict_types=1);

namespace app\common\service\upload\driver;

use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use Throwable;

/**
 * 又拍云上传驱动：REST API `PUT /<bucket>/<key>`，返回
 * `api_upyun_url . '/' . key`。
 *
 * 不引入 SDK，算法照 v10 SDK 源码（与又拍云文档「REST API 认证」一致）：`Date` 为 GMT RFC1123；
 * `Authorization: UPYUN <操作员>:base64(hmac_sha1("PUT&<URI 路径>&<Date>", md5(密码)))`（`Signature::getHeaderSign()`/`getBodySignature()`，
 * `Config::setOperatorPassword()` 存的就是 `md5(密码)`）。接入点 `v0.api.upyun.com`（SDK `ED_AUTO`）。
 *
 * 偏离：https（SDK 默认 http）；大于 30 MB 也单次 PUT（SDK 走断点续传）；超时建连 5 秒、总 120 秒（SDK 60 秒）；失败返回 null（v10 不看
 * 结果），由 `UploadService::publish()` 回落对象存储。HTTP 走 `SafeHttpClient`。
 */
final class UpyunDriver implements UploadDriverInterface
{
    public const ENDPOINT = 'https://v0.api.upyun.com';

    public const CONNECT_TIMEOUT = 5.0;

    public const TOTAL_TIMEOUT = 120.0;

    /** 又拍云服务名：小写字母、数字、连字符（拼进请求路径，挡住 `/`、`..` 之类）。 */
    private const BUCKET_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SafeHttpClient $http,
    ) {
    }

    public function submit(string $key, string $bytes, string $mime): ?string
    {
        $config   = $this->configService->get('upload');
        $bucket   = (string) $config['api_upyun_bucket'];
        $operator = (string) $config['api_upyun_username'];
        $password = (string) $config['api_upyun_pwd'];
        $base     = (string) $config['api_upyun_url'];
        if (preg_match(self::BUCKET_PATTERN, $bucket) !== 1 || $operator === '' || $password === '' || preg_match('#^https?://#i', $base) !== 1) {
            return null;
        }

        $path = '/' . $bucket . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $date = gmdate('D, d M Y H:i:s \G\M\T');

        try {
            $response = $this->http->put(self::ENDPOINT . $path, $bytes, [
                'Authorization' => self::authorization($operator, $password, 'PUT', $path, $date),
                'Date'          => $date,
                'Content-Type'  => $mime === '' ? 'application/octet-stream' : $mime,
            ], SafeHttpClient::MAX_PAGE_BYTES, self::CONNECT_TIMEOUT, self::TOTAL_TIMEOUT);
        } catch (Throwable) {
            return null;
        }

        return $response->status >= 200 && $response->status < 300 ? $base . '/' . $key : null;
    }

    /** 同 v10 SDK `Signature::getBodySignature()`（无 policy、无 Content-MD5）。 */
    public static function authorization(string $operator, string $password, string $method, string $path, string $date): string
    {
        return 'UPYUN ' . $operator . ':' . base64_encode(hash_hmac('sha1', $method . '&' . $path . '&' . $date, md5($password), true));
    }
}
