<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * `RandomPercent` 的生产实现，唯一职责就是转调 `random_int(1, 100)`。
 *
 * 刻意保持方法体只有这一行，同 `SystemRandomSource` 的既定写法。
 */
final class SystemRandomPercent implements RandomPercent
{
    public function roll(): int
    {
        return random_int(1, 100);
    }
}
