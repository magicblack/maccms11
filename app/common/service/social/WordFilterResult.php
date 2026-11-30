<?php

declare(strict_types=1);

namespace app\common\service\social;

/**
 * `WordFilterService::filter()` 的返回值：通过/拒绝二选一，通过时附带处理
 * （可能被替换过）后的文本。`$text` 在 `allowed=false` 时恒为空串——调用方
 * 不应该在拒绝分支读它，构造成空串只是避免未初始化属性，不代表"净化后的
 * 空文本"。
 */
final class WordFilterResult
{
    private function __construct(
        public readonly bool $allowed,
        public readonly string $text,
    ) {
    }

    public static function pass(string $text): self
    {
        return new self(true, $text);
    }

    public static function reject(): self
    {
        return new self(false, '');
    }
}
