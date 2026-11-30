<?php

declare(strict_types=1);

namespace migration;

/**
 * ：分块步骤每处理完一块回调一次（参数是这一块的源行数），`v10:migrate` 据此每 N 块打印一行进度。
 * 实现方用 `ReportsProgress` trait；没设回调时不做任何事。
 */
interface ProgressReporting
{
    public function setProgressCallback(?\Closure $callback): void;
}
