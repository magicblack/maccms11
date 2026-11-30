<?php

declare(strict_types=1);

namespace app\common\service\update;

use RuntimeException;

/**
 * 验签/可信根/下载校验的拒绝。
 *
 * 只携带协议错误码与可公开的定位信息；**不得**把签名、密钥、清单正文或上游响应体放进 message/context，
 * 这些内容会进日志与接口响应（协议 §14.2）。
 */
final class UpdateVerificationException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly ?string $detail = null,
    ) {
        parent::__construct($errorCode . ($detail !== null && $detail !== '' ? ': ' . $detail : ''));
    }
}
