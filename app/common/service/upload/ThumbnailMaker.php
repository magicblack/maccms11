<?php

declare(strict_types=1);

namespace app\common\service\upload;

use GdImage;

/**
 * 缩略图生成（，对齐总表 P2-5；v10 `application/common/model/Image.php:120-152` `makethumb()` 与
 * `vendor/topthink/think-image/src/Image.php:294-381` `thumb()`）。无状态、只在内存里处理字节串，不碰磁盘。
 *
 * `thumb_type` 六种语义逐字照 think-image：1 等比缩放（原图宽高都小于目标时原样输出，不放大）、2 缩放后居中填充白底到目标尺寸、
 * 3 居中裁剪、4 左上角裁剪、5 右下角裁剪、6 固定尺寸（忽略宽高比整图拉伸）。输出一律铺白底（think-image 的 `crop()` 同样铺白）。
 *
 * 与 v10 的差异（偏离类别 3「v10 明显缺陷」）：v10 `makethumb()` 对多组尺寸复用同一个 `$image` 对象，`thumb()` 会替换其内部图像，
 * 所以第二组尺寸是从第一组的缩略图继续缩的（`300x300,600x400` 时第二张因为「原图小于目标」被原样输出成 300x300）。这里每组都从原图出发。
 * GIF 只取第一帧，输出静态 GIF（v10 逐帧处理；缩略图用不着动画）。
 */
final class ThumbnailMaker
{
    public const TYPE_SCALING   = 1;
    public const TYPE_FILLED    = 2;
    public const TYPE_CENTER    = 3;
    public const TYPE_NORTHWEST = 4;
    public const TYPE_SOUTHEAST = 5;
    public const TYPE_FIXED     = 6;

    public function __construct(private readonly ImageRecoder $recoder)
    {
    }

    /**
     * 解析 `thumb_size`（`300x200,600x400`；只写一个数字时高 = 宽，`300x` 同）。保存时已校验，这里对非法段静默跳过。
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function parseSizes(string $spec): array
    {
        $sizes = [];
        foreach (explode(',', strtolower($spec)) as $group) {
            $parts  = explode('x', $group, 2);
            $width  = ctype_digit($parts[0]) ? (int) $parts[0] : 0;
            $height = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : $width;
            if ($width > 0 && $height > 0) {
                $sizes[] = [$width, $height];
            }
        }

        return $sizes;
    }

    /** v10 命名：`<原文件路径>_<宽>x<高>.<原扩展名>`（原路径已含扩展名，如 `a/b.jpg_300x300.jpg`）。 */
    public static function keyFor(string $path, int $width, int $height, string $ext): string
    {
        return $path . '_' . $width . 'x' . $height . '.' . $ext;
    }

    /**
     * @param list<array{0: int, 1: int}> $sizes
     *
     * @return list<array{width: int, height: int, bytes: string}> 无法解码或编码失败的尺寸被跳过
     */
    public function make(string $bytes, string $ext, array $sizes, int $type, int $quality): array
    {
        $source = @imagecreatefromstring($bytes);
        if (!$source instanceof GdImage) {
            return [];
        }

        $result = [];
        try {
            foreach ($sizes as [$width, $height]) {
                $thumb = $this->thumb($source, $width, $height, $type);
                try {
                    $encoded = $this->recoder->encodeAs($thumb, $ext, $quality);
                } finally {
                    imagedestroy($thumb);
                }
                if ($encoded !== null) {
                    $result[] = ['width' => $width, 'height' => $height, 'bytes' => $encoded];
                }
            }
        } finally {
            imagedestroy($source);
        }

        return $result;
    }

    /** think-image `thumb()` + `crop()` 的数学，逐分支照抄；浮点按 GD 的 int 截断显式转换。 */
    private function thumb(GdImage $source, int $width, int $height, int $type): GdImage
    {
        $w = imagesx($source);
        $h = imagesy($source);

        switch ($type) {
            case self::TYPE_SCALING:
                if ($w < $width && $h < $height) {
                    return $this->canvas($source, $w, $h, 0, 0, $w, $h, $w, $h);
                }
                $scale = min($width / $w, $height / $h);

                return $this->canvas($source, max(1, (int) ($w * $scale)), max(1, (int) ($h * $scale)), 0, 0, $w, $h, $w, $h);

            case self::TYPE_FILLED:
                $scale = ($w < $width && $h < $height) ? 1 : min($width / $w, $height / $h);
                $newW  = max(1, (int) ($w * $scale));
                $newH  = max(1, (int) ($h * $scale));
                $image = imagecreatetruecolor(max(1, $width), max(1, $height));
                $this->fillWhite($image);
                imagecopyresampled($image, $source, (int) (($width - $w * $scale) / 2), (int) (($height - $h * $scale) / 2), 0, 0, $newW, $newH, $w, $h);

                return $image;

            case self::TYPE_CENTER:
                $scale = max($width / $w, $height / $h);
                $srcW  = $width  / $scale;
                $srcH  = $height / $scale;

                return $this->canvas($source, $width, $height, (int) (($w - $srcW) / 2), (int) (($h - $srcH) / 2), $srcW, $srcH, $w, $h);

            case self::TYPE_NORTHWEST:
                $scale = max($width / $w, $height / $h);

                return $this->canvas($source, $width, $height, 0, 0, $width / $scale, $height / $scale, $w, $h);

            case self::TYPE_SOUTHEAST:
                $scale = max($width / $w, $height / $h);
                $srcW  = $width  / $scale;
                $srcH  = $height / $scale;

                return $this->canvas($source, $width, $height, (int) ($w - $srcW), (int) ($h - $srcH), $srcW, $srcH, $w, $h);

            default: // TYPE_FIXED（保存时已限定 1~6）
                return $this->canvas($source, $width, $height, 0, 0, $w, $h, $w, $h);
        }
    }

    /** think-image `crop()`：白底画布 + `imagecopyresampled`。 */
    private function canvas(GdImage $source, int $dstW, int $dstH, int $srcX, int $srcY, float|int $srcW, float|int $srcH, int $fullW, int $fullH): GdImage
    {
        $image = imagecreatetruecolor(max(1, $dstW), max(1, $dstH));
        $this->fillWhite($image);
        imagecopyresampled($image, $source, 0, 0, max(0, $srcX), max(0, $srcY), $dstW, $dstH, max(1, min($fullW, (int) $srcW)), max(1, min($fullH, (int) $srcH)));

        return $image;
    }

    private function fillWhite(GdImage $image): void
    {
        $white = imagecolorallocate($image, 255, 255, 255);
        imagefill($image, 0, 0, $white === false ? 0 : $white);
    }
}
