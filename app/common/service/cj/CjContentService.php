<?php

declare(strict_types=1);

namespace app\common\service\cj;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Cj\ContentJob;
use app\common\job\Cj\PublishJob;
use app\common\job\Cj\UrlJob;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;
use think\facade\Queue;

/**
 * 自定义规则采集三阶段调度 + 暂存内容查看/删除（阶段 8「采集与数据交换」
 * 计划 8D，权限点 `cj.run`/`cj.read`/`cj.delete`）。
 *
 * 与 8B 资源站采集的 `CollectRunService` 不同：CJ 列表页的总页数在节点
 * 配置里是**确定的**（序号页的起止页码、多网址的行数，均不依赖远端响应），
 * 不需要"抓一页才知道有没有下一页"的运行时状态机——`startUrlFetch()`
 * 一次性把全部列表页 Job 投出去即可，省掉一张 `cj_run` 状态表。三个阶段各
 * 自的幂等性落在 Job 内部的条件更新上（`app\common\job\Cj\*` 类文档），
 * 不需要额外的运行记录来协调。
 */
final class CjContentService
{
    use ConcernsStrictIntegers;

    public const STATUS_PENDING_CONTENT = 1;
    public const STATUS_PENDING_PUBLISH = 2;
    public const STATUS_PUBLISHED       = 3;

    private const MAX_CONTENT_BATCH = 2000;
    private const MAX_PUBLISH_IDS   = 500;

    /** 「全部入库」每批投递条数（v10 `content_into()` 按 `limit` 分页跳转）。 */
    private const PUBLISH_ALL_BATCH = 100;

    /** `stage=all` 链式取正文的条数（v10 `col_content()` 的 `$limit = 20`）。 */
    public const ALL_RUN_CONTENT_LIMIT = 20;

    /**
     * 阶段一「取链接」：按节点配置一次性计算全部列表页 URL 并逐个投递
     * `cj.url` 任务。
     */
    public function startUrlFetch(int $nodeId): int
    {
        $node = $this->findNodeOrFail($nodeId);
        $urls = CjRuleEngine::buildListPageUrls($node);

        foreach ($urls as $url) {
            Queue::push(UrlJob::class, ['node_id' => $nodeId, 'list_url' => $url], 'cj.url');
        }

        return count($urls);
    }

    /**
     * 阶段二「取内容」：把该节点状态为"待取正文"（1）的暂存行逐条投递
     * `cj.content` 任务。`$limit` 为空表示不限（本节点当前全部待抓行）。
     *
     * `$autoPublish`（阶段 19「自定义定时任务」验收方补充决定）：为
     * `true` 时随任务负载带上 `auto_publish` 标记，`ContentJob` 每条取
     * 内容成功后立即链式调用本类 `startPublish()` 把这一条发布——对齐
     * v10 `api/controller/Timming.php::cj()` → `Cj::col_all()` "取链接→
     * 取内容→发布"三阶段连跑、自动全量入库、不需要人工圈定 `ids` 的既有
     * 行为（v10 源码依据见 `CjRunAction` 类文档）。默认 `false`（后台
     * 「取内容」按钮手动触发时的既有行为不变：只取正文，发布仍需人工在
     * CJ 暂存内容页勾选提交）。
     */
    public function startContentFetch(int $nodeId, ?int $limit, bool $autoPublish = false): int
    {
        $this->findNodeOrFail($nodeId);

        $perBatch = $limit !== null && $limit < self::MAX_CONTENT_BATCH ? $limit : self::MAX_CONTENT_BATCH;

        $ids = Db::name('cj_content')
            ->where('node_id', $nodeId)
            ->where('status', self::STATUS_PENDING_CONTENT)
            ->order('id', 'asc')
            ->limit($perBatch)
            ->column('id');

        foreach ($ids as $id) {
            Queue::push(ContentJob::class, ['content_id' => (int) $id, 'auto_publish' => $autoPublish], 'cj.content');
        }

        return count($ids);
    }

