<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\security\IpBlockService;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use Throwable;

/**
 * `php think security:ip-block-sync`：以 `ip_block` 表为准重建 Valkey 里的活跃封禁。
 *
 * 判定的唯一数据源是 Valkey；Valkey 重启/清库后，永久名单（v10 `black_ip_list` 迁移而来、手动 `permanent`）会
 * 静默失效，所以每小时跑一次（`ScheduleRegistry::ip_block_sync`），迁移完成后也要手动跑一次。幂等。
 *
 * Valkey 不可达时退出码 1 并把错误打到输出；请求路径不受影响（`IpAccessGuard` 仍 fail-open）。
 */
final class IpBlockSync extends Command
{
    protected function configure(): void
    {
        $this->setName('security:ip-block-sync')
            ->setDescription('以 ip_block 表为准重建 Valkey 里的活跃 IP 封禁（Valkey 丢失后恢复永久名单）');
    }

    protected function execute(Input $input, Output $output): int
    {
        try {
            $result = app(IpBlockService::class)->syncActiveFromDb();
        } catch (Throwable $e) {
            $output->writeln('<error>同步失败（Valkey 不可达或写入出错）：' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(sprintf('<info>已同步：生效 %d 条，摘除 %d 条</info>', $result['activated'], $result['removed']));

        return 0;
    }
}
