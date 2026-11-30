<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * `Clock` 的生产实现，直接读系统时间（见该接口文档）。
 */
final class SystemClock implements Clock
{
    public function now(): float
    {
        return microtime(true);
    }
}
