<?php

declare(strict_types=1);

namespace app\common\service\bulkio;

use RuntimeException;

/**
 * 导入某一行失败：行级原因，`code` 是稳定的短码，`message` 是给站长看的诊断文本（中文，不进语言包）。
 */
final class BulkRowException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
