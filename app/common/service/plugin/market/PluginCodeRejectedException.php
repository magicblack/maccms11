<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use RuntimeException;

final class PluginCodeRejectedException extends RuntimeException
{
    public function __construct(public readonly string $relativePath, public readonly int $lineNumber, string $construct)
    {
        parent::__construct('检测到危险 PHP 构造 ' . $construct . '，文件 ' . $relativePath . '，行号 ' . $lineNumber);
    }
}
