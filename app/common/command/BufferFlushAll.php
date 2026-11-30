<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\buffer\BufferFlushService;
use app\common\buffer\BufferRegistry;
use app\common\service\schedule\ScheduleService;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\db\exception\DuplicateException;
use think\facade\Log;
use Throwable;

/**
 * `php think buffer:flush-all`（阶段 12「后台管理全集」计划任务包 12F
 * 「定时任务管理」）：按 `BufferRegistry::names()`（`config/buffer.php`
 * 注册表）遍历全部已登记缓冲名，逐个调用既有 `BufferFlushService::flush()`
 * ——与 `php think buffer:flush <name>` 走的是完全相同的刷写逻辑，本命令
 * 只是把 scheduler 现在"对每个缓冲名各跑一次 `buffer:flush`"这个循环收拢
 * 成一个可被 `app\common\service\schedule\ScheduleRegistry` 登记为单一
 * 任务（key `buffer_flush`）的入口，不新写任何刷写代码。
 *
 * 故障隔离必须与 scheduler 现在的行为等价：现在的 shell 循环是「对每个
 * 缓冲名各跑一次独立的 `buffer:flush <name>` 进程，单个进程崩溃/非零退出
 * 只影响它自己，不影响循环处理下一个缓冲名」。本命令把多次独立进程收拢
 * 成一次调用，因此必须自己承担原来"进程边界"提供的隔离——按缓冲名逐个
 * `try/catch (Throwable $e)`（而不只是 `DuplicateException`/
 * `InvalidArgumentException` 这两种预期内的异常），任何一个缓冲名刷写
 * 抛出任何异常都只记录 error 并继续处理下一个缓冲名，不能让后面的缓冲名
 * 因为前一个的异常而被跳过（阶段 12 协调者审核意见第 4 条）。
 *
 * **受启停开关约束的缓冲名**：`search_query_log` 归 `search_hot_refresh`
 * 这条可停用任务管（见 {@see self::TOGGLE_GATED_BUFFERS}）。站长停用「刷新热词」之后，本命令
 * 不再顺带把它刷进库，否则热词榜照样每分钟变化、开关形同虚设。被跳过的缓冲留在 Valkey 里不丢，
 * 重新启用后下一轮（或后台「刷新热词」手动入口，它不看开关）一并落库。读不到停用清单时
 * 同样跳过这些缓冲名并记错误日志（与 `schedule:tick` 对可停用项的处理一致：宁可晚刷，也不在
 * 站长已停用时照刷），其余缓冲名不受影响。
 */
final class BufferFlushAll extends Command
{
    /**
     * 缓冲名 => 管它的可停用任务 key（须是 `ScheduleRegistry` 里 `toggleable=true` 的条目）。
     *
     * @var array<string, string>
     */
    public const TOGGLE_GATED_BUFFERS = ['search_query_log' => 'search_hot_refresh'];

    protected function configure(): void
    {
        $this->setName('buffer:flush-all')
            ->setDescription('按注册表遍历全部已登记缓冲名，逐个刷写到业务表');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var BufferRegistry $registry */
        $registry = app(BufferRegistry::class);
        /** @var BufferFlushService $service */
        $service = app(BufferFlushService::class);

        // 只在注册表里确有受控缓冲名时才读一次停用清单；读失败时 $disabledKeys 为 null，受控缓冲名一律跳过。
        /** @var list<string>|null $disabledKeys */
        $disabledKeys = [];
        if (array_intersect($registry->names(), array_keys(self::TOGGLE_GATED_BUFFERS)) !== []) {
            try {
                $disabledKeys = app(ScheduleService::class)->disabledKeys();
            } catch (Throwable $e) {
                $disabledKeys = null;
                Log::record('buffer:flush-all 读取任务启停状态失败，本轮跳过受启停控制的缓冲名：' . $e->getMessage(), 'error');
            }
        }

        $flushed = 0;
        foreach ($registry->names() as $name) {
            $gate = self::TOGGLE_GATED_BUFFERS[$name] ?? null;
            if ($gate !== null && ($disabledKeys === null || in_array($gate, $disabledKeys, true))) {
                $output->writeln(sprintf('<comment>%s：任务 %s 已停用（或启停状态不可读），本轮跳过，缓冲保留</comment>', $name, $gate));

                continue;
            }

            try {
                $result = $service->flush($name);
            } catch (InvalidArgumentException $e) {
                $output->writeln('<error>' . $e->getMessage() . '</error>');

                continue;
            } catch (DuplicateException $e) {
                Log::record("buffer:flush-all 缓冲 {$name} 捕获到唯一键冲突（被并发接管），跳过：" . $e->getMessage(), 'warning');

                continue;
            } catch (Throwable $e) {
                // 故障隔离：与 scheduler 现在「每个缓冲名各跑一个独立进程」的
                // 隔离粒度等价——任何未预期的异常都只记录并跳过这一个缓冲名，
                // 不能中断整个命令、连累后面尚未处理的缓冲名（见类顶部说明）。
                Log::record("buffer:flush-all 缓冲 {$name} 刷写抛出未预期异常，跳过并继续处理其余缓冲名：" . $e->getMessage(), 'error');
                $output->writeln("<error>{$name}：刷写异常，已跳过（" . $e->getMessage() . '）</error>');

                continue;
            }

            if ($result['locked']) {
                ++$flushed;
                $output->writeln(sprintf('<info>%s：%d 个批次，%d 行</info>', $name, $result['batches'], $result['rows']));
            } else {
                $output->writeln("<comment>{$name}：已有刷写者，本次跳过</comment>");
            }
        }

        $output->writeln(sprintf('<info>共处理 %d 个缓冲名（%d 个本次实际拿到锁）</info>', count($registry->names()), $flushed));

        return 0;
    }
}
