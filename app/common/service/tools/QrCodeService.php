<?php

declare(strict_types=1);

namespace app\common\service\tools;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QRCodeException;
use chillerlan\QRCode\QROptions;
use Closure;

final class QrCodeService
{
    public const MAX_BYTES = 2331;

    /** @param (Closure(string): string)|null $renderer */
    public function __construct(private readonly ?Closure $renderer = null)
    {
    }

    public function png(string $text): string
    {
        if (strlen($text) > self::MAX_BYTES) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (filter_var($text, FILTER_VALIDATE_URL) === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($this->renderer !== null) {
            return ($this->renderer)($text);
        }

        $options = new QROptions([
            'outputInterface'  => QRGdImagePNG::class,
            'outputBase64'     => false,
            'returnResource'   => false,
            'cachefile'        => null,
            'eccLevel'         => EccLevel::M,
            'scale'            => 10,
            'addQuietzone'     => true,
            'quietzoneSize'    => 2,
            'imageTransparent' => false,
        ]);
        try {
            $image = (new QRCode($options))->addByteSegment($text)->render();
        } catch (QRCodeException) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $image;
    }
}
