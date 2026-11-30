<?php

declare(strict_types=1);

namespace migration;

/** `ProgressReporting` 的默认实现。 */
trait ReportsProgress
{
    private ?\Closure $progressCallback = null;

    public function setProgressCallback(?\Closure $callback): void
    {
        $this->progressCallback = $callback;
    }

    private function tickProgress(int $rows): void
    {
        if ($this->progressCallback !== null) {
            ($this->progressCallback)($rows);
        }
    }
}
