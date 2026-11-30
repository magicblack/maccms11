<?php

declare(strict_types=1);

namespace migration\support;

use migration\Report;
use migration\ReportCode;

/**
 * v10 站点根目录解析（阶段 2E1 计划「做法」第 1/3 条）：`player`/`play_server`/
 * `downloader` 三个字典迁移步骤共用——未配置（`V10_SITE_ROOT`/`--v10-root`
 * 均为空）或目录不存在时报 `v10_site_root_missing` 并让调用方跳过该步骤，
 * 不影响其它步骤。
 */
final class V10SiteRoot
{
    public static function resolve(string $configuredRoot, string $step, Report $report): ?string
    {
        if ($configuredRoot === '') {
            $report->error($step, ReportCode::V10_SITE_ROOT_MISSING, 'v10', 0, '未配置 V10_SITE_ROOT，且命令未提供 --v10-root，本步骤已跳过');

            return null;
        }

        $real = realpath($configuredRoot);
        if ($real === false || !is_dir($real)) {
            $report->error($step, ReportCode::V10_SITE_ROOT_MISSING, 'v10', 0, "v10 站点根目录不存在：{$configuredRoot}，本步骤已跳过");

            return null;
        }

        return $real;
    }

    /**
     * `<root>/static/player/<code>.js`：`realpath()` 后必须仍落在
     * `<root>/static/player/` 目录内，防 `../` 路径穿越（阶段 2E1 计划「做法」
     * 第 3 条，即便调用方传入的 `$code` 已经过字典 code 规则校验、structurally
     * 不含 `/`/`.`，这里仍然做一次独立的路径越界检查——纵深防御，不假设上游
     * 校验永远不会被绕过或改动）。目录不存在、文件不存在、或最终路径跑出目标
     * 目录，一律返回 `null`（调用方按"js 缺失"处理，不报错）。
     */
    public static function resolvePlayerJsPath(string $root, string $code): ?string
    {
        $dir = realpath($root . '/static/player');
        if ($dir === false) {
            return null;
        }

        $candidate = $dir . \DIRECTORY_SEPARATOR . $code . '.js';
        if (!is_file($candidate)) {
            return null;
        }

        $real = realpath($candidate);
        if ($real === false) {
            return null;
        }

        if (!str_starts_with($real, $dir . \DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $real;
    }
}
