<?php

declare(strict_types=1);

namespace app\common\command;

use migration\Report;
use migration\support\PostMigrate;
use migration\support\ReportFiles;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think v10:post-migrate`：执行 v10 迁移的后续操作——缓存失效、标签与扩展分类计数、
 * Meili 重建、质量分重算、会员画像、sitemap（`migration\support\PostMigrate`，与 `v10:migrate`
 * 全量运行结束时执行的是同一组）。分步迁移（`--step` 或 `--skip-post`）完成后运行一次。
 *
 * 报告与退出码口径同 `v10:migrate`：报告落盘（不传 `--report` 时写系统临时目录），任何 error → 退出 1。
 */
final class V10PostMigrate extends Command
{
    protected function configure(): void
    {
        $this->setName('v10:post-migrate')
            ->addOption('report', null, Option::VALUE_OPTIONAL, '报告 JSON 输出路径（同目录另写一份同名 .md 中文待办；不传时写到系统临时目录）')
            ->setDescription('执行 v10 迁移的后续操作（刷新缓存、重建搜索索引、重算计数与画像、生成 sitemap）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $report = new Report();
        PostMigrate::run($report, $output);

        $errors = $report->countByLevel(Report::LEVEL_ERROR);
        $path   = $input->getOption('report');
        $files  = ReportFiles::write($report, is_string($path) ? $path : null, 'post-migrate', 'v10 迁移后续操作报告');
        $output->writeln('报告已写入：' . $files['json']);
        $output->writeln('待处理事项：' . $files['markdown']);
        $output->writeln($errors > 0 ? "后续操作完成，有 {$errors} 个 error 需要处理" : '后续操作完成，无 error');

        return $errors > 0 ? 1 : 0;
    }
}
