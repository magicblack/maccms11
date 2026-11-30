<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\KlassService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think class:recount`：按 `content_class` 实际引用数重算全部扩展分类的
 * `use_count`。与 `TagRecount`（`tag:recount`）同口径。
 */
final class ClassRecount extends Command
{
    protected function configure(): void
    {
        $this->setName('class:recount')
            ->setDescription('按 content_class 实际引用数重算扩展分类 use_count');
    }

    protected function execute(Input $input, Output $output): int
    {
        (new KlassService())->recount();

        $output->writeln('<info>扩展分类 use_count 重算完成</info>');

        return 0;
    }
}
