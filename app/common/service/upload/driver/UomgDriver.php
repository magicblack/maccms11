<?php

declare(strict_types=1);

namespace app\common\service\upload\driver;

use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use Throwable;

/**
 * 优启梦公共图床：multipart `POST https://api.uomg.com/api/image.<type>`
 * （`type` 空时 `ali`），字段 `file=multipart`、`Filedata`=文件；`code` 为 1 时返回 `imgurl`。
 *
 * `openid`/`key` 照 v10 只保存、不发送。`type` 拼进 URL，只接受字母数字（v10 不校验）。出厂 `upload.mode=local`，只有站长选择或从 v10 迁来才启用。
 */
final class UomgDriver implements UploadDriverInterface
{
    public const ENDPOINT = 'https://api.uomg.com/api/image.';

    public const CONNECT_TIMEOUT = 5.0;

    public const TOTAL_TIMEOUT = 60.0;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SafeHttpClient $http,
    ) {
    }

    public function submit(string $key, string $bytes, string $mime): ?string
    {
        $type = (string) ($this->configService->get('upload')['api_uomg_type'] ?? '');
        if ($type === '') {
            $type = 'ali';
        }
        if (preg_match('/^[A-Za-z0-9]+$/', $type) !== 1) {
            return null;
        }

        [$contentType, $body] = MultipartBody::build(['file' => 'multipart'], ['Filedata' => ['filename' => basename($key), 'mime' => $mime, 'bytes' => $bytes]]);
        try {
            $response = $this->http->post(self::ENDPOINT . $type, $body, ['Content-Type' => $contentType], SafeHttpClient::MAX_PAGE_BYTES, self::CONNECT_TIMEOUT, self::TOTAL_TIMEOUT);
        } catch (Throwable) {
            return null;
        }

        $json = json_decode($response->body, true);
        $code = is_array($json) ? ($json['code'] ?? null) : null;
        // v10 `$json['code']=='1'`
        if ((!is_int($code) && !is_string($code)) || (string) $code !== '1' || !is_string($json['imgurl'] ?? null)) {
            return null;
        }

        return $json['imgurl'];
    }
}
