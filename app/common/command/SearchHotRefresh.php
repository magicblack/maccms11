<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\SearchService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think search:hot-refresh`：把搜索关键词缓冲（`search_query_log`）同步刷进库，
 * 前台 `GET /api/search/hot` 与后台 `GET /admin/search-logs` 随之更新。由 scheduler 每轮触发
 * （`ScheduleRegistry` 的 `search_hot_refresh`），后台「刷新热词」按钮走同一个
 * {@see SearchService::refreshHotWords()}。
 */
final class SearchHotRefresh extends Command
{
    protected function configure(): void
    {
        $this->setName('search:hot-refresh')
            ->setDescription('把搜索关键词缓冲刷进搜索日志表，更新前台热搜词');
    }

    protected function execute(Input $input, Output $output): int
    {
        $result = app(SearchService::class)->refreshHotWords();

        if (!$result['locked']) {
            $output->writeln('<comment>已有刷写者在处理搜索关键词缓冲，本次跳过</comment>');

            return 0;
        }

        // aborted（锁被并发接管）与 `buffer:flush` 一致：安全中止、剩余留待下一轮，不算失败。
        $output->writeln(sprintf(
            '<%1$s>搜索关键词缓冲：%2$d 个批次，%3$d 行%4$s</%1$s>',
            $result['aborted'] ? 'comment' : 'info',
            $result['batches'],
            $result['rows'],
            $result['aborted'] ? '（锁被并发接管，剩余留待下一轮）' : '',
        ));

        return 0;
    }
}
