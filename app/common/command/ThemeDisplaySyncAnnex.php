<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\ThemeDisplayAnnexRefService;
use app\common\service\ThemeDisplayConfigService;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

final class ThemeDisplaySyncAnnex extends Command
{
    protected function configure(): void
    {
        $this->setName('theme-display:sync-annex')->setDescription('同步主题呈现配置图片的附件引用');
    }

    protected function execute(Input $input, Output $output): int
    {
        Db::transaction(function (): void {
            app(ThemeDisplayAnnexRefService::class)->reconcile(app(ThemeDisplayConfigService::class)->getForAnnexSync());
        });
        $output->writeln('<info>主题呈现配置附件引用已同步</info>');
        return 0;
    }
}
