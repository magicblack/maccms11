<?php

declare(strict_types=1);

namespace app\common\service\upload;

/**
 * 动图 WebP 超过 {@see AnimatedWebpSanitizer} 的帧数/画布面积/总像素·帧
 * 上限。上传接口把它映射成 422
 * `upload_webp_too_complex`。
 */
final class WebpAnimationLimitExceededException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('WebP animation exceeds processing limits');
    }
}
