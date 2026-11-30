<?php

declare(strict_types=1);

namespace app\common\job\Cj;

use app\common\service\cj\CjPublishMapper;
use app\common\service\collect\CollectIngestService;
use think\facade\Db;
use think\facade\Log;
use think\queue\Job;
use Throwable;

/**
 * 自定义规则采集·阶段三「发布」（队列 `cj.publish`，阶段 8「采集与数据
 * 交换」计划 8D）：把一条 `status=2`（已取正文）的暂存内容，按节点
 * `program_config` 映射成条目，复用 8B 的 `CollectIngestService::ingestItem()`
 * 同一条入库管线写入 vod/art/manga，成功后 `status` 推进到 3。
 *
 * 复用 `CollectIngestService` 时构造一个"只做本次入库需要的字段"的最小
 * `collect` 行——`binding` 只放一条 `{"0": <已解析出的本站 type_id>}`，
 * `item.remote_type_id` 固定传 `"0"`，正好命中这唯一一条绑定，不需要
 * `CollectIngestService` 本身理解"CJ 没有远端分类 id"这件事；`opt=0`
 * （新增/更新都做）、`inrule=[]`（不做入库前去重——CJ 的"不重复入库"
 * 保证落在 `cj_content.status` 的条件更新上：同一条暂存内容只可能被发布
 * 一次，不是"同名内容不重复插入"那种语义，两者不冲突）、`filter=0`/
 * `filter_from=[]`/`filter_year=[]`/`urlrole=0`/`uprule=[]`。
 *
 * 幂等：出队先查一次当前 `status`，非 2 直接退出（已发布或行已被删除，
 * 不重复调用 `ingestItem()`——防止重复投递在 vod/art/manga 里插出两条）。
 * 落库成功后用 `WHERE id=? AND status=2` 条件更新推进状态，未生效
 * （并发投递抢先完成）视为已经处理过，不重复处理。
 *
 * `type` 无法解析成本站分类、或映射后名称为空（`CjPublishMapper` 判定
 * `unresolved=true`）与入库管线返回 `failed`/`skipped`，均记录日志、
 * 保留 `status=2`——留给站长修好规则/绑定分类后用同一个 id 重新发布，
 * 不会把这条内容标记成"已处理"从而永远漏发。顶层 `catch (Throwable)`
 * 兜底记日志，绝不让异常卡住 worker。
 *
 * @phpstan-type PublishJobData array{content_id: int}
 */
final class PublishJob
{
    public function __construct(
        private readonly CjPublishMapper $mapper,
        private readonly CollectIngestService $ingestService,
    ) {
    }

    /**
     * @param PublishJobData $data
     */
    public function fire(Job $job, array $data): void
    {
        try {
            $this->handle((int) $data['content_id']);
        } catch (Throwable $e) {
            Log::record('cj.publish content_id=' . $data['content_id'] . ' 未预期异常：' . $e->getMessage(), 'error');
        } finally {
            $job->delete();
        }
    }

    private function handle(int $contentId): void
    {
        $content = Db::name('cj_content')->where('id', $contentId)->find();
        if ($content === null || (int) $content['status'] !== 2) {
            return;
        }

        $node = Db::name('cj_node')->where('id', $content['node_id'])->find();
        if ($node === null) {
            Log::record("cj.publish content_id={$contentId} 所属节点不存在（可能已被删除）", 'warning');

            return;
        }

        $data   = $content['data'] === null ? [] : (array) json_decode((string) $content['data'], true);
        $result = $this->mapper->map($node, $data);

        if ($result['unresolved']) {
            Log::record("cj.publish content_id={$contentId} 跳过：" . $result['reason'], 'notice');

            return;
        }

        $fakeCollect = [
            'id'          => 0,
            'mid'         => (int) $node['mid'],
            'filter'      => 0,
            'filter_from' => '[]',
            'filter_year' => '[]',
            'opt'         => 0,
            'binding'     => json_encode(['0' => $result['local_type_id']], JSON_UNESCAPED_UNICODE),
            'inrule'      => '[]',
            'uprule'      => '[]',
            'urlrole'     => 0,
        ];

        $ingestResult = $this->ingestService->ingestItem($fakeCollect, $result['item']);

        if (!in_array($ingestResult['outcome'], [CollectIngestService::OUTCOME_INSERTED, CollectIngestService::OUTCOME_UPDATED], true)) {
            Log::record("cj.publish content_id={$contentId} 入库未成功（{$ingestResult['outcome']}）：" . ($ingestResult['message'] ?? ''), 'notice');

            return;
        }

        Db::name('cj_content')->where('id', $contentId)->where('status', 2)->update(['status' => 3]);
    }
}