    /**
     * 阶段三「发布」：手动入库选中项。只对属于该节点、且当前状态为"待发布"
     * （2）的 id 投递 `cj.publish` 任务；不存在/不属于该节点/状态不对的 id
     * 静默忽略（不报错——批量勾选场景下，某一行在提交瞬间已经被并发处理
     * 完是正常情况，不应该让整批请求失败）。
     *
     * @param list<int> $ids
     */
    public function startPublish(int $nodeId, array $ids): int
    {
        $this->findNodeOrFail($nodeId);

        if ($ids === [] || count($ids) > self::MAX_PUBLISH_IDS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach ($ids as $id) {
            if (!$this->strictPosInt($id)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $matched = Db::name('cj_content')
            ->where('node_id', $nodeId)
            ->where('status', self::STATUS_PENDING_PUBLISH)
            ->whereIn('id', $ids)
            ->column('id');

        foreach ($matched as $id) {
            Queue::push(PublishJob::class, ['content_id' => (int) $id], 'cj.publish');
        }

        return count($matched);
    }

    /**
     * 阶段三「全部入库」（，v10 `content_into()` 的 `all=1`：条件改成 `id>0`，分页跳转直到该节点
     * 全部 `status=2` 的行处理完）：按 `id` 递增每批 {@see PUBLISH_ALL_BATCH} 条取待发布行逐条投递 `cj.publish`，
     * 取不到为止。按 `id` 游标翻页而不是按页码，同步队列下边投递边置 `status=3` 也不会漏行。
     */
    public function startPublishAll(int $nodeId): int
    {
        $this->findNodeOrFail($nodeId);

        $queued = 0;
        $lastId = 0;
        while (true) {
            $ids = Db::name('cj_content')
                ->where('node_id', $nodeId)
                ->where('status', self::STATUS_PENDING_PUBLISH)
                ->where('id', '>', $lastId)
                ->order('id', 'asc')
                ->limit(self::PUBLISH_ALL_BATCH)
                ->column('id');
            if ($ids === []) {
                return $queued;
            }
            foreach ($ids as $id) {
                Queue::push(PublishJob::class, ['content_id' => (int) $id], 'cj.publish');
            }
            $queued += count($ids);
            $lastId = (int) end($ids);
        }
    }

    /**
     * 定时任务 `cj_run stage=all`：只投递**第 1 个**列表页的
     * 取链接任务并带链式标记——`UrlJob` 收录完新链接后接着 {@see startContentFetch()}（最多
     * {@see ALL_RUN_CONTENT_LIMIT} 条、`autoPublish=true`），每条取到正文立即发布。v10 `col_url()` 处理完第 1 页
     * 遇 `_isall` 就转 `col_content()` 并 `exit`，不翻后续列表页；`col_content()` 每次取 20 条待抓行。
     */
    public function startAllRun(int $nodeId): int
    {
        $node = $this->findNodeOrFail($nodeId);
        $urls = CjRuleEngine::buildListPageUrls($node);
        if ($urls === []) {
            return 0;
        }

        Queue::push(UrlJob::class, ['node_id' => $nodeId, 'list_url' => $urls[0], 'chain' => true], 'cj.url');

        return 1;
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $nodeId, ?int $status, int $page, int $perPage): array
    {
        $this->findNodeOrFail($nodeId);

        $query = Db::name('cj_content')->where('node_id', $nodeId);
        if ($status !== null) {
            $query->where('status', $status);
        }
        $total = (clone $query)->count();
        $rows  = $query->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(fn (array $row) => $this->formatSummary($row), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(int $id): array
    {
        $row = Db::name('cj_content')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->formatDetail($row);
    }

    /**
     * 删除暂存内容：`$all=true` 清空该节点全部暂存行，否则只删 `$ids` 中
     * 属于该节点的行。同步删除对应 `cj_history` 行（按 `url` 反查
     * `md5`）——v10 `content_del()` 同款行为，让被删的内容重新可以被
     * 「取链接」再次抓到，不会被去重历史永久拦住。
     *
     * @param list<int> $ids
     */
    public function delete(int $nodeId, array $ids, bool $all): int
    {
        $this->findNodeOrFail($nodeId);

        $query = Db::name('cj_content')->where('node_id', $nodeId);
        if (!$all) {
            if ($ids === []) {
                return 0;
            }
            $query->whereIn('id', $ids);
        }

        $urls = $query->column('url');
        if ($urls === []) {
            return 0;
        }

        $md5s = array_map('md5', $urls);

        return Db::transaction(function () use ($nodeId, $ids, $all, $md5s): int {
            $deleteQuery = Db::name('cj_content')->where('node_id', $nodeId);
            if (!$all) {
                $deleteQuery->whereIn('id', $ids);
            }
            $deleted = $deleteQuery->delete();

            Db::name('cj_history')->whereIn('md5', $md5s)->delete();

            return (int) $deleted;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function findNodeOrFail(int $nodeId): array
    {
        $row = Db::name('cj_node')->where('id', $nodeId)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatSummary(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'node_id'    => (int) $row['node_id'],
            'status'     => $this->statusLabel((int) $row['status']),
            'url'        => (string) $row['url'],
            'title'      => (string) $row['title'],
            'created_at' => $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatDetail(array $row): array
    {
        $summary         = $this->formatSummary($row);
        $summary['data'] = $row['data'] === null ? null : (array) json_decode((string) $row['data'], true);

        return $summary;
    }

    private function statusLabel(int $status): string
    {
        return match ($status) {
            self::STATUS_PENDING_CONTENT => 'pending_content',
            self::STATUS_PENDING_PUBLISH => 'pending_publish',
            self::STATUS_PUBLISHED       => 'published',
            default                      => 'unknown',
        };
    }
}
