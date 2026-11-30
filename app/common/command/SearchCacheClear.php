<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\SearchService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think search:cache-clear`（阶段 5B「搜索缓存」计划「过期清理命令」）：
 * 清理 `vod_search` 表里已过期的缓存行（`updated_at` 早于当前
 * `config.search.cache_minutes` 窗口，判定逻辑见
 * `SearchService::clearExpiredCache()`），不动未过期行。无入参，供
 * scheduler 角色定期调度。
 */
final class SearchCacheClear extends Command
{
    protected function configure(): void
    {
        $this->setName('search:cache-clear')
            ->setDescription('清理 vod_search 表里已过期的搜索结果缓存行');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var SearchService $service */
        $service = app(SearchService::class);
        $count   = $service->clearExpiredCache();

        $output->writeln(sprintf('<info>已清理 %d 行过期搜索缓存</info>', $count));

        return 0;
    }
}
