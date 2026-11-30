<?php

declare(strict_types=1);

namespace app\common\service\upload;

/**
 * 动图 GIF 结构校验与净化。
 *
 * 背景：`ImageRecoder::processGif()` 会 coalesce 成整幅画布再 GD 写出，
 * 毁掉脏矩形优化，体积可膨胀一个数量级以上。与动图 WebP一样，
 * 无水印时改为结构校验后透传：保留播放必需块，丢弃 Comment / Plain Text /
 * 非 Netscape 的 Application 扩展。
 *
 * 纯函数、无状态、不落盘。静态 GIF（图像块 &lt; 2）返回 `null`，调用方回落
 * 现有 `processGif` 路径。
 *
 * 截断 / 缺 trailer / 意外字节等「软失败」返回 `null`（：交给
 * processGif / GD 救回）；帧矩形越界等明确非法抛
 * {@see GifAnimationInvalidException} → 422。
 */
final class AnimatedGifSanitizer
{
    /** 与 {@see ImageRecoder::GIF_MAX_FRAMES} 对齐。 */
    public const MAX_FRAMES = ImageRecoder::GIF_MAX_FRAMES;

    public const MAX_CANVAS_PIXELS = ImageRecoder::GIF_MAX_CANVAS_PIXELS;

    public const MAX_TOTAL_PIXELS = ImageRecoder::GIF_MAX_TOTAL_PIXELS;

    private const EXT_INTRODUCER = "\x21";

    private const IMAGE_SEPARATOR = "\x2C";

    private const TRAILER = "\x3B";

    private const LABEL_GCE = "\xF9";

    private const LABEL_COMMENT = "\xFE";

    private const LABEL_PLAIN_TEXT = "\x01";

    private const LABEL_APPLICATION = "\xFF";

    /**
     * @return string|null 净化后的动图字节；静态 / 非 GIF / 软失败截断返回 null
     *
     * @throws GifAnimationInvalidException 帧越界等硬非法
     * @throws GifLimitExceededException    帧数/画布/总像素超限
     */
    public static function sanitize(string $bytes): ?string
    {
        $len = strlen($bytes);
        if ($len < 13) {
            return null;
        }

        $sig = substr($bytes, 0, 6);
        if ($sig !== 'GIF87a' && $sig !== 'GIF89a') {
            return null;
        }

        try {
            return self::sanitizeParsed($bytes, $len);
        } catch (GifAnimationSoftInvalidException) {
            // ：截断或缺块 → 回落 processGif / GD
            return null;
        }
    }

