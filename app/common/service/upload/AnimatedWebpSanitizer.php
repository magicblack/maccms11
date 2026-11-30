<?php

declare(strict_types=1);

namespace app\common\service\upload;

/**
 * 动图 WebP 结构校验与净化。
 *
 * 背景：GD 只能解码静态 WebP（`imagecreatefromstring()` 对动图 WebP 要么
 * 失败、要么只取第一帧），因此 v11 取舍 3「图片一律 GD 重编码」在动图
 * WebP 上不成立——没有 Imagick 时，保留动画的唯一路径是把动画帧原样
 * 透传。透传不等于「原样存储未经检查的任意字节」：本类先严格解析
 * RIFF/WebP 结构，校验 chunk 长度/边界、画布尺寸、帧数、总像素、帧越界
 * 与帧内子 chunk，再**只保留动画必需 chunk**（`VP8X`/`ANIM`/`ANMF`），
 * 丢弃 `EXIF`/`XMP `/`ICCP` 元数据与非动画未知 chunk，重建 RIFF 后返回。
 * 这是与 `ImageRecoder` 重编码不变量的差异所在：重编码靠 GD 解码-重编码
 * 天然丢弃全部非像素数据；本类靠白名单 chunk 重建丢弃同样的东西。
 *
 * 纯函数、无状态、不落盘、不依赖任何扩展，只有字节串进字节串出。
 */
final class AnimatedWebpSanitizer
{
    /** 与 GIF 同量级的上限（值对齐 {@see ImageRecoder::GIF_MAX_*}，）。 */
    public const MAX_FRAMES = 1000;

    public const MAX_CANVAS_PIXELS = 8000000;

    public const MAX_TOTAL_PIXELS = 300000000;

    /** `VP8X` 标志位：动画（`ANIM` + `ANMF`）。 */
    private const VP8X_ANIMATION_FLAG = 0x02;

    /** `VP8X` 标志位里「本文件带 XMP / EXIF / ICC 元数据」的三位。 */
    private const VP8X_METADATA_FLAGS = 0x04 | 0x08 | 0x20;

    /** 动画帧（`ANMF`）内部允许出现的图像子 chunk 类型（WebP 规范全集）。 */
    private const ANMF_SUBCHUNKS = ['VP8 ', 'VP8L', 'ALPH'];

