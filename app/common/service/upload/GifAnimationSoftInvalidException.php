<?php

declare(strict_types=1);

namespace app\common\service\upload;

/**
 * 动图 GIF 解析软失败（截断/意外字节等），仅供 {@see AnimatedGifSanitizer}
 * 内部转成 `null` 回落 {@see ImageRecoder::processGif}。
 * 不映射为对外 422。
 */
final class GifAnimationSoftInvalidException extends \RuntimeException
{
}
