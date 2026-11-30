<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\ConfigService;
use app\common\service\search\MeiliClient;
use app\common\service\search\MeiliIndexNaming;
use app\common\service\search\MeiliOperationLock;
use app\common\service\search\MeiliReindexService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Log;
use Throwable;

/**
 * `php think meili:reindex [--batch-size=500]`（阶段 5D-1「索引与同步管道」
 * 计划「全量重建命令」）：清空目标索引后，按 7 个内容模块（`MeiliMid::all()`）
 * 各自游标分页（`id > 上次游标 ORDER BY id ASC LIMIT batch-size`），只取
 * 可见行（`status=1 AND recycled_at IS NULL`，同 `MeiliDocumentMapper::isVisible()`
 * 口径）重新推入索引。
 *
 * **不照搬 v10**（v10 `MeilisearchSync.php:275-382` 同步阻塞、无进度反馈）：
 * - 游标分页 + 每批处理完立即 `writeln` 进度（已处理/该模块可见总数），
 *   长时间运行时不是一个吃满超时的黑盒。
 * - **可中断**：整个命令不包在一个数据库事务或一次性长连接里——每一批
 *   只是「查一页 → 推一批 HTTP 请求」，随时 Ctrl-C 终止，已经推送成功的
 *   批次仍然是索引里有效的文档（不会因为中断而损坏索引，只是重建不完整，
 *   需要重新跑一遍从头覆盖）。`pcntl` 扩展可用时额外注册 `SIGINT`/`SIGTERM`
 *   处理器，在当前批次处理完后**优雅**停止并给出「已处理 X/Y，被中断」的
 *   汇总，而不是被信号直接杀死在批次中途；`pcntl` 不可用时退化为「直接被
 *   杀死」，但如上所述这本身也是安全的。
 * - 命令开始时先 `deleteAllDocuments()` 清空索引再重新灌入——这是「重建」
 *   而非「增量补漏」的语义，保证跑完之后索引文档数与 DB 应入索引行数
 *   逐一对应，不依赖任何此前可能残留的脏文档。
 *
 * 验收方法见交付说明：跑完后 `GET /indexes/{uid}/stats` 的
 * `numberOfDocuments` 应等于对 7 张表分别执行
 * `SELECT COUNT(*) FROM {table} WHERE status=1 AND recycled_at IS NULL`
 * 后的总和（Meili 文档写入是异步任务，比对前建议留出短暂时间让最后
 * 一批任务处理完，或轮询 `stats()` 直到 `isIndexing=false`）。
 *
 * **阶段 5D-3「后台管理与自检」计划改动**：核心重建循环抽到
 * `MeiliReindexService`，与新增的 `POST /admin/meili/reindex` 端点共用
 * （不新造一套重建逻辑）；本类现在只是把 `Output::writeln()` 与信号中断
 * 接到那个共享服务上，CLI 的输出文案与退出码（0=完成／1=初始化失败、
 * 参数非法或抢锁失败／130=被信号中断）与 5D-1 交付时基本一致（新增的
 * 「抢锁失败」也归入 1，见下）。
 *
 * **独立审核第一轮返工（P1）**：本命令与 `POST /admin/meili/reindex`、
 * `POST /admin/meili/clear` 共用 `MeiliOperationLock` 互斥——三者都会
 * `deleteAllDocuments()` 清空同一个活跃索引再重新灌入/保持清空，并发跑会
 * 互相踩踏。抢不到锁（已有其它入口在跑）时打印提示并以退出码 1 结束，
 * 不会等待或重试；正常结束、被信号中断、初始化失败三种收尾路径都在
 * `finally` 里释放锁。
 */
final class MeiliReindex extends Command
{
    private bool $interrupted = false;

    protected function configure(): void
    {
        $this->setName('meili:reindex')
            ->addOption('batch-size', null, Option::VALUE_OPTIONAL, '每批处理行数（1-5000）', (string) MeiliReindexService::DEFAULT_BATCH_SIZE)
            ->setDescription('清空并全量重建 Meilisearch 内容索引（游标分页、可中断、有进度输出）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $batchSize = filter_var($input->getOption('batch-size'), FILTER_VALIDATE_INT);
        if ($batchSize === false || $batchSize < MeiliReindexService::MIN_BATCH_SIZE || $batchSize > MeiliReindexService::MAX_BATCH_SIZE) {
            $output->writeln(sprintf('<error>--batch-size 必须是 %d-%d 之间的整数</error>', MeiliReindexService::MIN_BATCH_SIZE, MeiliReindexService::MAX_BATCH_SIZE));

            return 1;
        }

        /** @var ConfigService $configService */
        $configService = app(ConfigService::class);
        if (!(bool) $configService->get('meili')['enabled']) {
            $output->writeln('<comment>config.meili.enabled=false，仍会按当前 host/port 重建索引（不影响运行时是否启用 Meili 查询）</comment>');
        }

        /** @var MeiliOperationLock $lock */
        $lock  = app(MeiliOperationLock::class);
        $token = $lock->acquire();
        if ($token === null) {
            $output->writeln('<error>已有重建/清空任务正在执行（HTTP 端点或另一个 meili:reindex 进程持有锁），请稍后重试</error>');

            return 1;
        }

        try {
            $this->registerSignalHandler();

            /** @var MeiliClient $client */
            $client = app(MeiliClient::class);
            /** @var MeiliIndexNaming $indexNaming */
            $indexNaming = app(MeiliIndexNaming::class);
            $output->writeln(sprintf('<info>目标索引：%s（%s）</info>', $indexNaming->contentIndexUid(), $client->baseUrl()));

            /** @var MeiliReindexService $service */
            $service = app(MeiliReindexService::class);

            try {
                $result = $service->run(
                    $batchSize,
                    function (string $event, array $context) use ($output): void {
                        if ($event === 'module_start') {
                            $output->writeln(sprintf('<comment>[%s] 待重建 %d 行</comment>', $context['table'], $context['total_visible']));
                        } elseif ($event === 'module_progress') {
                            $output->writeln(sprintf('<info>[%s] 已处理 %d/%d</info>', $context['table'], $context['processed'], $context['total_visible']));
                        } elseif ($event === 'module_failed') {
                            $output->writeln('<error>[' . $context['table'] . '] 推送失败：' . $context['error'] . '</error>');
                        }
                    },
                    function (): bool {
                        $this->dispatchSignals();

                        return $this->interrupted;
                    },
                );
            } catch (Throwable $e) {
                $output->writeln('<error>初始化索引失败：' . $e->getMessage() . '</error>');
                Log::record('meili:reindex 初始化索引失败：' . $e->getMessage(), 'error');

                return 1;
            }

            if ($result['interrupted']) {
                $output->writeln(sprintf('<comment>被中断：已处理 %d 行，耗时 %dms，索引不完整，请重新运行本命令</comment>', $result['total_processed'], $result['elapsed_ms']));

                return 130;
            }

            $output->writeln(sprintf('<info>重建完成：共处理 %d 行，耗时 %dms</info>', $result['total_processed'], $result['elapsed_ms']));

            return 0;
        } finally {
            $lock->release($token);
        }
    }

    private function registerSignalHandler(): void
    {
        if (!extension_loaded('pcntl') || !function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        $handler = function (): void {
            $this->interrupted = true;
        };
        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);
    }

    private function dispatchSignals(): void
    {
        if (extension_loaded('pcntl') && function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
    }
}
