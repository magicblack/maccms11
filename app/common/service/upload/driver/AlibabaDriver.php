<?php

declare(strict_types=1);

namespace app\common\service\upload\driver;

use app\common\service\http\SafeHttpClient;
use Throwable;

/**
 * 阿里巴巴公共图床：multipart `POST https://kfupload.alibaba.com/kupload`，
 * 字段 `scene=aeMessageCenterV2ImageRule`、`name=player.jpg`、`file`；`code` 为 0 时返回 `url`。请求头照 v10 带 `Accept`、`Accept-Language`
 * 与安卓客户端 UA。
 *
 * 偏离（安全）：v10 `:25-27` 伪造随机 `CLIENT-IP`/`X-FORWARDED-FOR`、`:17-18` 关闭 TLS 证书校验；v11 都不做（`SafeHttpClient` 默认校验证书）。
 * 出厂 `upload.mode=local`，只有站长选择或从 v10 迁来才启用。
 */
final class AlibabaDriver implements UploadDriverInterface
{
    public const ENDPOINT = 'https://kfupload.alibaba.com/kupload';

    public const USER_AGENT = 'Dalvik/2.1.0 (Linux; U; Android 10; ONEPLUS A5010 Build/QKQ1.191014.012)';

    public const CONNECT_TIMEOUT = 5.0;

    public const TOTAL_TIMEOUT = 60.0;

    public function __construct(private readonly SafeHttpClient $http)
    {
    }

    public function submit(string $key, string $bytes, string $mime): ?string
    {
        [$contentType, $body] = MultipartBody::build(
            ['scene' => 'aeMessageCenterV2ImageRule', 'name' => 'player.jpg'],
            ['file' => ['filename' => basename($key), 'mime' => $mime, 'bytes' => $bytes]],
        );
        try {
            $response = $this->http->post(self::ENDPOINT, $body, [
                'Content-Type'    => $contentType,
                'Accept'          => 'application/json',
                'Accept-Language' => 'zh-CN,zh;q=0.8',
                'User-Agent'      => self::USER_AGENT,
            ], SafeHttpClient::MAX_PAGE_BYTES, self::CONNECT_TIMEOUT, self::TOTAL_TIMEOUT);
        } catch (Throwable) {
            return null;
        }

        $json = json_decode($response->body, true);
        $code = is_array($json) ? ($json['code'] ?? null) : null;
        // v10 `$json['code']=='0'`
        if ((!is_int($code) && !is_string($code)) || (string) $code !== '0' || !is_string($json['url'] ?? null)) {
            return null;
        }

        return $json['url'];
    }
}
