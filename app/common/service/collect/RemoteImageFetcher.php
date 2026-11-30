<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\http\SafeHttpClient;
use app\common\service\upload\ThumbnailService;
use app\common\service\upload\WatermarkService;
use think\Filesystem;

/**
 * 采集图片下载（阶段 8「采集与数据交换」计划 8A，v11 取舍 6）：下载远程图片
 * → 校验真实类型（按文件内容判定，不信任 Content-Type/URL 后缀）→上传到
 * 默认磁盘 `collect/<mid>/<yyyymm>/<sha1>.<ext>` → 返回磁盘内相对路径。
 *
 * 本类只做"下载 + 上传"这一步，不接触数据库：字段的条件更新（仅当字段仍
 * 等于原远程 URL 才写回，避免覆盖下载期间管理员手动改过的值）由 8B 的调用方
 * （`collect.image` Job）负责。下载失败（含 SSRF 拦截、超限、非图片内容、
 * 网络错误）一律向上抛异常，调用方决定"保留远程 URL、不写 v10 那种 `#err`
 * 标记"（v11 取舍 6）。
 */
final class RemoteImageFetcher
{
    /** getimagesizefromstring() 的 IMAGETYPE_* → 扩展名，取舍 6 的允许类型。 */
    private const ALLOWED_TYPES = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
    ];

    public function __construct(
        private readonly SafeHttpClient $httpClient,
        private readonly Filesystem $filesystem,
        private readonly ConfigService $configService,
        private readonly WatermarkService $watermarkService,
        private readonly ThumbnailService $thumbnailService,
    ) {
    }

    /**
     * @throws BlockedUrlException
     * @throws ResponseTooLargeException
     * @throws NetworkException
     * @throws InvalidImageException 响应体不是受支持的图片类型
     */
    public function fetch(string $url, int $mid): string
    {
        $response = $this->httpClient->get($url, SafeHttpClient::MAX_IMAGE_BYTES);

        $ext = $this->detectExtension($response->body);
        if ($ext === null) {
            throw new InvalidImageException($url);
        }

        $upload    = $this->configService->get('upload');
        $processed = $this->watermarkService->recode($response->body, self::mimeForExtension($ext), (int) $upload['image_quality'], true);
        if ($processed === null) {
            throw new InvalidImageException($url);
        }
        $responseBody = $processed['bytes'];
        $ext          = $processed['ext'];
        $path         = sprintf('collect/%d/%s/%s.%s', $mid, date('Ym'), sha1($responseBody), $ext);

        $disk = $this->filesystem->disk();
        $disk->write($path, $responseBody);

        // ：`upload.thumb` 开启时在主图旁生成缩略图（尽力而为，失败不影响主图）；内容行不回写缩略图路径（v10 同）。
        $this->thumbnailService->generate($disk, $path, $responseBody, $ext);

        return $path;
    }

    private static function mimeForExtension(string $ext): string
    {
        return match ($ext) {
            'jpg'   => 'image/jpeg',
            'png'   => 'image/png',
            'gif'   => 'image/gif',
            'webp'  => 'image/webp',
            default => 'application/octet-stream',
        };
    }

    private function detectExtension(string $body): ?string
    {
        $info = @getimagesizefromstring($body);
        if ($info === false) {
            return null;
        }

        return self::ALLOWED_TYPES[$info[2]] ?? null;
    }
}
