<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * `RandomSource` 的生产实现，唯一职责就是转调 `random_bytes()`。
 *
 * 刻意保持方法体只有这一行：测试对本文件做源码级断言（确认调用的字面是
 * `random_bytes(` 而不是 `mt_rand()` 之类的非密码学安全 PRNG）时，方法
 * 越"薄"，断言就越精确、越不脆弱。禁止在这里叠加任何其他逻辑。
 */
final class SystemRandomSource implements RandomSource
{
    /**
     * @param positive-int $length
     */
    public function bytes(int $length): string
    {
        return random_bytes($length);
    }
}
