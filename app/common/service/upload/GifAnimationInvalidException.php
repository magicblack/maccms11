<?php

declare(strict_types=1);

namespace app\common\service\upload;

/**
 * 动图 GIF 结构非法：截断、越界、块长度不符等。
 * `UploadService::storeImage()` 映射为 422 `upload_gif_animation_invalid`。
 */
final class GifAnimationInvalidException extends \RuntimeException
{
}
