<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\VodPublishService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think vod:publish-due [--limit=200]`（阶段 2B「影片核心」计划做法，
 * 由 scheduler 角色调度，本阶段只交付命令本身）。
 */
final class VodPublishDue extends Command
{
    protected function configure(): void
    {
        $this->setName('vod:publish-due')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '单次处理条数上限（1-500）', '200')
            ->setDescription('把到期的定时/草稿影片（status 3/4 且 published_at 已到）批量上架为已审');
    }

    protected function execute(Input $input, Output $output): int
    {
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 500) {
            $output->writeln('<error>--limit 必须是 1-500 之间的整数</error>');

            return 1;
        }

        /** @var VodPublishService $service */
        $service = app(VodPublishService::class);
        $count   = $service->publishDue($limit);

        $output->writeln(sprintf('<info>已上架 %d 条</info>', $count));

        return 0;
    }
}
