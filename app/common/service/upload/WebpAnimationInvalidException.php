<?php

declare(strict_types=1);

namespace app\common\service\upload;

/**
 * 动图 WebP 结构非法/损坏：RIFF 声明大小与实际不符、
 * chunk 越界、截断、缺 `ANIM`、无帧、帧越画布、帧内子 chunk 非法等。
 * 继承 `\RuntimeException` 与 {@see GifLimitExceededException} 同一风格，
 * 上传接口（`UploadService::storeImage()`）把它映射成 422
 * `upload_webp_animation_invalid`。
 */
final class WebpAnimationInvalidException extends \RuntimeException
{
    public function __construct(string $reason = 'invalid animated WebP structure')
    {
        parent::__construct('Invalid animated WebP: ' . $reason);
    }
}
