<?php

declare(strict_types=1);

namespace app\common\service\upload\driver;

use app\common\service\ConfigService;
use Aws\S3\S3Client;

/**
 * 站点级 S3 上传驱动。
 *
 * 这是部署层主存储（`FILESYSTEM_S3_*`，承载 annex 与系统文件）之外的第二个 S3 目标，配置来自后台 `upload.api_s3_*`。
 * 对象键 = `rtrim(basepath,'/') . '/' . key`（basepath 空时就是 key），`ACL=public-read`；
 * 有 `domain` 返回 `domain/bucket/对象键`，否则返回 SDK 的 `ObjectURL`。有 endpoint 时走 path-style（同 v10）。
 *
 * 超时写死：建连 {@see self::CONNECT_TIMEOUT} 秒、整次请求 {@see self::TIMEOUT} 秒、不重试——驱动在上传请求的主路径上，
 * 远端不可达时这个请求最多多等这么久，然后由 {@see \app\common\service\upload\UploadService} 回落对象存储。
 * 失败一律抛 SDK 异常，由调用方记日志并回落。
 */
final class S3UploadDriver implements UploadDriverInterface
{
    public const CONNECT_TIMEOUT = 3;
    public const TIMEOUT         = 10;

    public function __construct(private readonly ConfigService $config)
    {
    }

    public function submit(string $key, string $bytes, string $mime): ?string
    {
        $cfg      = $this->config->get('upload');
        $bucket   = (string) ($cfg['api_s3_bucket'] ?? '');
        $basepath = (string) ($cfg['api_s3_basepath'] ?? '');
        $endpoint = (string) ($cfg['api_s3_endpoint'] ?? '');
        $domain   = (string) ($cfg['api_s3_domain'] ?? '');

        $options = [
            'version'     => '2006-03-01',
            'region'      => (string) ($cfg['api_s3_region'] ?? ''),
            'credentials' => ['key' => (string) ($cfg['api_s3_accesskey'] ?? ''), 'secret' => (string) ($cfg['api_s3_secretkey'] ?? '')],
            'retries'     => 0,
            'http'        => ['connect_timeout' => self::CONNECT_TIMEOUT, 'timeout' => self::TIMEOUT],
        ];
        if ($endpoint !== '') {
            $options['endpoint']                = $endpoint;
            $options['use_path_style_endpoint'] = true;
        }

        $objectKey = $basepath === '' ? $key : rtrim($basepath, '/') . '/' . ltrim($key, '/');
        $result    = (new S3Client($options))->putObject([
            'Bucket'      => $bucket,
            'Key'         => $objectKey,
            'Body'        => $bytes,
            'ContentType' => $mime === '' ? 'application/octet-stream' : $mime,
            'ACL'         => 'public-read',
        ]);

        if ($domain !== '') {
            return rtrim($domain, '/') . '/' . $bucket . '/' . $objectKey;
        }
        $url = $result['ObjectURL'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }
}
