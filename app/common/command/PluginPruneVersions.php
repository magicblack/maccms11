<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\plugin\market\PluginVersionPruner;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think plugin:prune-versions`：回收对象存储里市场插件的历史版本——每个插件保留最近
 * `plugin_market.storage_keep_versions` 份加当前运行的版本，并清理超过一小时的上传中断孤儿。规则见
 * {@see PluginVersionPruner}。每日由 scheduler 触发（`ScheduleRegistry` 的 `plugin_prune_versions`），也可手工执行。
 */
final class PluginPruneVersions extends Command
{
    protected function configure(): void
    {
        $this->setName('plugin:prune-versions')
            ->setDescription('回收对象存储里超出保留份数的市场插件历史版本与上传中断遗留的孤儿文件');
    }

    protected function execute(Input $input, Output $output): int
    {
        $result = app(PluginVersionPruner::class)->pruneAll();

        $output->writeln(sprintf(
            '<info>已处理 %d 个插件，回收 %d 个历史版本、%d 个孤儿文件目录，失败 %d 项</info>',
            $result['slugs'],
            $result['deleted_versions'],
            $result['deleted_orphans'],
            $result['failures'],
        ));

        return $result['failures'] > 0 ? 1 : 0;
    }
}
