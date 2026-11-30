<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\TagService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think tag:recount`（阶段 1「配置入库」计划做法第 5 条）：按 `content_tag`
 * 实际引用数重算全部标签的 `use_count`。
 */
final class TagRecount extends Command
{
    protected function configure(): void
    {
        $this->setName('tag:recount')
            ->setDescription('按 content_tag 实际引用数重算标签 use_count');
    }

    protected function execute(Input $input, Output $output): int
    {
        (new TagService())->recount();

        $output->writeln('<info>标签 use_count 重算完成</info>');

        return 0;
    }
}
