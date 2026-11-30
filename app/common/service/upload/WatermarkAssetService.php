<?php

declare(strict_types=1);

namespace app\common\service\upload;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use finfo;
use think\facade\Db;
use think\facade\Filesystem;
use Throwable;

final class WatermarkAssetService
{
    public const MAX_BYTES  = 2097152;
    public const MAX_PIXELS = 1000000;

    public function load(int $annexId): string
    {
        $row = Db::name('annex')->where('id', $annexId)->find();
        if ($row === null || $row['disk'] !== 's3' || !preg_match('#^uploads/[0-9]{8}/[a-f0-9]{64}\.(jpg|png|gif|webp)$#D', (string) $row['path'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        try {
            $stream = Filesystem::disk('s3')->readStream((string) $row['path']);
            if (!is_resource($stream)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            try {
                $bytes = stream_get_contents($stream, self::MAX_BYTES + 1);
            } finally {
                fclose($stream);
            }
        } catch (Throwable $error) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $info = @getimagesizefromstring($bytes);
        if (!is_string($mime) || !ImageRecoder::supportsMime($mime) || $info === false || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        imagedestroy($image);

        return $bytes;
    }
}
