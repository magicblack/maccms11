<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\job\ContentQuality\RebuildJob;
use app\common\service\ConfigService;
use app\common\service\ContentQualityService;
use InvalidArgumentException;
use RuntimeException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Queue;

/**
 * `php think quality:rebuild --scope=<vod|art|manga|all> [--limit=N]`
 * （阶段 16「AI 与数据分析」计划任务包 16E）：批量重算内容质量分，
 * 走队列分批（队列 `content_quality.rebuild`，`RebuildJob`）。
 *
 * 本命令自身只做「解析/校验 CLI 参数 → 按游标分页取 id → 切批入队」，
 * 不在命令进程内做任何真正的打分计算——那部分（读内容行、算六个
 * 分项、写 `content_quality_score`）全在 `ContentQualityService::
 * rebuildBatch()`，由队列 worker 异步消费。因此本命令本身运行很快，
 * 不需要 `MeiliReindex`/`StaticBuild` 那样的 `pcntl` 优雅中断——它只是
 * 循环读 id 再 `Queue::push()`，随时被杀掉也不会破坏任何数据（已入队的
 * 批次是独立完整的任务，未入队的部分下次重新运行本命令即可覆盖，
 * `rebuildBatch()` 是幂等覆盖写，见该方法类文档）。
 *
 * **`--scope` 白名单**：`vod`/`art`/`manga`/`all`，非法值 CLI 层直接
 * 拒绝；`ContentQualityService::midsForScope()` 在 Service 层独立再
 * 校验一次并抛 `InvalidArgumentException`（Service 是可以被直接调用的
 * 一等 Service，不能假设调用方一定先经过本命令的 CLI 校验，同
 * `StaticBuildService::build()` 既定口径）——本类 `execute()` 因此统一
 * `catch (RuntimeException | InvalidArgumentException)`，两层校验各自
 * 独立失效都只表现为一条干净的错误提示与非零退出码，不会是未捕获异常。
 *
 * **`--limit`**（可选，正整数，1-1000000）：本次运行最多入队的内容行数
 * （跨 `--scope` 展开后的多个 mid 合计）；不传则处理该 scope 下全部
 * 未回收内容。非数字/小于 1/大于上限三种非法输入一律拒绝、不产生任何
 * 副作用（不入队任何任务，`content_quality_score` 表数据一条不少）——
 * `filter_var($x, FILTER_VALIDATE_INT)` 对非数字输入返回 `false`，
 * 必须先判 `=== false` 再使用，不能让它被当成 0 参与后续算术
 * （15E `PaymentCallbackLogPrune` 已踩过的坑，见该类文档）。
 */
final class QualityRebuild extends Command
{
    private const MIN_LIMIT = 1;
    private const MAX_LIMIT = 1_000_000;

    protected function configure(): void
    {
        $this->setName('quality:rebuild')
            ->addOption('scope', null, Option::VALUE_REQUIRED, '重算范围：vod、art、manga、all 之一')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, '本次最多入队的内容行数（正整数，跨 scope 展开后的多个 mid 合计）；不传则处理该 scope 下全部未回收内容')
            ->setDescription('批量重算内容质量分，按内容 id 游标分页切批入队（队列 content_quality.rebuild），不在本进程内做任何真正的打分计算');
    }

    protected function execute(Input $input, Output $output): int
    {
        $scope = (string) $input->getOption('scope');

        $limit = $this->resolveLimit($input, $output);
        if ($limit === false) {
            return 1;
        }

        /** @var ContentQualityService $service */
        $service = app(ContentQualityService::class);
        /** @var ConfigService $configService */
        $configService = app(ConfigService::class);

        try {
            $mids = ContentQualityService::midsForScope($scope);
        } catch (RuntimeException|InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $batchSize = (int) $configService->get('content_quality')['rebuild_batch_size'];

        $totalEnqueued = 0;
        $totalBatches  = 0;

        foreach ($mids as $mid) {
            $afterId  = 0;
            $midCount = 0;

            while (true) {
                $remaining = $limit === null ? $batchSize : min($batchSize, $limit - $totalEnqueued);
                if ($remaining <= 0) {
                    break 2;
                }

                $ids = $service->idsAfter($mid, $afterId, $remaining);
                if ($ids === []) {
                    break;
                }

                Queue::push(RebuildJob::class, ['mid' => $mid, 'rids' => $ids], 'content_quality.rebuild');

                $afterId = max($ids);
                $count   = count($ids);
                $midCount      += $count;
                $totalEnqueued += $count;
                $totalBatches++;
            }

            $output->writeln(sprintf('<info>mid=%d 已入队 %d 条</info>', $mid, $midCount));
        }

        $output->writeln(sprintf(
            '<info>scope=%s 完成：共入队 %d 条内容，%d 个批次任务</info>',
            $scope,
            $totalEnqueued,
            $totalBatches,
        ));

        return 0;
    }

    /**
     * @return int|null|false null=未传（不限量），false=非法（调用方应立即返回 1）
     */
    private function resolveLimit(Input $input, Output $output): int|null|false
    {
        $option = $input->getOption('limit');
        if ($option === null) {
            return null;
        }

        $filtered = filter_var($option, FILTER_VALIDATE_INT);
        if ($filtered === false || $filtered < self::MIN_LIMIT || $filtered > self::MAX_LIMIT) {
            $output->writeln(sprintf('<error>--limit 必须是 %d-%d 之间的整数</error>', self::MIN_LIMIT, self::MAX_LIMIT));

            return false;
        }

        return $filtered;
    }
}
