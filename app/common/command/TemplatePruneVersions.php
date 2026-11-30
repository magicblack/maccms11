<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\template\TemplateVersionPruner;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think template:prune-versions`：回收对象存储里动态模板包的历史版本——每个包保留最近
 * `template.storage_keep_versions` 份加 `current.json` 指向的版本，并清理写入中断遗留的孤儿文件。规则见
 * {@see TemplateVersionPruner}。每日由 scheduler 触发（`ScheduleRegistry` 的 `template_prune_versions`），也可手工执行。
 * 份数只读配置、没有命令行参数：下限由配置层与回收器共同钳制，调用方无法传入会清空历史的值。
 */
final class TemplatePruneVersions extends Command
{
    protected function configure(): void
    {
        $this->setName('template:prune-versions')
            ->setDescription('回收对象存储里超出保留份数的动态模板包历史版本与写入中断遗留的孤儿文件');
    }

    protected function execute(Input $input, Output $output): int
    {
        $result = app(TemplateVersionPruner::class)->pruneAll();

        $output->writeln(sprintf(
            '<info>已处理 %d 个模板包，回收 %d 个历史版本、%d 个孤儿文件目录，失败 %d 项</info>',
            $result['packs'],
            $result['deleted_versions'],
            $result['deleted_orphans'],
            $result['failures'],
        ));

        return $result['failures'] > 0 ? 1 : 0;
    }
}