    /**
     * 净化的唯一入口。返回 `null` 表示「不是动图 WebP」（静态 WebP / 非
     * RIFF/WEBP 字节），调用方应回落静态 GD 路径；是动图则返回净化后的
     * 字节（仍是合法 RIFF/WEBP，可播放动画）。
     *
     * @throws WebpAnimationInvalidException      结构非法/损坏/截断/越界/无帧
     * @throws WebpAnimationLimitExceededException 帧数/画布/总像素超限
     */
    public static function sanitize(string $bytes): ?string
    {
        if (!self::looksAnimated($bytes)) {
            return null;
        }

        $len = strlen($bytes);
        if ($len < 12 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
            throw new WebpAnimationInvalidException('not a RIFF/WEBP container');
        }

        $riffSize = self::le32($bytes, 4);
        if ($riffSize + 8 !== $len) {
            throw new WebpAnimationInvalidException('RIFF size does not match file length');
        }

        $offset       = 12;
        $vp8x         = null;
        $hasAnim      = false;
        $frameCount   = 0;
        $canvasWidth  = 0;
        $canvasHeight = 0;
        /** @var array<int, array{0: int, 1: int, 2: int, 3: int}> $frameRects */
        $frameRects = [];
        /** @var array<int, string> $kept 按原顺序保留的动画必需 chunk（FourCC+size+payload+pad）。 */
        $kept = [];

        while ($offset < $len) {
            if ($offset + 8 > $len) {
                throw new WebpAnimationInvalidException('truncated chunk header');
            }
            $fourcc = substr($bytes, $offset, 4);
            $size   = self::le32($bytes, $offset + 4);
            if ($offset + 8 + $size > $len) {
                throw new WebpAnimationInvalidException('chunk payload overruns RIFF boundary');
            }
            $payload = substr($bytes, $offset + 8, $size);

            if ($fourcc === 'VP8X') {
                if ($vp8x !== null) {
                    throw new WebpAnimationInvalidException('duplicate VP8X chunk');
                }
                if ($size < 10) {
                    throw new WebpAnimationInvalidException('VP8X chunk too short');
                }
                $flags        = ord($payload[0]);
                $canvasWidth  = 1 + self::le24($payload, 4);
                $canvasHeight = 1 + self::le24($payload, 7);
                if ($canvasWidth < 1 || $canvasHeight < 1) {
                    throw new WebpAnimationInvalidException('invalid canvas dimensions');
                }
                $vp8x   = ['flags' => $flags, 'width' => $canvasWidth, 'height' => $canvasHeight];
                $kept[] = self::encodeChunk('VP8X', self::rebuildVp8xPayload($payload, $flags));
            } elseif ($fourcc === 'ANIM') {
                if ($hasAnim) {
                    throw new WebpAnimationInvalidException('duplicate ANIM chunk');
                }
                $hasAnim = true;
                $kept[]  = self::encodeChunk('ANIM', $payload);
            } elseif ($fourcc === 'ANMF') {
                if ($size < 16) {
                    throw new WebpAnimationInvalidException('ANMF chunk too short');
                }
                $x  = self::le24($payload, 0);
                $y  = self::le24($payload, 3);
                $fw = 1 + self::le24($payload, 6);
                $fh = 1 + self::le24($payload, 9);
                self::validateAnmfSubchunks($payload);
                $frameCount++;
                $frameRects[] = [$x, $y, $fw, $fh];
                $kept[]       = self::encodeChunk('ANMF', $payload);
            }
            // 其余 chunk（EXIF / XMP  / ICCP / 未知非动画 chunk）一律丢弃。

            $offset += 8 + $size + ($size % 2);
        }

        // 动图必须：VP8X 动画位 + ANIM + 至少一帧。
        if ($vp8x === null || ($vp8x['flags'] & self::VP8X_ANIMATION_FLAG) === 0) {
            throw new WebpAnimationInvalidException('missing VP8X animation flag');
        }
        if (!$hasAnim) {
            throw new WebpAnimationInvalidException('missing ANIM chunk');
        }
        if ($frameCount < 1) {
            throw new WebpAnimationInvalidException('no animation frames');
        }

        if ($frameCount > self::MAX_FRAMES) {
            throw new WebpAnimationLimitExceededException();
        }
        if ($canvasWidth * $canvasHeight > self::MAX_CANVAS_PIXELS) {
            throw new WebpAnimationLimitExceededException();
        }
        if ($canvasWidth * $canvasHeight * $frameCount > self::MAX_TOTAL_PIXELS) {
            throw new WebpAnimationLimitExceededException();
        }

        foreach ($frameRects as [$x, $y, $fw, $fh]) {
            if ($x + $fw > $canvasWidth || $y + $fh > $canvasHeight) {
                throw new WebpAnimationInvalidException('ANMF frame exceeds canvas bounds');
            }
        }

        $body = 'WEBP' . implode('', $kept);

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    /**
     * 宽松探测：只用于「是不是动图 WebP」的路由判断，不做严格校验，
     * 任何结构问题都不在此处抛异常（截断等交给 sanitize 的严格解析，
     * 或回落静态 GD 路径）。`VP8X` 动画位置位**或**存在 `ANIM` chunk 即
     * 视为动图候选。
     */
    private static function looksAnimated(string $bytes): bool
    {
        $len = strlen($bytes);
        if ($len < 12 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
            return false;
        }

        $end         = 8 + self::le32($bytes, 4);
        $offset      = 12;
        $animClaimed = false;
        $hasAnim     = false;
        while ($offset + 8 <= $len && $offset + 8 <= $end) {
            $fourcc = substr($bytes, $offset, 4);
            $size   = self::le32($bytes, $offset + 4);
            if ($offset + 8 + $size > $end) {
                break;
            }
            if ($fourcc === 'VP8X' && $size >= 1 && (ord($bytes[$offset + 8]) & self::VP8X_ANIMATION_FLAG) !== 0) {
                $animClaimed = true;
            }
            if ($fourcc === 'ANIM') {
                $hasAnim = true;
            }
            $offset += 8 + $size + ($size % 2);
        }

        return $animClaimed || $hasAnim;
    }

    /** 重建 `VP8X` 载荷：清掉 XMP/EXIF/ICC 元数据位，保留动画位、alpha 位与其它的位。 */
    private static function rebuildVp8xPayload(string $payload, int $flags): string
    {
        $newFlags = $flags & ~self::VP8X_METADATA_FLAGS;
        if ($newFlags === $flags) {
            return $payload;
        }

        return chr($newFlags) . substr($payload, 1);
    }

    /**
     * 校验 `ANMF` 载荷里 16 字节帧头之后的图像子 chunk：只允许
     * `VP8 `/`VP8L`/`ALPH`，每个边界都落在帧内、且恰好填满（不越界、
     * 无残尾），至少一个子 chunk。
     */
    private static function validateAnmfSubchunks(string $payload): void
    {
        $offset = 16;
        $end    = strlen($payload);
        $count  = 0;
        while ($offset < $end) {
            if ($offset + 8 > $end) {
                throw new WebpAnimationInvalidException('ANMF sub-chunk truncated header');
            }
            $fourcc = substr($payload, $offset, 4);
            if (!in_array($fourcc, self::ANMF_SUBCHUNKS, true)) {
                throw new WebpAnimationInvalidException('unknown ANMF sub-chunk');
            }
            $size = self::le32($payload, $offset + 4);
            if ($offset + 8 + $size > $end) {
                throw new WebpAnimationInvalidException('ANMF sub-chunk overruns frame');
            }
            $offset += 8 + $size + ($size % 2);
            $count++;
        }
        if ($count < 1) {
            throw new WebpAnimationInvalidException('ANMF has no image sub-chunk');
        }
    }

    private static function encodeChunk(string $fourcc, string $payload): string
    {
        return $fourcc . pack('V', strlen($payload)) . $payload . (strlen($payload) % 2 === 1 ? "\x00" : '');
    }

    private static function le32(string $bytes, int $offset): int
    {
        $value = unpack('V', substr($bytes, $offset, 4));
        if ($value === false || !isset($value[1])) {
            throw new WebpAnimationInvalidException('truncated 32-bit field');
        }

        return $value[1];
    }

    private static function le24(string $bytes, int $offset): int
    {
        return ord($bytes[$offset]) | (ord($bytes[$offset + 1]) << 8) | (ord($bytes[$offset + 2]) << 16);
    }
}
