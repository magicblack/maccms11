<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 可注入的时钟（阶段 9 任务包 9A「SSE 基础设施」新增）。
 *
 * `app\common\service\sse\SseHub` 的连接存活上限（`max_lifetime_sec`）、
 * 心跳间隔（`heartbeat_sec`）判断都依赖"现在几点"，直接调用 `microtime()`
 * 会让这两条时间相关的分支只能靠真的 `sleep()` 等待才能测到——本任务的
 * 硬性要求 3「必须可测」明确禁止这种写法。测试改为绑定
 * `app\common\util\FakeClock`（见 tests 目录），由测试代码显式推进时间。
 *
 * 生产环境的默认绑定见 `app\AppService::register()`，指向 `SystemClock`。
 */
interface Clock
{
    /**
     * 当前时间，Unix 时间戳（含小数秒，同 `microtime(true)`）。
     */
    public function now(): float;
}
