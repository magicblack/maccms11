<?php

declare(strict_types=1);

namespace app\common\service\upload;

use GdImage;
use Intervention\Gif\Builder;
use Intervention\Gif\Decoder;
use Intervention\Gif\DisposalMethod;
use Intervention\Gif\Exceptions\RuntimeException as GifException;
use Intervention\Gif\GifDataStream;
use Intervention\Gif\Splitter;

/**
 * 图片重编码（阶段 13「系统设置与外部整合」计划任务包 13A，v11 取舍 3）：
 * `finfo` 嗅探出的真实 MIME 类型对应的解码函数只需要 `imagecreatefromstring()`
 * 一个入口（GD 会按文件头自动识别具体格式），解码成功后立刻用同一个
 * `GdImage` 资源重新编码写出——不经过磁盘中转。
 *
 * 这是取舍 3「重编码是消除图片里夹脚本载荷的唯一可靠手段」的落点：GD
 * 解码时只读取像素数据，从不解析/保留 EXIF、ICC profile、JPEG COM 注释、
 * PNG tEXt/iTXt 等任何非像素的辅助数据块——同一个 `GdImage` 资源立刻拿去
 * 编码，产出的字节里天然不含来源文件的任何元数据載荷（含 EXIF 注释），
 * 不需要额外调用任何"清除元数据"的步骤。
 *
 * 最终扩展名/MIME 由**实际解码出的格式**决定，不采信调用方声明的原始
 * 扩展名（取舍 4 的延伸：连"决定最终存成什么格式"这件事也不采信用户
 * 输入，只认 GD 真正认得出来的格式）。
 *
 * `recodeToSize()`（阶段 19「运维支撑与合规收尾」计划任务包 19M 新增）
 * 在 `recode()` 同一套解码/重编码基础上追加一步整图拉伸，供
 * `UserPortraitService` 按 `config.user.portrait_size` 生成头像，见该
 * 方法文档。
 */
final class ImageRecoder
{
    /**
     * `finfo` 真实 MIME → 目标扩展名，取舍 3 支持重编码的四种格式的全集。
     *
     * @var array<string, string>
     */
    public const MIME_TO_EXT = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    /**
     * 动图重编码上限。逐帧合成后峰值内存只与单帧画布面积有关，
     * 帧数与总像素·帧只决定耗时；数值依据见  的实测表。
     * 超限抛 {@see GifLimitExceededException}，上传接口映射为 422 `upload_gif_too_complex`。
     */
    public const GIF_MAX_FRAMES = 1000;

    public const GIF_MAX_CANVAS_PIXELS = 8000000;

    public const GIF_MAX_TOTAL_PIXELS = 300000000;

    public static function supportsMime(string $mime): bool
    {
        return isset(self::MIME_TO_EXT[$mime]);
    }

    /**
     * @return array{bytes: string, ext: string, mime: string}|null `null` 表示
     *         解码失败——`finfo` 认为是这个 MIME，但 GD 打不开（内容损坏，或
     *         `finfo` 与 GD 的判定口径存在差异），一律按取舍 3 的"解码失败即
     *         拒绝"处理，不猜测、不放行。
     */
    public function recode(string $bytes, string $mime, int $quality): ?array
    {
        return $this->process($bytes, $mime, $quality, null, null);
    }

    /**
     * 重编码并按 v10 规则绘制文字水印。配置关闭或内容为空时与
     * {@see self::recode()} 等价；水印尺寸放不下时保留原图并正常重编码。
     *
     * @param array<string, mixed> $watermark
     * @return array{bytes: string, ext: string, mime: string}|null
     */
    public function recodeWithWatermark(string $bytes, string $mime, int $quality, array $watermark): ?array
    {
        return $this->process($bytes, $mime, $quality, null, $watermark);
    }

    /**
     * 头像上传专用（阶段 19「运维支撑与合规收尾」计划任务包 19M）：在
     * `recode()` 同一套解码/重编码基础上，额外把图片**拉伸**（不裁剪、不
     * 保持宽高比）到 `$width`x`$height`——照抄 v10
     * `\think\Image::thumb($w, $h, THUMB_FIXED)` 的语义：`THUMB_FIXED`
     * 分支里裁剪坐标恒为 `(0,0)`、裁剪源尺寸恒为整张原图，`crop()` 内部
     * 用 `imagecopyresampled()` 把整张原图重采样进目标尺寸画布，效果就是
     * 忽略宽高比的整图拉伸，不是"居中裁剪"或"等比缩放留白"。`$width`/
     * `$height` 由调用方（`UserPortraitService::parsePortraitSize()`）
     * 保证 >= 1，本方法不再重复校验。
     *
     * @return array{bytes: string, ext: string, mime: string}|null 语义同 `recode()`
     */
    public function recodeToSize(string $bytes, string $mime, int $quality, int $width, int $height): ?array
    {
        return $this->process($bytes, $mime, $quality, [$width, $height], null);
    }

