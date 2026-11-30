<?php

declare(strict_types=1);

namespace app\common\job\Cj;

use app\common\service\cj\CjContentFetcher;
use app\common\service\cj\CjContentService;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 自定义规则采集·阶段二「取内容」（队列 `cj.content`，阶段 8「采集与数据
 * 交换」计划 8D）：抓一条暂存链接对应的详情页 → 按节点规则抽取字段
 * （`CjContentFetcher`，含正文分页跟随）→ 落回 `cj_content.data`，
 * `status` 从 1 推进到 2。
 *
 * 幂等：出队先查一次当前 `status`，非 1（已经被处理过，或行已被删除）直接
 * 退出，不发起任何网络请求——避免队列 at-least-once 语义下同一条内容被
 * 重复投递时重复抓取远端。落库用 `WHERE id=? AND status=1` 条件更新，
 * 未生效（并发场景下另一次投递抢先完成）不视为错误。
 *
 * 网络错误分类与重试口径同 `UrlJob`/8B `FetchJob`。抓取/抽取失败（含
 * `CjExtractionException`——运行期正则命中回溯上限）不改变 `status`，
 * 留在 1 等待人工修规则后用「取内容」重新触发；顶层 `catch (Throwable)`
 * 兜底记日志，绝不让异常卡住 worker。
 *
 * `auto_publish`（阶段 19「自定义定时任务」验收方补充决定，见
 * `app\common\service\schedule\action\CjRunAction` 类文档的 v10 依据）：
 * 为 `true` 时，本条内容成功推进到 `status=2` 后立即调用
 * `CjContentService::startPublish()` 把这一条也投递发布——不新写一套
 * 校验，复用该方法已有的节点归属/状态校验；只在条件更新真的生效
 * （`$affected>0`）时才链式发布，避免队列重复投递时对同一条内容重复触发
 * 发布请求。手动「取内容」按钮不传这个标记（默认 `false`），行为不变。
 *
 * @phpstan-type ContentJobData array{content_id: int, auto_publish?: bool}
 */
final class ContentJob
{
    private const MAX_ATTEMPTS        = 3;
    private const RETRY_DELAY_SECONDS = 30;

    public function __construct(
        private readonly CjContentFetcher $fetcher,
        private readonly CjContentService $contentService,
    ) {
    }

    /**
     * @param ContentJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        try {
            $this->handle($job, (int) $data['content_id'], (bool) ($data['auto_publish'] ?? false));
        } catch (Throwable $e) {
            Log::record('cj.content content_id=' . $data['content_id'] . ' 未预期异常：' . $e->getMessage(), 'error');
            $job->delete();
        }
    }

    private function handle(Job $job, int $contentId, bool $autoPublish): void
    {
        $content = Db::name('cj_content')->where('id', $contentId)->find();
        if ($content === null || (int) $content['status'] !== 1) {
            $job->delete();

            return;
        }

        $node = Db::name('cj_node')->where('id', $content['node_id'])->find();
        if ($node === null) {
            Log::record("cj.content content_id={$contentId} 所属节点不存在（可能已被删除）", 'warning');
            $job->delete();

            return;
        }

        try {
            $extracted = $this->fetcher->fetch($node, (string) $content['url']);
        } catch (NetworkException $e) {
            $retryable = in_array($e->kind, [
                NetworkErrorKind::Timeout,
                NetworkErrorKind::ServerError,
                NetworkErrorKind::ConnectionFailed,
            ], true);

            if ($retryable && $job->attempts() < self::MAX_ATTEMPTS) {
                Log::record("cj.content content_id={$contentId} 网络错误将重试（第 {$job->attempts()} 次尝试）：" . $e->getMessage(), 'warning');
                $job->release(self::RETRY_DELAY_SECONDS * $job->attempts());

                return;
            }

            Log::record("cj.content content_id={$contentId} 失败：" . $e->getMessage(), 'warning');
            $job->delete();

            return;
        } catch (\app\common\service\cj\CjExtractionException $e) {
            Log::record("cj.content content_id={$contentId} 规则抽取失败：" . $e->getMessage(), 'warning');
            $job->delete();

            return;
        }

        $affected = Db::name('cj_content')
            ->where('id', $contentId)
            ->where('status', 1)
            ->update([
                'data' => json_encode([
                    'title'   => $extracted['title'],
                    'type'    => $extracted['type'],
                    'content' => $extracted['content'],
                    'custom'  => $extracted['custom'],
                ], JSON_UNESCAPED_UNICODE),
                'status' => 2,
            ]);

        if ($affected > 0 && $autoPublish) {
            try {
                $this->contentService->startPublish((int) $content['node_id'], [$contentId]);
            } catch (Throwable $e) {
                // 链式发布失败不影响本条"取内容"已经成功的事实——记录日志，
                // 内容留在 status=2，站长仍可在 CJ 暂存内容页手动补发布。
                Log::record("cj.content content_id={$contentId} 链式发布触发失败：" . $e->getMessage(), 'warning');
            }
        }

        $job->delete();
    }
}
