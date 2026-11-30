<?php

declare(strict_types=1);

namespace app\common\service\upload;

use app\common\service\ConfigService;
use think\facade\Log;
use think\filesystem\Driver;
use Throwable;

/**
 * 按 `upload.thumb / thumb_size / thumb_type` 给一张已经落盘的图片生成缩略图并写回同一个存储盘（，v10
 * `Image::makethumb()`）。采集封面下载（`RemoteImageFetcher`）与后台上传（`UploadService`，请求带 `thumb=1`）共用。
 *
 * 缩略图是**尽力而为**的附属产物：`upload.thumb` 关闭时一个对象都不写；生成或写入过程中任何异常只记 warning、不影响主图（采集图片任务不会因此
 * 失败，上传也不会因此 500）。缩略图对象与原图同目录，键为 `<原键>_<宽>x<高>.<原扩展名>`，内容数据行不回写缩略图路径（v10 同）。
 * 缩略图不登记附件台账、删除附件时也不会连带删除（v10 同；登记台账的口径随 ）。
 */
final class ThumbnailService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly ThumbnailMaker $maker,
    ) {
    }

    /**
     * @param string $path  主图在盘内的键
     * @param string $bytes 主图字节（已重编码、已加水印）
     * @param string $ext   主图扩展名（小写）
     *
     * @return list<array{path: string, width: int, height: int, size: int}>
     */
    public function generate(Driver $disk, string $path, string $bytes, string $ext): array
    {
        $config = $this->configService->get('upload');
        if ($config['thumb'] !== true) {
            return [];
        }

        $sizes = ThumbnailMaker::parseSizes((string) $config['thumb_size']);
        try {
            $made   = $this->maker->make($bytes, $ext, $sizes, (int) $config['thumb_type'], (int) $config['image_quality']);
            $thumbs = [];
            foreach ($made as $item) {
                $key = ThumbnailMaker::keyFor($path, $item['width'], $item['height'], $ext);
                $disk->write($key, $item['bytes']);
                $thumbs[] = ['path' => $key, 'width' => $item['width'], 'height' => $item['height'], 'size' => strlen($item['bytes'])];
            }

            return $thumbs;
        } catch (Throwable $e) {
            Log::record("thumbnail path={$path} 生成失败，保留主图：" . $e->getMessage(), 'warning');

            return [];
        }
    }
}
