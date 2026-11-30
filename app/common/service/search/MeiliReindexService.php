<?php

declare(strict_types=1);

namespace app\common\service\search;

use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 全量重建的核心逻辑，阶段 5D-3「后台管理与自检」计划从
 * `app\common\command\MeiliReindex`（阶段 5D-1）抽出，供该 CLI 命令与本批次
 * 新增的 `POST /admin/meili/reindex` 端点共用——派单原文「复用已有的...
 * `php think meili:reindex`，不要另造一套」。
 *
 * 两个调用方通过 `$onProgress` 回调各自决定怎么呈现过程（CLI 用
 * `Output::writeln()`，HTTP 端点把每一步汇总进响应体的 `modules` 数组，
 * 不是「跑完才知道结果」的黑盒）；`$shouldStop` 只有 CLI 会传（信号中断），
 * HTTP 端点恒不中断——一次 HTTP 请求跑到底。
 *
 * **失败处理与 5D-1 原实现完全一致**：`ensureIndex()`/`updateSettings()`/
 * `deleteAllDocuments()`（初始化索引）任一步失败直接把异常原样抛给调用方
 * ——CLI 在 `execute()` 里 catch 记日志、返回退出码 1；HTTP 端点 catch 后
 * 转 `ApiException(MeiliUnreachable)`。单个模块内某一批推送失败**不会**
 * 中止整体重建，只是该模块提前结束、继续处理下一个模块（`modules` 结果里
 * 标记 `failed=true` + 错误信息）。
 */
final class MeiliReindexService
{
    public const DEFAULT_BATCH_SIZE = 500;

    public const MIN_BATCH_SIZE = 1;

    public const MAX_BATCH_SIZE = 5000;

    public function __construct(
        private readonly MeiliIndexNaming $indexNaming,
        private readonly MeiliClient $client,
        private readonly MeiliDocumentMapper $mapper,
    ) {
    }

    /**
     * @param (callable(string $event, array<string, mixed> $context): void)|null $onProgress
     *        事件：`module_start`{table,total_visible}／
     *        `module_progress`{table,processed,total_visible}／
     *        `module_failed`{table,error}
     * @param (callable(): bool)|null $shouldStop 每个模块开始前、每批处理后
     *        各调用一次；返回 `true` 则提前终止本次重建（供 CLI 处理信号中断）
     *
     * @return array{
     *     index_uid: string,
     *     interrupted: bool,
     *     total_processed: int,
     *     elapsed_ms: int,
     *     modules: array<int, array{table: string, total_visible: int, processed: int, failed: bool, error: string|null}>,
     * }
     */
    public function run(int $batchSize, ?callable $onProgress = null, ?callable $shouldStop = null): array
    {
        $uid = $this->indexNaming->contentIndexUid();

        $this->client->ensureIndex($uid, 'id');
        $this->client->updateSettings($uid, MeiliIndexSettings::toArray());
        $this->client->deleteAllDocuments($uid);

        $start          = microtime(true);
        $totalProcessed = 0;
        $interrupted    = false;
        $modules        = [];

        foreach (MeiliMid::all() as $mid => $table) {
            if ($shouldStop !== null && $shouldStop()) {
                $interrupted = true;

                break;
            }

            $totalVisible = (int) Db::name($table)->where('status', 1)->whereNull('recycled_at')->count();
            if ($onProgress !== null) {
                $onProgress('module_start', ['table' => $table, 'total_visible' => $totalVisible]);
            }

            [$processed, $failed, $error] = $this->reindexTable($uid, $mid, $table, $batchSize, $totalVisible, $onProgress, $shouldStop);

            $modules[] = ['table' => $table, 'total_visible' => $totalVisible, 'processed' => $processed, 'failed' => $failed, 'error' => $error];
            $totalProcessed += $processed;
        }

        return [
            'index_uid'       => $uid,
            'interrupted'     => $interrupted,
            'total_processed' => $totalProcessed,
            'elapsed_ms'      => (int) round((microtime(true) - $start) * 1000),
            'modules'         => $modules,
        ];
    }

    /**
     * @param (callable(string $event, array<string, mixed> $context): void)|null $onProgress
     * @param (callable(): bool)|null                                             $shouldStop
     *
     * @return array{0: int, 1: bool, 2: string|null}
     */
    private function reindexTable(
        string $uid,
        int $mid,
        string $table,
        int $batchSize,
        int $totalVisible,
        ?callable $onProgress,
        ?callable $shouldStop,
    ): array {
        $lastId    = 0;
        $processed = 0;

        while (true) {
            if ($shouldStop !== null && $shouldStop()) {
                return [$processed, false, null];
            }

            /** @var array<int, array<string, mixed>> $rows */
            $rows = Db::name($table)
                ->where('status', 1)->whereNull('recycled_at')
                ->where('id', '>', $lastId)
                ->order('id', 'asc')
                ->limit($batchSize)
                ->select()->toArray();

            if ($rows === []) {
                break;
            }

            $docs = array_map(fn (array $row): array => $this->mapper->map($mid, $row), $rows);

            try {
                $this->client->addOrUpdateDocuments($uid, $docs);
            } catch (Throwable $e) {
                Log::record(sprintf('meili:reindex 推送失败 table=%s lastId=%d: %s', $table, $lastId, $e->getMessage()), 'error');

                if ($onProgress !== null) {
                    $onProgress('module_failed', ['table' => $table, 'error' => $e->getMessage()]);
                }

                return [$processed, true, $e->getMessage()];
            }

            $processed += count($rows);
            $lastId = (int) end($rows)['id'];

            if ($onProgress !== null) {
                $onProgress('module_progress', ['table' => $table, 'processed' => $processed, 'total_visible' => $totalVisible]);
            }
        }

        return [$processed, false, null];
    }
}