    /**
     * 把一个 GD 图像按给定扩展名（`jpg`/`png`/`gif`/`webp`）编码成字节串，缩略图生成用（{@see ThumbnailMaker}）。
     * 不支持的扩展名或编码失败返回 null。
     */
    public function encodeAs(GdImage $image, string $ext, int $quality): ?string
    {
        return match ($ext) {
            'jpg'   => $this->encodeJpeg($image, $quality),
            'png'   => $this->encodePng($image, $quality),
            'gif'   => $this->encodeGif($image),
            'webp'  => $this->encodeWebp($image, $quality),
            default => null,
        };
    }

    /**
     * @param array{0: int, 1: int}|null $size 非 null 时先按 v10
     *        `THUMB_FIXED` 语义整图拉伸到该尺寸，再走原有编码流程
     * @param array<string, mixed>|null $watermark
     *
     * @return array{bytes: string, ext: string, mime: string}|null
     */
    private function process(string $bytes, string $mime, int $quality, ?array $size, ?array $watermark): ?array
    {
        $ext = self::MIME_TO_EXT[$mime] ?? null;
        if ($ext === null) {
            return null;
        }

        // ：动图 WebP 走结构校验 + 净化透传（GD 只能解码静态
        // WebP，重编码会把动画降级成单帧）。头像拉伸（$size !== null）与
        // 已开启的水印不适用——GD 无法逐帧解码 WebP 动画帧，这两种场景
        // 回落下面的静态 GD 单帧路径（见 AnimatedWebpSanitizer 类文档）。
        if ($ext === 'webp' && $size === null && ($watermark === null || ($watermark['enabled'] ?? false) !== true)) {
            $sanitized = AnimatedWebpSanitizer::sanitize($bytes);
            if ($sanitized !== null) {
                return ['bytes' => $sanitized, 'ext' => 'webp', 'mime' => 'image/webp'];
            }
        }

        // ：动图 GIF 净化透传——coalesce+GD 会毁掉脏矩形优化导致体积暴涨。
        // 水印开启或头像拉伸仍走 processGif 逐帧重编码。
        // 截断/缺 trailer 等「软失败」由 sanitizer 返回 null；
        // 帧越界等硬非法仍抛 GifAnimationInvalidException → 422。
        if ($ext === 'gif' && $size === null && ($watermark === null || ($watermark['enabled'] ?? false) !== true)) {
            $sanitized = AnimatedGifSanitizer::sanitize($bytes);
            if ($sanitized !== null) {
                return ['bytes' => $sanitized, 'ext' => 'gif', 'mime' => 'image/gif'];
            }
        }

        if ($ext === 'gif' && $size === null) {
            return $this->processGif($bytes, $watermark);
        }

        $image = @imagecreatefromstring($bytes);
        if (!$image instanceof GdImage) {
            return null;
        }

        try {
            imagesavealpha($image, true);

            if ($size !== null) {
                $image = $this->resize($image, $size[0], $size[1]);
            }

            if ($watermark !== null) {
                $this->drawWatermark($image, $watermark);
            }

            $encoded = match ($ext) {
                'jpg'  => $this->encodeJpeg($image, $quality),
                'png'  => $this->encodePng($image, $quality),
                'gif'  => $this->encodeGif($image),
                'webp' => $this->encodeWebp($image, $quality),
            };
        } finally {
            imagedestroy($image);
        }

        if ($encoded === null) {
            return null;
        }

        return ['bytes' => $encoded, 'ext' => $ext, 'mime' => $mime];
    }

