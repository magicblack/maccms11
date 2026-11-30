<?php

declare(strict_types=1);

namespace app\common\service\ai;

use RuntimeException;

/** 语音转写上游返回错误或响应无法识别。`reason` 只给内部日志，不对会员展示。 */
final class AiAsrException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
