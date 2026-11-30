<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\plugin\BuiltinPluginMigrateService;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think plugin:migrate [slug] [--check]`：给已安装（`status>=1`）的内置插件补跑随代码带来的新迁移。
 * 发布脚本在核心 `migrate:run` 之后执行它，健康检查用 `--check`（有待执行的迁移即退出码 1）。逻辑见 {@see BuiltinPluginMigrateService}。
 *
 * 退出码：任一插件迁移失败、`--check` 时有待执行的迁移、指定的 slug 未注册或未安装 → 1；否则 0。
 */
final class PluginMigrate extends Command
{
    protected function configure(): void
    {
        $this->setName('plugin:migrate')
            ->addArgument('slug', Argument::OPTIONAL, '只处理这一个插件（缺省为全部已安装的内置插件）')
            ->addOption('check', null, Option::VALUE_NONE, '只列出待执行的迁移，不执行；有待执行的迁移时退出码 1')
            ->setDescription('执行已安装内置插件尚未执行的迁移（安装后随代码更新带来的新迁移）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $slug  = $input->getArgument('slug');
        $slug  = is_string($slug) && $slug !== '' ? $slug : null;
        $check = (bool) $input->getOption('check');

        $service = app(BuiltinPluginMigrateService::class);
        try {
            $results = $check ? $service->check($slug) : $service->migrate($slug);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        if ($results === []) {
            $output->writeln('没有已安装的内置插件');

            return 0;
        }

        $exit = 0;
        foreach ($results as $r) {
            $versions = implode(', ', $r['versions']);
            if ($r['state'] === 'skipped') {
                $output->writeln("{$r['slug']}：{$r['message']}");
            } elseif ($r['state'] === 'failed') {
                $output->writeln("<error>{$r['slug']}：迁移失败：{$r['message']}</error>");
                $exit = 1;
            } elseif ($r['versions'] === []) {
                $output->writeln("{$r['slug']}：无待执行迁移");
            } elseif ($check) {
                $output->writeln("<comment>{$r['slug']}：待执行 " . count($r['versions']) . " 条：{$versions}</comment>");
                $exit = 1;
            } else {
                $output->writeln("<info>{$r['slug']}：已执行 " . count($r['versions']) . " 条：{$versions}</info>");
            }
        }

        return $exit;
    }
}