    /**
     * @param array<string, mixed>|null $watermark
     * @return array{bytes: string, ext: string, mime: string}|null
     */
    private function processGif(string $bytes, ?array $watermark): ?array
    {
        $source = $this->decodeGif($bytes);
        if ($source === null) {
            // ：逐帧解码不了（末尾截断等），回落到与其它格式同一条 GD 路径，存成单帧 GIF；GD 也打不开才拒绝。
            return $this->processStaticGif($bytes, $watermark);
        }
        $width      = $source->getLogicalScreenDescriptor()->getWidth();
        $height     = $source->getLogicalScreenDescriptor()->getHeight();
        $frameCount = count($source->getFrames());
        if ($frameCount > self::GIF_MAX_FRAMES || $width * $height > self::GIF_MAX_CANVAS_PIXELS || $width * $height * $frameCount > self::GIF_MAX_TOTAL_PIXELS) {
            throw new GifLimitExceededException();
        }
        foreach ($source->getFrames() as $frame) {
            $descriptor = $frame->getImageDescriptor();
            if ($descriptor->getWidth() + $descriptor->getLeft() > $width || $descriptor->getHeight() + $descriptor->getTop() > $height) {
                throw new \RuntimeException('GIF frame exceeds canvas bounds');
            }
        }
        $splitter = Splitter::create($source)->split();
        $delays   = $splitter->getDelays();
        $builder  = Builder::canvas($width, $height);
        foreach ($this->coalesceFrames($splitter) as $index => $frame) {
            $encoded = $watermark === null ? $this->encodeGif($frame) : $this->encodeWatermarkedCopy($frame, $watermark);
            if ($encoded === null) {
                return null;
            }
            $builder->addFrame($encoded, $delays[$index] / 100);
        }
        $loops = $source->getMainApplicationExtension()?->getLoops();
        if ($loops !== null) {
            $builder->setLoops($loops === 0 ? 0 : $loops + 1);
        }

        return ['bytes' => $builder->encode(), 'ext' => 'gif', 'mime' => 'image/gif'];
    }

    /**
     * ：与 `Splitter::coalesceToResources()` 同一套合成算法（逐行对照 intervention/gif 4.2.4），区别只在于
     * 逐帧产出、只留上一帧画布——库方法先把全部帧解成 GD 图再合成，峰值内存随帧数线性增长（实测约 9 字节/像素·帧，
     * 480×270×300 帧峰值 369MB，超过 `memory_limit=256M`）；这里峰值只与画布面积有关。产出的画布归本方法所有，
     * 调用方不得销毁或改写（下一帧要以它为底）。
     *
     * @return \Generator<int, GdImage>
     */
    private function coalesceFrames(Splitter $splitter): \Generator
    {
        $frames = $splitter->getFrames();
        if (count($frames) === 1) {
            $resource = $this->frameResource($frames[0]);
            try {
                yield 0 => $resource;
            } finally {
                imagedestroy($resource);
            }

            return;
        }

        $previous = null;
        $width    = 1;
        $height   = 1;
        try {
            foreach (array_values($frames) as $key => $gif) {
                $block = $gif->getFirstFrame();
                if ($block === null) {
                    throw new \RuntimeException('Unable to extract animation frames.');
                }
                $resource = $this->frameResource($gif);
                if ($key === 0) {
                    $width  = max(1, imagesx($resource));
                    $height = max(1, imagesy($resource));
                }
                $descriptor = $block->getImageDescriptor();
                $keepBase   = in_array($block->getGraphicControlExtension()?->getDisposalMethod(), [DisposalMethod::NONE, DisposalMethod::PREVIOUS], true);

                if ($keepBase && $key === 0) {
                    imagealphablending($resource, true);
                    $canvas = $resource;
                } else {
                    try {
                        $canvas = $this->blankCanvas($resource, $width, $height);
                        if ($keepBase && $previous !== null) {
                            imagecopy($canvas, $previous, 0, 0, 0, 0, $width, $height);
                        }
                        imagecopy($canvas, $resource, $descriptor->getLeft(), $descriptor->getTop(), 0, 0, $descriptor->getWidth(), $descriptor->getHeight());
                    } finally {
                        imagedestroy($resource);
                    }
                }

                if ($previous !== null) {
                    imagedestroy($previous);
                }
                $previous = $canvas;

                yield $key => $canvas;
            }
        } finally {
            if ($previous !== null) {
                imagedestroy($previous);
            }
        }
    }

    /** 同 `Splitter::coalesceToResources()`：整幅画布先铺当前帧的透明色（没有就分配一个品红透明色）。 */
    private function blankCanvas(GdImage $frame, int $width, int $height): GdImage
    {
        $canvas      = imagecreatetruecolor(max(1, $width), max(1, $height));
        $transparent = imagecolortransparent($frame) != -1 ? imagecolortransparent($frame) : imagecolorallocatealpha($frame, 255, 0, 255, 127);
        if (!$canvas instanceof GdImage || !is_int($transparent)) {
            throw new \RuntimeException('Animation frames cannot be converted into resources.');
        }
        imagefill($canvas, 0, 0, $transparent);
        imagecolortransparent($canvas, $transparent);
        imagealphablending($canvas, true);

        return $canvas;
    }

