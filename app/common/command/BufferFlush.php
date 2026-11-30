<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\buffer\BufferFlushService;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\Output;
use think\db\exception\DuplicateException;
use think\facade\Log;

/**
 * `php think buffer:flush <name>`（2026-09-11 计划「异步批量写入」/
 * 「阶段 2D」2D1「组件」）：把一个累加计数缓冲从 Valkey 刷写进业务表。
 * `name` 必须是 `config/buffer.php` 注册表里的键，未登记直接报错退出
 * （非 0 退出码），不做动态拼接。
 *
 * 独立审核第一轮 P1-1 点 3：`BufferFlushService::flush()` 内部已经会捕获
 * 「被并发接管」的唯一键冲突信号并优雅返回（`aborted=true`），这里额外
 * 兜底捕获 `DuplicateException`（纵深防御——万一将来某处调用路径遗漏了
 * 内部捕获），同样记 warning、正常退出，不裸抛异常炸掉命令。
 */
final class BufferFlush extends Command
{
    protected function configure(): void
    {
        $this->setName('buffer:flush')
            ->addArgument('name', Argument::REQUIRED, '缓冲名（config/buffer.php 注册表内的 name）')
            ->setDescription('把一个累加计数缓冲从 Valkey 刷写进业务表');
    }

    protected function execute(Input $input, Output $output): int
    {
        $name = (string) $input->getArgument('name');

        /** @var BufferFlushService $service */
        $service = app(BufferFlushService::class);

        try {
            $start  = microtime(true);
            $result = $service->flush($name);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        } catch (DuplicateException $e) {
            Log::record('buffer:flush 捕获到唯一键冲突（被并发接管），安全退出：' . $e->getMessage(), 'warning');
            $output->writeln('<comment>检测到被并发接管，本次安全中止</comment>');

            return 0;
        }

        if (!$result['locked']) {
            $output->writeln('<comment>已有刷写者，本次跳过</comment>');

            return 0;
        }

        $elapsedMs = (int) round((microtime(true) - $start) * 1000);

        if ($result['aborted']) {
            $output->writeln(sprintf(
                '<comment>刷写中途安全中止（锁被并发接管）：已处理 %d 个批次，%d 行，耗时 %dms，剩余数据留待下一轮</comment>',
                $result['batches'],
                $result['rows'],
                $elapsedMs,
            ));

            return 0;
        }

        $output->writeln(sprintf(
            '<info>刷写完成：%d 个批次，%d 行，耗时 %dms</info>',
            $result['batches'],
            $result['rows'],
            $elapsedMs,
        ));

        return 0;
    }
}
