<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\support\V10Tables;

/**
 * 源表是 v10 后期才加的时，旧版本 v10 没有这张表，
 * 步骤按无数据结束，不整步失败（同  的 `*_i18n` 步骤）。
 */
trait OptionalV10Source
{
    public function precheck(Report $report): void
    {
        if (V10Tables::exists($this->sourceTable())) {
            parent::precheck($report);
        }
    }

    public function run(Report $report): void
    {
        if (V10Tables::exists($this->sourceTable())) {
            parent::run($report);
        }
    }
}
