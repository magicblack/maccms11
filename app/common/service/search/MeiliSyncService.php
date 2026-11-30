<?php

declare(strict_types=1);

namespace app\common\service\search;

use app\common\service\ConfigService;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 阶段 5D-1「索引与同步管道」计划：内容保存/回收/恢复/物理删除/批量操作
 * 之后的增量同步入口。全站 7 个内容 Service（`VodService`/`ArtService`/
 * `TopicService`/`ActorService`/`RoleService`/`WebsiteService`/
 * `MangaService`）与共享的 `RecycleBinService::recycle()`/`restore()`
 * 在各自 `bumpDomain()` 调用之后调用本类——`bumpDomain()` 是 v11 既有的
 * 「一次写操作完成」信号点，天然对应 v10 14 处同步触发点最终都收敛到的
 * 模型 `save()` 钩子（v11 没有 ThinkPHP 模型钩子，`bumpDomain()` 后置调用
 * 是本批次选定的等价统一切入点）。
 *
 * **失败隔离（母计划「四、子批次拆分 → 5D-1」验收点）**：
 * - `enabled=false` 时整个类是 no-op，不发任何 HTTP 请求——Meili 是可选
 *   旁路，关闭时不产生任何开销或日志噪音。
 * - 开启后任何一步失败（HTTP 层 `MeiliClient` 抛出的 `RuntimeException`，
 *   或本类自身在拼文档时的任何 `Throwable`）一律在本类内 catch 掉，记
 *   `Log::record($msg, 'error')`（同 `CounterBuffer::incr()` 既有的「降级
 *   吞异常 + 记日志」写法），**绝不向调用方抛出**——调用方（内容 Service）
 *   的写操作事务早已提交，不能因为搜索索引这个旁路失败而让保存本身失败
 *   或者已提交的事务看起来"半失败"。v10 `catch (\Throwable $e) {}` 吞异常
 *   不记日志是反面教材，这里明确不重复。
 * - 依赖 `MeiliClient::addOrUpdateDocuments()` 在索引不存在时被 Meili
 *   自动按文档推断 `primaryKey` 建出索引这一行为，所以增量同步不要求
 *   `php think meili:reindex` 已经跑过一次；但自动建出来的索引还没套用
 *   `MeiliIndexSettings`（searchable/filterable/sortable/rankingRules），
 *   要等下一次 `meili:reindex` 才会补上——增量同步本身不负责这件事。
 *
 * **可见性判定**：可见（`status=1 且 recycled_at IS NULL`）则 upsert；
 * 不可见（下架/驳回/进回收站/物理删除后行已不存在）则从索引删除。
 * 单次调用里既有可见又有不可见的 id 会被分别归入两批请求。
 */
final class MeiliSyncService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly MeiliClient $client,
        private readonly MeiliIndexNaming $indexNaming,
        private readonly MeiliDocumentMapper $mapper,
    ) {
    }

    public function syncOne(int $mid, int $id): void
    {
        $this->syncMany($mid, [$id]);
    }

    /**
     * @param array<int, int> $ids 允许包含实际未变化的 id（如
     *                              `RecycleBinService`/`batch()` 传入的候选
     *                              集合可能比真正受影响的行更宽）——本方法
     *                              按当前 DB 状态重新核算可见性，多同步几条
     *                              未变化的行是幂等的，不会产生错误结果。
     */
    public function syncMany(int $mid, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        // 阶段 5D-2「查询接入与降级」计划修复（5D-1 审核 P2）：读 `meili` 配置
        // 要经 Valkey，本身可能抛异常；挪进 try 内，保证类 docblock
        // 「任何一步失败一律在本类内 catch」的承诺覆盖配置读取本身，不只是
        // 覆盖 `doSync()`。
        try {
            $config = $this->configService->get('meili');
            if (!(bool) $config['enabled']) {
                return;
            }

            $this->doSync($mid, array_values(array_unique($ids)), (bool) $config['sync_on_save']);
        } catch (Throwable $e) {
            Log::record(
                sprintf('meili 增量同步失败 mid=%d ids=%s: %s', $mid, implode(',', $ids), $e->getMessage()),
                'error',
            );
        }
    }

    /**
     * ：`$syncOnSave=false` 时照 v10——`MeilisearchSync::afterXxxSave()` 整个跳过（可见行不写入、
     * 下架/回收也不删文档），只有行已不存在（物理删除）才删文档，对应只看 `enabled` 的 `deleteXxx()`。
     * 全量重建 `meili:reindex` 不经过本类，不受该开关影响（同 v10 `fullReindex()`）。
     *
     * @param array<int, int> $ids
     */
    private function doSync(int $mid, array $ids, bool $syncOnSave): void
    {
        $table = MeiliMid::table($mid);

        /** @var array<int, array<string, mixed>> $rows */
        // #1956：刚保存/删除的内容必须按主库当前行建索引，不能读落后从库。
        $rows = Db::name($table)->whereIn('id', $ids)->master(true)->select()->toArray();

        $foundIds   = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $missingIds = array_diff($ids, $foundIds);

        $upsertDocs   = [];
        $deleteDocIds = [];

        foreach ($syncOnSave ? $rows : [] as $row) {
            $rid = (int) $row['id'];
            if ($this->mapper->isVisible($row)) {
                $upsertDocs[] = $this->mapper->map($mid, $row);
            } else {
                $deleteDocIds[] = MeiliMid::documentId($mid, $rid);
            }
        }

        foreach ($missingIds as $rid) {
            $deleteDocIds[] = MeiliMid::documentId($mid, (int) $rid);
        }

        $uid = $this->indexNaming->contentIndexUid();

        if ($upsertDocs !== []) {
            $this->client->addOrUpdateDocuments($uid, $upsertDocs);
        }
        if ($deleteDocIds !== []) {
            $this->client->deleteDocuments($uid, $deleteDocIds);
        }
    }
}
