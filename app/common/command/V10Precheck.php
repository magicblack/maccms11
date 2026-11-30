<?php

declare(strict_types=1);

namespace app\common\command;

use migration\Report;
use migration\ReportCode;
use migration\StepRegistry;
use migration\support\PrecheckLookup;
use migration\support\ReportFiles;
use migration\support\V10AccountAudit;
use migration\support\V10ConnectionProbe;
use migration\support\V10EnvironmentCheck;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Config;

/**
 * `php think v10:precheck [--step=<name>] [--report=<path>]`（计划「命令」一节）。
 * 只读扫描 v10 源库，产出诊断报告；CLI 对 v10 连接零写操作。
 *
 * ：不带 `--step` 的整体预检另做环境检查（`V10EnvironmentCheck`：v10 版本、缺表缺列、字符集、
 * 对象存储写入探测——唯一的写操作落在 v11 自己的对象存储，写完即删）；报告里有任何 error 就退出 1；
 * 报告总会落盘（不传 `--report` 时写系统临时目录），旁边一份中文 Markdown。
 */
final class V10Precheck extends Command
{
    protected function configure(): void
    {
        $this->setName('v10:precheck')
            ->addOption('step', null, Option::VALUE_OPTIONAL, '只预检指定步骤')
            ->addOption('report', null, Option::VALUE_OPTIONAL, '报告 JSON 输出路径（同目录另写一份同名 .md 中文待办；不传时写到系统临时目录）')
            ->addOption('v10-root', null, Option::VALUE_OPTIONAL, 'v10 站点根目录，覆盖 .env 的 V10_SITE_ROOT（字典与 custom_schedule_task 文件步骤用）')
            ->setDescription('只读预检 v10 源库数据，产出迁移前诊断报告');
    }

    protected function execute(Input $input, Output $output): int
    {
        $report = new Report();

        // 发布后 QA 修复：源库连不上时，下面 `$step->precheck()` 里的
        // `Db::connect('v10')->...` 会抛未捕获的 think\db\exception\PDOException，
        // 一路传到 think 控制台默认异常处理器（打印异常框、退出码 255）。先探测
        // 一次连接，连不上直接报错退出，不再走到任何一步（见 V10ConnectionProbe
        // 类文档）。
        if (!V10ConnectionProbe::check($report)) {
            $output->writeln('<error>无法连接 v10 源库，请检查 .env 的 V10_DB_*</error>');

            return $this->finish($report, $input, $output);
        }

        // 独立审核第三轮 P2-6：v10 连接的会话级 READ ONLY 只是兜底，账号本身
        // 权限过大时随时可能被绕过，precheck 阶段顺带审计一次并报 warn。
        (new V10AccountAudit())->check($report);

        // 独立审核 QA 修复 P2-2：上面的探测只挡得住"整体连不上"这一种情况；
        // 单个步骤在 precheck() 内部真正执行到一半才失败（如某张源表在探测
        // 之后、这一步查询之前恰好被删掉/改名）此前完全没有兜底，会一路
        // 未捕获传到 think 控制台默认异常处理器（同样是异常框、退出码 255）。
        // 仿 v10:migrate 的步骤级兜底：某一步失败记一条 step_failed，继续跑
        // 其它步骤，不让一个步骤的失败挡住整次 precheck 的诊断信息。
        $v10Root  = $input->getOption('v10-root');
        $v10Root  = is_string($v10Root) && $v10Root !== '' ? $v10Root : null;
        $onlyStep = $input->getOption('step');
        $onlyStep = is_string($onlyStep) && $onlyStep !== '' ? $onlyStep : null;

        $steps = array_values(array_filter(
            StepRegistry::all($this->app, $v10Root),
            static fn (\migration\Step $step): bool => $onlyStep === null || $step->name() === $onlyStep,
        ));
        if ($steps === []) {
            $output->writeln('<error>未匹配到任何步骤：' . (string) $onlyStep . '</error>');

            return 1;
        }

        if ($onlyStep === null) {
            $root = $v10Root ?? (string) Config::get('migration.v10_site_root', '');
            try {
                V10EnvironmentCheck::runAll($report, $root);
            } catch (\Throwable $e) {
                $report->error('environment', ReportCode::STEP_FAILED, 'environment', 0, get_class($e) . ': ' . $e->getMessage());
            }
        }

        // ：步骤预检读「上游步骤跑完后目标库会有的值」，每次预检重新计算。
        PrecheckLookup::reset();
        foreach ($steps as $step) {
            try {
                $step->precheck($report);
            } catch (\Throwable $e) {
                $report->error($step->name(), ReportCode::STEP_FAILED, $step->name(), 0, get_class($e) . ': ' . $e->getMessage());
                $output->writeln('<error>步骤 ' . $step->name() . ' 预检失败：' . $e->getMessage() . '</error>');
            }
        }

        return $this->finish($report, $input, $output);
    }

    /** 写报告、打印汇总；任何 error → 退出 1。 */
    private function finish(Report $report, Input $input, Output $output): int
    {
        $errors = $report->countByLevel(Report::LEVEL_ERROR);
        $output->writeln(sprintf(
            '统计：info=%d warn=%d error=%d',
            $report->countByLevel(Report::LEVEL_INFO),
            $report->countByLevel(Report::LEVEL_WARN),
            $errors,
        ));

        // 缺表缺列等环境类 error 逐条打到终端，不用打开报告也能看到表名。
        foreach ($report->entries() as $entry) {
            if ($entry['step'] === 'environment' && $entry['level'] === Report::LEVEL_ERROR) {
                $output->writeln(sprintf('<error>[%s] %s</error>', $entry['code'], $entry['detail']));
            }
        }

        $path  = $input->getOption('report');
        $files = ReportFiles::write($report, is_string($path) ? $path : null, 'precheck', 'v10 迁移预检报告');
        $output->writeln('报告已写入：' . $files['json']);
        $output->writeln('待处理事项：' . $files['markdown']);

        $output->writeln($errors > 0 ? "预检完成，有 {$errors} 个 error 需要处理" : '预检完成，无 error');

        return $errors > 0 ? 1 : 0;
    }
}
