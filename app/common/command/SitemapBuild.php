<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\seo\SitemapBuildService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think sitemap:build`（阶段 14「SEO、静态化、多域名」计划任务包
 * 14C，v11 取舍 4）：按域名生成 sitemap 分片 + 索引，产物落对象存储。
 * scheduler 定时调用与 `POST /admin/sitemaps/build`（经
 * `ScheduleService::trigger('sitemap_build', ...)` 入队）都执行同一个
 * 命令类，业务逻辑全在 `SitemapBuildService::build()`，本类只负责打印
 * 摘要。
 */
final class SitemapBuild extends Command
{
    protected function configure(): void
    {
        $this->setName('sitemap:build')
            ->setDescription('生成各域名的 sitemap 分片与索引，产物写入对象存储');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var SitemapBuildService $service */
        $service   = app(SitemapBuildService::class);
        $summaries = $service->build();

        if ($summaries === []) {
            $output->writeln('<info>没有可生成 sitemap 的域名（未配置站点主域，也没有已启用的绑定域名）</info>');

            return 0;
        }

        foreach ($summaries as $summary) {
            $output->writeln(sprintf(
                '<info>domain=%s bind_type=%s shard_count=%d url_count=%d</info>',
                $summary['domain'],
                $summary['bind_type'],
                $summary['shard_count'],
                $summary['url_count'],
            ));
        }

        return 0;
    }
}
