<?php

declare(strict_types=1);

namespace migration\support;

use migration\Report;
use migration\ReportMarkdown;

/**
 * ：`v10:migrate`/`v10:precheck` 的报告落盘。
 *
 * 不传 `--report` 时写到系统临时目录 `v10-<kind>-report-<YmdHis>-<随机>.json`——迁移是一次性的运维命令，
 * 报告属于临时产物（无状态口径的「临时目录除外」）。同目录同名 `.md` 是中文「需要你处理的事项」。
 */
final class ReportFiles
{
    /** @return array{json: string, markdown: string} */
    public static function write(Report $report, ?string $path, string $kind, string $title): array
    {
        if ($path === null || $path === '') {
            $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
                . sprintf('v10-%s-report-%s-%s.json', $kind, date('YmdHis'), bin2hex(random_bytes(3)));
        }
        $markdown = str_ends_with($path, '.json') ? substr($path, 0, -5) . '.md' : $path . '.md';

        $report->writeTo($path);
        file_put_contents($markdown, ReportMarkdown::render($report, $title, $path));

        return ['json' => $path, 'markdown' => $markdown];
    }
}
