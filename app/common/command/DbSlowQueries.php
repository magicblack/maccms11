<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\database\SlowQueryReportService;
use InvalidArgumentException;
use RuntimeException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think db:slow-queries`：把慢查询按指纹归组输出，
 * 必要时直接 EXPLAIN。逻辑全在 {@see SlowQueryReportService}，本类只做
 * 选项解析、调用与渲染。
 *
 * 命令**不登记** `ScheduleRegistry`：它是无副作用的手工诊断命令，没有
 * 周期语义；登记进去会让后台「定时任务」页出现一条不该被定时触发的条目。
 * 只登记 `config/console.php`。
 */
final class DbSlowQueries extends Command
{
    protected function configure(): void
    {
        $this->setName('db:slow-queries')
            ->addOption('file', null, Option::VALUE_OPTIONAL, '慢日志路径；`-` 表示读 STDIN。不传则读 performance_schema')
            ->addOption('sort', null, Option::VALUE_OPTIONAL, '排序字段：total|avg|max|count|rows，默认 total')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, sprintf('输出条数 1-%d（越界拒绝），默认 20', SlowQueryReportService::MAX_LIMIT))
            ->addOption('min-ms', null, Option::VALUE_OPTIONAL, '只保留耗时不低于该毫秒数的语句，默认 0')
            ->addOption('explain', null, Option::VALUE_OPTIONAL, sprintf('对前 N 条 SELECT 样本执行 EXPLAIN（0-%d），默认 0', SlowQueryReportService::MAX_EXPLAIN))
            ->addOption('format', null, Option::VALUE_OPTIONAL, 'table|json，默认 table')
            ->setDescription('按指纹归组输出慢查询（慢日志或 performance_schema），可附 EXPLAIN');
    }

    protected function execute(Input $input, Output $output): int
    {
        $format = $input->getOption('format') ?? 'table';
        if (!in_array($format, ['table', 'json'], true)) {
            $output->writeln('<error>--format 只接受 table|json</error>');

            return 1;
        }

        try {
            $report = app(SlowQueryReportService::class)->build([
                'file'    => $this->stringOption($input, 'file'),
                'sort'    => (string) ($input->getOption('sort') ?? 'total'),
                'limit'   => $this->intOption($input, 'limit', 20),
                'minMs'   => $this->floatOption($input, 'min-ms', 0.0),
                'explain' => $this->intOption($input, 'explain', 0),
            ]);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        if ($format === 'json') {
            $output->writeln((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return 0;
        }

        $this->renderTable($report, $output);

        return 0;
    }

    /**
     * @param array{source: string, groups: list<array<string, mixed>>, explain: array<string, list<array<string, mixed>>>} $report
     */
    private function renderTable(array $report, Output $output): void
    {
        $output->writeln(sprintf('数据源：%s，共 %d 组', $report['source'], count($report['groups'])));
        if ($report['groups'] === []) {
            $output->writeln('没有符合条件的慢查询。');

            return;
        }

        $output->writeln(sprintf('%-6s %10s %10s %10s %8s %10s  %s', '次数', '总耗时ms', '平均ms', '最长ms', '扫描行', '返回行', '指纹'));
        foreach ($report['groups'] as $group) {
            $output->writeln(sprintf(
                '%-6d %10.2f %10.2f %10.2f %8d %10d  %s',
                (int) $group['count'],
                (float) $group['total_ms'],
                (float) $group['avg_ms'],
                (float) $group['max_ms'],
                (int) $group['rows_examined'],
                (int) $group['rows_sent'],
                $this->truncate((string) $group['fingerprint'], 160),
            ));
        }

        foreach ($report['explain'] as $fingerprint => $plan) {
            $output->writeln('');
            $output->writeln('EXPLAIN ' . $this->truncate((string) $fingerprint, 160));
            foreach ($plan as $row) {
                $output->writeln('  ' . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }
    }

    private function truncate(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }

    private function stringOption(Input $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function intOption(Input $input, string $name, int $default): int
    {
        $value = $input->getOption($name);
        if ($value === null || $value === '') {
            return $default;
        }

        $filtered = filter_var($value, FILTER_VALIDATE_INT);
        if ($filtered === false) {
            throw new InvalidArgumentException(sprintf('--%s 必须是整数', $name));
        }

        return (int) $filtered;
    }

    private function floatOption(Input $input, string $name, float $default): float
    {
        $value = $input->getOption($name);
        if ($value === null || $value === '') {
            return $default;
        }

        if (!is_numeric($value)) {
            throw new InvalidArgumentException(sprintf('--%s 必须是数字', $name));
        }

        return (float) $value;
    }
}