    /** 同 `Splitter::toResources()` 的单帧那一步。 */
    private function frameResource(GifDataStream $frame): GdImage
    {
        $resource = @imagecreatefromstring($frame->encode());
        if (!$resource instanceof GdImage) {
            throw new \RuntimeException('Unable to extract animation frames.');
        }
        imagepalettetotruecolor($resource);
        imagesavealpha($resource, true);

        return $resource;
    }

    /**
     * 水印画在副本上：合成好的画布还要给下一帧当底，直接画会让水印叠进后续帧。
     *
     * @param array<string, mixed> $watermark
     */
    private function encodeWatermarkedCopy(GdImage $frame, array $watermark): ?string
    {
        $copy = imagecreatetruecolor(imagesx($frame), imagesy($frame));
        try {
            imagealphablending($copy, false);
            imagesavealpha($copy, true);
            imagecopy($copy, $frame, 0, 0, 0, 0, imagesx($frame), imagesy($frame));
            imagecolortransparent($copy, imagecolortransparent($frame));
            imagealphablending($copy, true);
            $this->drawWatermark($copy, $watermark);

            return $this->encodeGif($copy);
        } finally {
            imagedestroy($copy);
        }
    }

    /**
     * ：浏览器与 GD 都能打开缺结尾 trailer（`0x3B`）的 GIF，`Intervention\Gif\Decoder` 却严格读到结尾、抛
     * `DecoderException`（格式异常还会抛 `FormatException` 等，同一基类）。先原样解，失败补一个 trailer 再解（只缺 trailer 的动图保住全部帧），仍失败返回 null 交调用方回落。
     */
    private function decodeGif(string $bytes): ?GifDataStream
    {
        foreach ([$bytes, $bytes . "\x3B"] as $candidate) {
            try {
                return Decoder::decode($candidate);
            } catch (GifException) {
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $watermark
     * @return array{bytes: string, ext: string, mime: string}|null
     */
    private function processStaticGif(string $bytes, ?array $watermark): ?array
    {
        $image = @imagecreatefromstring($bytes);
        if (!$image instanceof GdImage) {
            return null;
        }

        try {
            if ($watermark !== null) {
                $this->drawWatermark($image, $watermark);
            }
            $encoded = $this->encodeGif($image);
        } finally {
            imagedestroy($image);
        }

        return $encoded === null ? null : ['bytes' => $encoded, 'ext' => 'gif', 'mime' => 'image/gif'];
    }

    /** @param array<string, mixed> $watermark */
    private function drawWatermark(GdImage $image, array $watermark): void
    {
        if (($watermark['enabled'] ?? false) !== true) {
            return;
        }

        if (($watermark['mode'] ?? 'text') === 'image') {
            $overlay = @imagecreatefromstring((string) ($watermark['image_bytes'] ?? ''));
            if (!$overlay instanceof GdImage) {
                throw new \RuntimeException('Watermark image cannot be decoded');
            }
            try {
                $overlayWidth  = imagesx($overlay);
                $overlayHeight = imagesy($overlay);
                $width         = imagesx($image);
                $height        = imagesy($image);
                if ($overlayWidth > $width || $overlayHeight > $height) {
                    return;
                }
                $location = max(1, min(9, (int) ($watermark['location'] ?? 7)));
                $column   = ($location - 1) % 3;
                $row      = intdiv($location - 1, 3);
                $left     = (int) (($width - $overlayWidth) * $column / 2);
                $top      = (int) (($height - $overlayHeight) * $row / 2);
                imagealphablending($image, true);
                imagecopy($image, $overlay, $left, $top, 0, 0, $overlayWidth, $overlayHeight);
            } finally {
                imagedestroy($overlay);
            }

            return;
        }

        $content = (string) ($watermark['content'] ?? '');
        $size    = (int) ($watermark['size'] ?? 0);
        if ($content === '' || $size < 1) {
            return;
        }

        $font = dirname(__DIR__, 4) . '/resources/fonts/NotoSansCJKsc-Regular.otf';
        if (!function_exists('imagettftext') || !is_readable($font)) {
            throw new \RuntimeException('Watermark font or FreeType support is unavailable');
        }

        $box = imagettfbbox($size, 0, $font, $content);
        if ($box === false) {
            throw new \RuntimeException('Watermark text cannot be measured');
        }

        $left       = min($box[0], $box[2], $box[4], $box[6]);
        $top        = min($box[1], $box[3], $box[5], $box[7]);
        $textWidth  = max($box[0], $box[2], $box[4], $box[6]) - $left;
        $textHeight = max($box[1], $box[3], $box[5], $box[7]) - $top;
        $width      = imagesx($image);
        $height     = imagesy($image);
        $margin     = 0;
        if ($textWidth + $margin * 2 > $width || $textHeight + $margin * 2 > $height) {
            return;
        }

        $location = max(1, min(9, (int) ($watermark['location'] ?? 7)));
        $column   = ($location - 1) % 3;
        $row      = intdiv($location - 1, 3);
        $x        = $column === 0 ? $margin : ($column === 1 ? (int) (($width - $textWidth) / 2) : $width - $textWidth - $margin);
        $baseline = $row    === 0 ? $textHeight + $margin : ($row === 1 ? (int) (($height + $textHeight) / 2) : $height - $margin);

        $color = ltrim((string) ($watermark['color'] ?? '#FF0000'), '#');
        if (!preg_match('/^[0-9a-fA-F]{6}$/', $color)) {
            $color = 'FF0000';
        }
        $red   = (int) hexdec(substr($color, 0, 2));
        $green = (int) hexdec(substr($color, 2, 2));
        $blue  = (int) hexdec(substr($color, 4, 2));
        assert($red >= 0 && $red <= 255 && $green >= 0 && $green <= 255 && $blue >= 0 && $blue <= 255);
        $allocated = imagecolorallocate($image, $red, $green, $blue);
        if ($allocated !== false) {
            $y = $baseline - $textHeight;
            if (imagettftext($image, $size, 0, (int) ($x - $left), (int) ($y - $top), $allocated, $font, $content) === false) {
                throw new \RuntimeException('Watermark text cannot be rendered');
            }
        }
    }

    /**
     * 整图拉伸到 `$width`x`$height`（不保持宽高比），销毁原图资源，返回
     * 拉伸后的新资源——调用方 `process()` 把返回值重新赋回局部变量
     * `$image`，`finally` 块的 `imagedestroy($image)` 因此销毁的是拉伸后
     * 的资源，原图资源已经在本方法内部销毁，不会重复销毁/泄漏。
     */
    private function resize(GdImage $source, int $width, int $height): GdImage
    {
        // 调用方（UserPortraitService::parsePortraitSize()）已保证 >= 1，这里
        // 再夹一次纯粹是为了满足 imagecreatetruecolor() 的 int<1,max> 类型声明
        // （phpstan 静态分析看不到跨类的调用方保证），不是新增的业务钳制。
        $width  = max(1, $width);
        $height = max(1, $height);

        $target = imagecreatetruecolor($width, $height);
        imagesavealpha($target, true);
        imagealphablending($target, false);

        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        imagedestroy($source);

        return $target;
    }

    /**
     * JPEG 不支持 alpha 通道，`imagejpeg()` 会把未设置颜色的透明区域渲染成
     * 黑色——先铺白底再把原图合成上去，避免视觉上出现意外的黑块。
     */
    private function encodeJpeg(GdImage $image, int $quality): ?string
    {
        $width  = imagesx($image);
        $height = imagesy($image);

        $flattened = imagecreatetruecolor($width, $height);
        $white     = imagecolorallocate($flattened, 255, 255, 255);
        imagefill($flattened, 0, 0, $white === false ? 0 : $white);
        imagecopy($flattened, $image, 0, 0, 0, 0, $width, $height);

        ob_start();
        $ok   = imagejpeg($flattened, null, $quality);
        $data = ob_get_clean();
        imagedestroy($flattened);

        return $ok && is_string($data) ? $data : null;
    }

    /**
     * PNG 是无损格式，没有"质量"概念——`config.upload.image_quality`
     * （1-100，数值越大越好）线性映射到 GD 的压缩级别（0-9，数值越大压缩
     * 越狠、文件越小），映射方向相反：质量参数越高，这里换算出的压缩级别
     * 越低。
     */
    private function encodePng(GdImage $image, int $quality): ?string
    {
        $compression = (int) round((100 - $quality) / 100 * 9);
        $compression = max(0, min(9, $compression));

        ob_start();
        $ok   = imagepng($image, null, $compression);
        $data = ob_get_clean();

        return $ok && is_string($data) ? $data : null;
    }

    /** GIF 调色板格式没有质量/压缩参数可调。 */
    private function encodeGif(GdImage $image): ?string
    {
        ob_start();
        $ok   = imagegif($image);
        $data = ob_get_clean();

        return $ok && is_string($data) ? $data : null;
    }

    private function encodeWebp(GdImage $image, int $quality): ?string
    {
        if (!function_exists('imagewebp')) {
            return null;
        }

        ob_start();
        $ok   = imagewebp($image, null, $quality);
        $data = ob_get_clean();

        return $ok && is_string($data) ? $data : null;
    }
}
