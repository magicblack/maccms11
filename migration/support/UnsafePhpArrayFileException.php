<?php

declare(strict_types=1);

namespace migration\support;

/**
 * `PhpArrayFileReader` 遇到 token 白名单以外的内容，或结构不是一个合法的
 * `var_export` 数组字面量时抛出——调用方（迁移步骤）捕获后报
 * `migration\ReportCode::V10_CONFIG_FILE_UNSAFE` 并放弃整个文件，不写入任何行。
 */
final class UnsafePhpArrayFileException extends \RuntimeException
{
}
