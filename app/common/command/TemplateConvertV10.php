<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\template\v10convert\V10PackConverter;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think template:convert-v10 <v10 模板目录> <输出目录>`：把 v10 自定义/第三方模板（ThinkPHP `.html` 语法）转换成
 * v11 Twig 模板包。输入只读；输出目录必须不存在或为空。转换报告（Markdown）写到 `--report`，缺省 `<输出目录>.report.md`（包外）。
 *
 * 退出码：0 转换完成（报告里可能有需要手改的项）；1 参数或目录不对。
 */
final class TemplateConvertV10 extends Command
{
    protected function configure(): void
    {
        $this->setName('template:convert-v10')
            ->addArgument('src', Argument::REQUIRED, 'v10 模板目录（含 html/ 的那一层，如 template/default）')
            ->addArgument('dst', Argument::REQUIRED, '输出目录（不存在或为空）')
            ->addOption('report', null, Option::VALUE_REQUIRED, '转换报告路径（Markdown），缺省 <输出目录>.report.md')
            ->setDescription('把 v10 模板（ThinkPHP .html）转换成 v11 Twig 模板包，并列出需要手改的标签');
    }

    protected function execute(Input $input, Output $output): int
    {
        $src    = (string) $input->getArgument('src');
        $dst    = rtrim((string) $input->getArgument('dst'), '/');
        $report = $input->getOption('report');
        $report = is_string($report) && $report !== '' ? $report : $dst . '.report.md';

        try {
            $result = (new V10PackConverter())->convert($src, $dst);
        } catch (\RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        file_put_contents($report, $result->toMarkdown());
        $output->writeln($result->summaryLine());
        $output->writeln('转换报告：' . $report);

        return 0;
    }
}
