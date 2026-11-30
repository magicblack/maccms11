<?php

declare(strict_types=1);

namespace app\common\service\upload;

/**
 * GIF 动图超过 {@see ImageRecoder} 的帧数/画布面积/总像素·帧上限。
 * 继承 `\RuntimeException` 并保留原文案，采集链路等既有 `catch (\RuntimeException)` 的调用方行为不变；
 * 上传接口（`UploadService::storeImage()`）把它映射成 422 `upload_gif_too_complex`，不再 500。
 */
final class GifLimitExceededException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('GIF animation exceeds processing limits');
    }
}