    /**
     * @throws GifAnimationInvalidException
     * @throws GifLimitExceededException
     * @throws GifAnimationSoftInvalidException
     */
    private static function sanitizeParsed(string $bytes, int $len): ?string
    {
        $offset = 6;
        $width  = self::u16($bytes, $offset);
        $height = self::u16($bytes, $offset + 2);
        $packed = ord($bytes[$offset + 4]);
        $offset += 7; // LSD

        if ($width < 1 || $height < 1) {
            throw new GifAnimationInvalidException('invalid logical screen size');
        }

        $prefixEnd = $offset;
        if (($packed & 0x80) !== 0) {
            $gctSize = 3 * (2 ** (($packed & 0x07) + 1));
            if ($offset + $gctSize > $len) {
                throw new GifAnimationSoftInvalidException('truncated global color table');
            }
            $offset += $gctSize;
            $prefixEnd = $offset;
        }

        /** @var list<string> $kept */
        $kept       = [substr($bytes, 0, $prefixEnd)];
        $frameCount = 0;
        $pendingGce = null;
        $sawTrailer = false;

        while ($offset < $len) {
            $blockStart = $offset;
            $intro      = $bytes[$offset];

            if ($intro === self::TRAILER) {
                $sawTrailer = true;
                break;
            }

            if ($intro === self::EXT_INTRODUCER) {
                if ($offset + 2 > $len) {
                    throw new GifAnimationSoftInvalidException('truncated extension header');
                }
                $label = $bytes[$offset + 1];
                $offset += 2;

                if ($label === self::LABEL_GCE) {
                    self::readFixedExtensionBody($bytes, $offset, $len);
                    $pendingGce = substr($bytes, $blockStart, $offset - $blockStart);
                    continue;
                }

                if ($label === self::LABEL_COMMENT || $label === self::LABEL_PLAIN_TEXT) {
                    // 夹在 GCE 与图像之间时仍保留 pending GCE（GCE 作用于下一幅图）
                    self::skipSubBlocks($bytes, $offset, $len);

                    continue;
                }

                if ($label === self::LABEL_APPLICATION) {
                    if ($offset >= $len) {
                        throw new GifAnimationSoftInvalidException('truncated application extension');
                    }
                    $blockSize = ord($bytes[$offset]);
                    $offset++;
                    if ($offset + $blockSize > $len) {
                        throw new GifAnimationSoftInvalidException('truncated application id');
                    }
                    $appId = substr($bytes, $offset, $blockSize);
                    $offset += $blockSize;
                    self::skipSubBlocks($bytes, $offset, $len);
                    // 只保留 Netscape 循环；其它 Application 扩展丢弃（不拆 pending GCE）
                    if ($appId === 'NETSCAPE2.0') {
                        $kept[] = substr($bytes, $blockStart, $offset - $blockStart);
                    }

                    continue;
                }

                // 未知扩展：跳过，不透传
                self::skipSubBlocks($bytes, $offset, $len);

                continue;
            }

            if ($intro === self::IMAGE_SEPARATOR) {
                if ($offset + 10 > $len) {
                    throw new GifAnimationSoftInvalidException('truncated image descriptor');
                }
                $left    = self::u16($bytes, $offset + 1);
                $top     = self::u16($bytes, $offset + 3);
                $imgW    = self::u16($bytes, $offset + 5);
                $imgH    = self::u16($bytes, $offset + 7);
                $iPacked = ord($bytes[$offset + 9]);
                $offset += 10;

                if ($imgW < 1 || $imgH < 1 || $left + $imgW > $width || $top + $imgH > $height) {
                    throw new GifAnimationInvalidException('frame exceeds canvas bounds');
                }

                if (($iPacked & 0x80) !== 0) {
                    $lctSize = 3 * (2 ** (($iPacked & 0x07) + 1));
                    if ($offset + $lctSize > $len) {
                        throw new GifAnimationSoftInvalidException('truncated local color table');
                    }
                    $offset += $lctSize;
                }

                if ($offset >= $len) {
                    throw new GifAnimationSoftInvalidException('truncated LZW minimum code size');
                }
                $offset++; // LZW min code size
                self::skipSubBlocks($bytes, $offset, $len);

                ++$frameCount;
                if ($frameCount                       > self::MAX_FRAMES
                    || $width * $height               > self::MAX_CANVAS_PIXELS
                    || $width * $height * $frameCount > self::MAX_TOTAL_PIXELS) {
                    throw new GifLimitExceededException();
                }

                if ($pendingGce !== null) {
                    $kept[]     = $pendingGce;
                    $pendingGce = null;
                }
                $kept[] = substr($bytes, $blockStart, $offset - $blockStart);

                continue;
            }

            throw new GifAnimationSoftInvalidException('unexpected block introducer');
        }

        // 缺 trailer：已完整解析 ≥2 帧时补 trailer 透传（常见无 0x3B 结尾）；
        // 不足 2 帧返回 null，交给 processGif / GD。
        if (!$sawTrailer && $frameCount < 2) {
            return null;
        }

        if ($frameCount < 2) {
            return null;
        }

        return implode('', $kept) . self::TRAILER;
    }

    private static function u16(string $bytes, int $offset): int
    {
        $data = unpack('v', substr($bytes, $offset, 2));

        return is_array($data) ? (int) ($data[1] ?? 0) : 0;
    }

    /**
     * GCE：block size 字节 + 数据 + 终止 0x00。
     *
     * @throws GifAnimationSoftInvalidException
     */
    private static function readFixedExtensionBody(string $bytes, int &$offset, int $len): string
    {
        if ($offset >= $len) {
            throw new GifAnimationSoftInvalidException('truncated graphic control extension');
        }
        $blockSize = ord($bytes[$offset]);
        $offset++;
        if ($offset + $blockSize + 1 > $len) {
            throw new GifAnimationSoftInvalidException('truncated graphic control extension body');
        }
        $payload = substr($bytes, $offset, $blockSize);
        $offset += $blockSize;
        if ($bytes[$offset] !== "\x00") {
            throw new GifAnimationSoftInvalidException('graphic control extension missing terminator');
        }
        $offset++;

        return $payload;
    }

    /**
     * @throws GifAnimationSoftInvalidException
     */
    private static function skipSubBlocks(string $bytes, int &$offset, int $len): void
    {
        while (true) {
            if ($offset >= $len) {
                throw new GifAnimationSoftInvalidException('truncated data sub-blocks');
            }
            $size = ord($bytes[$offset]);
            $offset++;
            if ($size === 0) {
                return;
            }
            if ($offset + $size > $len) {
                throw new GifAnimationSoftInvalidException('truncated data sub-block payload');
            }
            $offset += $size;
        }
    }
}
