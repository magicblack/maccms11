<?php

declare(strict_types=1);

namespace app\common\job\Cj;

use app\common\service\cj\CjContentService;
use app\common\service\cj\CjUrlListFetcher;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 自定义规则采集·阶段一「取链接」（队列 `cj.url`，阶段 8「采集与数据交换」
 * 计划 8D）：抓一个列表页 → 按节点规则抽取详情页链接 → 逐条用
 * `cj_history`（`md5(url)` 唯一键）去重后写入 `cj_content`（`status=1`）。
 *
 * 幂等：`cj_history` 用 `INSERT IGNORE` 占坑，只有真正新增的 URL 才会写
 * `cj_content`——同一个 `UrlJob`（同一个 `list_url`）被队列重复投递时，
 * 第二次运行里全部 URL 都已经在 `cj_history` 里，`INSERT IGNORE`
 * 影响行数为 0，不会重复插入 `cj_content`（验收「Job 重复投递幂等」）。
 * 这也是「重复运行不重复入库」在取链接阶段的落地——同一条 URL 长期
 * （跨节点、跨次运行）只会被收录一次。
 *
 * 网络错误按 `NetworkErrorKind` 分类重试，与 8B `FetchJob` 同一套口径
 * （超时/5xx/连接失败可重试，最多 3 次；4xx、出站拦截、响应超限、解析
 * 失败立即失败）。顶层 `catch (Throwable)` 兜底：任何未预期异常都记录
 * 日志后 `delete()`，绝不让一个异常卡住整个 worker 的消费循环。
 *
 * `chain=true`（定时任务 `cj_run stage=all`，）：收录完本页新链接后接着
 * `CjContentService::startContentFetch(node, 20, autoPublish=true)`，照 v10 `col_url()` 遇 `_isall` 转 `col_content()`。
 *
 * @phpstan-type UrlJobData array{node_id: int, list_url: string, chain?: bool}
 */
final class UrlJob
{
    private const MAX_ATTEMPTS        = 3;
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private readonly CjUrlListFetcher $fetcher,
        private readonly CjContentService $contentService,
    ) {
    }

    /**
     * @param UrlJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        try {
            $this->handle($job, (int) $data['node_id'], (string) $data['list_url'], ($data['chain'] ?? false) === true);
        } catch (Throwable $e) {
            Log::record('cj.url node_id=' . $data['node_id'] . ' 未预期异常：' . $e->getMessage(), 'error');
            $job->delete();
        }
    }

    private function handle(Job $job, int $nodeId, string $listUrl, bool $chain): void
    {
        $node = Db::name('cj_node')->where('id', $nodeId)->find();
        if ($node === null) {
            $job->delete();

            return;
        }

        try {
            $items = $this->fetcher->fetch($node, $listUrl);
        } catch (NetworkException $e) {
            $retryable = in_array($e->kind, [
                NetworkErrorKind::Timeout,
                NetworkErrorKind::ServerError,
                NetworkErrorKind::ConnectionFailed,
            ], true);

            if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
                Log::record("cj.url node_id={$nodeId} 网络错误将重试（第 {$job->attempts()} 次尝试）：" . $e->getMessage(), 'warning');
                $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

                return;
            }

            Log::record("cj.url node_id={$nodeId} 失败：" . $e->getMessage(), 'warning');
            $job->delete();

            return;
        }

        $now = date('Y-m-d H:i:s');
        foreach ($items as $item) {
            $url   = $item['url'];
            $title = trim($item['title']);
            if ($url === '' || $title === '') {
                continue;
            }

            $md5 = md5($url);
            /** @var \think\db\PDOConnection $connection */
            $connection = Db::connect();
            $inserted   = (int) $connection->execute(
                'INSERT IGNORE INTO `cj_history` (`md5`, `created_at`) VALUES (:md5, :created_at)',
                ['md5' => $md5, 'created_at' => $now],
            );
            if ($inserted === 0) {
                continue;
            }

            Db::name('cj_content')->insert([
                'node_id'    => $nodeId,
                'status'     => 1,
                'url'        => $url,
                'title'      => $title,
                'created_at' => $now,
            ]);
        }

        Db::name('cj_node')->where('id', $nodeId)->update(['last_run_at' => $now]);

        $job->delete();

        if ($chain) {
            $this->contentService->startContentFetch($nodeId, CjContentService::ALL_RUN_CONTENT_LIMIT, true);
        }
    }
}
