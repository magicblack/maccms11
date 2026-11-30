<?php

declare(strict_types=1);

namespace app\common\service\search;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\SearchService;
use app\common\util\ChineseVariants;
use think\facade\Log;
use Throwable;

/**
 * 阶段 5D-3「后台管理与自检」计划：后台索引运维端点（重建/清空/查看状态/
 * 孤儿索引）的业务逻辑，供 `app\admin\controller\Meili` 调用——控制器只做
 * 入参校验与调用编排（规范新铁律 2）。
 *
 * 复用既有能力，不新造一套：`MeiliClient::stats()`/`version()`（5D-0/5D-3）、
 * `MeiliReindexService::run()`（从 `meili:reindex` 命令抽出，5D-3）、
 * `MeiliOrphanIndexService`（5D-3）。
 *
 * **失败处理**：`status()` 是自检，连不上 Meili 属预期可能结果，不抛异常，
 * 反映在 `health.ok=false` 上；`reindex()`/`clear()`/孤儿索引读写这几个
 * 会真的对 Meili 发起写请求的操作，连不上时统一转 `ApiException
 * (MeiliUnreachable)`——与 `MeiliClient` 其余方法「只做传输层，失败交调用
 * 方决定」的既有分工一致。**独立审核第一轮返工（P1）**：转换时不再把
 * `$e->getMessage()`（可能带内网 host/端口，如 curl 的
 * `Could not resolve host: meili`）当 `ApiException` 的 override 文案回显给
 * 前端——只记日志，响应体统一走 `lang('error.meili_unreachable')` 的
 * 通用本地化文案（同 `error.meili_unreachable` 语言包 9 种语言译文）。
 *
 * **互斥锁（独立审核第一轮返工 P1）**：`reindex()`/`clear()` 都会先
 * `deleteAllDocuments()` 再重新灌入，跟 `php think meili:reindex` 是同一类
 * 「清空 + 重建」操作，三个入口共用 `MeiliOperationLock` 互斥——拿不到锁
 * （已有其它请求/CLI 进程在跑）时转 `ApiException(MeiliOperationInProgress)`
 * （409，不是 503：Meili 本身可达，只是这次操作跟另一个正在进行的操作
 * 冲突）。孤儿索引读写不占这把锁——它们只针对**非当前活跃**索引操作，
 * 不会跟 `reindex()`/`clear()` 抢同一份正在灌入的数据。
 */
final class MeiliAdminService
{
    /** v10 `selfcheck()` 示例词的最后一级回退。 */
    public const SAMPLE_QUERY_FALLBACK = '测试';

    /** v10 `bootstrapIndex()` 等待 settings 任务的默认秒数（`wait_sec` 缺省 30）。 */
    private const SETUP_WAIT_SECONDS = 30;

    /** v10 `bootstrapIndex()` 的 `filter_search_test` 示例词。 */
    private const SETUP_FILTER_TEST_QUERY = '软件';

    public function __construct(
        private readonly ConfigService $configService,
        private readonly MeiliClient $client,
        private readonly MeiliIndexNaming $indexNaming,
        private readonly MeiliReindexService $reindexService,
        private readonly MeiliOrphanIndexService $orphanIndexService,
        private readonly MeiliOperationLock $lock,
        private readonly SearchService $searchService,
    ) {
    }

    /**
     * @return array{
     *     enabled: bool,
     *     index_uid: string,
     *     health: array{ok: bool, message: string|null},
     *     stats: array{number_of_documents: int, is_indexing: bool}|null,
     *     orphan_index_count: int|null,
     *     reindexing: bool,
     *     settings_check: array{ok: bool, missing_filterable: array<int, string>, missing_searchable: array<int, string>}|null,
     *     api_key: array{source: string, tail: string},
     * }
     */
    public function status(): array
    {
        $uid = $this->indexNaming->contentIndexUid();

        $health = ['ok' => true, 'message' => null];

        try {
            $this->client->version();
        } catch (Throwable $e) {
            $health = ['ok' => false, 'message' => $e->getMessage()];
        }

        $stats = null;
        if ($health['ok']) {
            try {
                $raw   = $this->client->stats($uid);
                $stats = ['number_of_documents' => $raw['numberOfDocuments'], 'is_indexing' => $raw['isIndexing']];
            } catch (Throwable) {
                // 索引尚未建立（从未跑过 meili:reindex）或其它取 stats 失败——
                // 不影响 health.ok（连通性已经验证过），stats 保持 null，
                // 前端据此可以提示"请先执行一次全量重建"。
            }
        }

        $orphanCount = null;
        if ($health['ok']) {
            try {
                $orphanCount = $this->orphanIndexService->countOrphans();
            } catch (Throwable) {
                // 同上，取孤儿索引列表失败不影响 health.ok。
            }
        }

        // （v10 `Meilisearch::index()` 的 `settings_check`）：读回索引 settings，列出缺失的可过滤/可搜索字段。
        $settingsCheck = null;
        if ($health['ok']) {
            try {
                $settingsCheck = self::verifySettings($this->client->getSettings($uid));
            } catch (Throwable) {
                // 索引尚未建立：同 stats，保持 null。
            }
        }

        return [
            'enabled'            => (bool) $this->configService->get('meili')['enabled'],
            'index_uid'          => $uid,
            'health'             => $health,
            'stats'              => $stats,
            'orphan_index_count' => $orphanCount,
            'reindexing'         => $this->lock->isLocked(),
            'settings_check'     => $settingsCheck,
            'api_key'            => $this->client->keyInfo(),
        ];
    }

    /**
     * v10 `MeilisearchService::verifyIndexSettings()`：必需字段取 v11 自己下发的 {@see MeiliIndexSettings}（v10 只查
     * `kind/recycle/status`、`title/title_t2s/title_s2t`，那是 v10 文档的字段名），缺一个就 `ok=false`。
     *
     * @param array<string, mixed> $settings `GET /indexes/{uid}/settings` 响应
     *
     * @return array{ok: bool, missing_filterable: array<int, string>, missing_searchable: array<int, string>}
     */
    public static function verifySettings(array $settings): array
    {
        $filterable = is_array($settings['filterableAttributes'] ?? null) ? $settings['filterableAttributes'] : [];
        $searchable = is_array($settings['searchableAttributes'] ?? null) ? $settings['searchableAttributes'] : [];
        // Meili 未设置 searchableAttributes 时返回 `["*"]`：全部字段可搜索。
        $missingSearchable = in_array('*', $searchable, true) ? [] : array_values(array_diff(MeiliIndexSettings::searchableAttributes(), $searchable));
        $missingFilterable = array_values(array_diff(MeiliIndexSettings::filterableAttributes(), $filterable));

        return [
            'ok'                 => $missingFilterable === [] && $missingSearchable === [],
            'missing_filterable' => $missingFilterable,
            'missing_searchable' => $missingSearchable,
        ];
    }

    /**
     * 一键自检：配置摘要、连通性、settings 读回校验、索引统计、繁简转换示例、
     * 示例词原始搜索、「已发布影片」过滤搜索七项。示例词：`$wd` → 热搜配置首词 → {@see SAMPLE_QUERY_FALLBACK}。
     * 未开启时同 v10 不向 Meili 发任何请求，`health.message=disabled`。只读，不改索引。
     *
     * @return array<string, mixed>
     */
    public function selfcheck(string $wd): array
    {
        $config = $this->configService->get('meili');
        $uid    = $this->indexNaming->contentIndexUid();
        $sample = trim($wd);
        if ($sample === '') {
            $sample = $this->searchService->configHotWords()[0] ?? self::SAMPLE_QUERY_FALLBACK;
        }
        $filter = 'mid = ' . MeiliMid::VOD . ' AND status = 1';

        $result = [
            'cfg' => [
                'enabled'        => (bool) $config['enabled'],
                'scheme'         => (string) $config['scheme'],
                'host'           => (string) $config['host'],
                'port'           => (int) $config['port'],
                'index_uid'      => $uid,
                'timeout'        => (int) $config['timeout'],
                'ssl_verify'     => (bool) $config['ssl_verify'],
                'api_key_source' => $this->client->keyInfo()['source'],
            ],
            'health'           => ['ok' => false, 'message' => 'disabled'],
            'settings_check'   => null,
            'index_stats'      => ['ok' => false, 'number_of_documents' => 0, 'is_indexing' => false, 'error' => ''],
            'chinese_variants' => ['sample_s2t' => ChineseVariants::s2t('软件'), 'sample_t2s' => ChineseVariants::t2s('軟件')],
            'sample_query'     => $sample,
            'sample_search'    => ['ok' => false, 'estimated_total_hits' => 0, 'hits' => [], 'error' => ''],
            'filtered_search'  => ['ok' => false, 'filter' => $filter, 'estimated_total_hits' => 0, 'hits' => [], 'error' => ''],
        ];
        if (!(bool) $config['enabled']) {
            return $result;
        }

        try {
            $this->client->version();
            $result['health'] = ['ok' => true, 'message' => null];
        } catch (Throwable $e) {
            $result['health'] = ['ok' => false, 'message' => $e->getMessage()];
        }
        try {
            $result['settings_check'] = self::verifySettings($this->client->getSettings($uid));
        } catch (Throwable) {
        }
        try {
            $stats                 = $this->client->stats($uid);
            $result['index_stats'] = ['ok' => true, 'number_of_documents' => $stats['numberOfDocuments'], 'is_indexing' => $stats['isIndexing'], 'error' => ''];
        } catch (Throwable $e) {
            $result['index_stats']['error'] = $e->getMessage();
        }
        $result['sample_search']   = $this->trySearch($uid, ['q' => $sample, 'limit' => 5]);
        $result['filtered_search'] = ['filter' => $filter] + $this->trySearch($uid, ['q' => $sample, 'filter' => $filter, 'limit' => 5]);

        return $result;
    }

    /**
     * 一键初始化索引：建索引（已存在则跳过）→ 下发 settings →
     * 等待任务 → 读回 settings → 校验 → 过滤搜索试跑，逐步返回结果，任一步失败即停。**不删除、不清空、不灌文档**。
     * 未开启时同 v10 直接返回 `disabled`。
     *
     * @return array{ok: bool, message: string, steps: array<string, array<string, mixed>>}
     */
    public function setup(): array
    {
        if (!(bool) $this->configService->get('meili')['enabled']) {
            return ['ok' => false, 'message' => 'disabled', 'steps' => []];
        }

        $uid   = $this->indexNaming->contentIndexUid();
        $steps = [];

        try {
            $exists = $this->client->indexExists($uid);
            if (!$exists) {
                $this->client->ensureIndex($uid, 'id');
            }
            $steps['ensure_index'] = ['ok' => true, 'created' => !$exists];
        } catch (Throwable $e) {
            $steps['ensure_index'] = ['ok' => false, 'error' => $e->getMessage()];

            return ['ok' => false, 'message' => 'ensure index failed', 'steps' => $steps];
        }

        try {
            $patch                    = $this->client->updateSettings($uid, MeiliIndexSettings::toArray());
            $taskUid                  = (int) ($patch['taskUid'] ?? 0);
            $steps['update_settings'] = ['ok' => true, 'task_uid' => $taskUid];
        } catch (Throwable $e) {
            $steps['update_settings'] = ['ok' => false, 'error' => $e->getMessage()];

            return ['ok' => false, 'message' => 'update settings failed', 'steps' => $steps];
        }

        $steps['wait_task'] = $this->waitForTask($taskUid, self::SETUP_WAIT_SECONDS);
        if (!$steps['wait_task']['ok']) {
            return ['ok' => false, 'message' => 'settings task failed or timeout', 'steps' => $steps];
        }

        try {
            $settings              = $this->client->getSettings($uid);
            $steps['get_settings'] = ['ok' => true];
        } catch (Throwable $e) {
            $steps['get_settings'] = ['ok' => false, 'error' => $e->getMessage()];

            return ['ok' => false, 'message' => 'get settings failed', 'steps' => $steps];
        }

        $steps['verify_settings'] = self::verifySettings($settings);
        if (!$steps['verify_settings']['ok']) {
            return ['ok' => false, 'message' => 'settings verification failed', 'steps' => $steps];
        }

        $filter                      = 'mid = ' . MeiliMid::VOD . ' AND status = 1';
        $steps['filter_search_test'] = ['filter' => $filter] + $this->trySearch($uid, ['q' => self::SETUP_FILTER_TEST_QUERY, 'filter' => $filter, 'limit' => 1]);

        return ['ok' => true, 'message' => 'ok', 'steps' => $steps];
    }

    /**
     * v10 `MeilisearchService::waitForTask()`：轮询到 `succeeded`/`failed`/`canceled` 或超时；没有任务号视为跳过。
     *
     * @return array{ok: bool, status: string}
     */
    private function waitForTask(int $taskUid, int $maxWaitSeconds): array
    {
        if ($taskUid <= 0) {
            return ['ok' => true, 'status' => 'skipped'];
        }
        $deadline = microtime(true) + $maxWaitSeconds;
        while (microtime(true) <= $deadline) {
            try {
                $status = (string) ($this->client->getTask($taskUid)['status'] ?? '');
            } catch (Throwable) {
                return ['ok' => false, 'status' => 'error'];
            }
            if ($status === 'succeeded') {
                return ['ok' => true, 'status' => $status];
            }
            if ($status === 'failed' || $status === 'canceled') {
                return ['ok' => false, 'status' => $status];
            }
            usleep(200000);
        }

        return ['ok' => false, 'status' => 'timeout'];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{ok: bool, estimated_total_hits: int, hits: array<int, array{mid: int, rid: int, name: string}>, error: string}
     */
    private function trySearch(string $uid, array $params): array
    {
        try {
            $response = $this->client->search($uid, $params + ['attributesToRetrieve' => ['mid', 'rid', 'name']]);
        } catch (Throwable $e) {
            return ['ok' => false, 'estimated_total_hits' => 0, 'hits' => [], 'error' => $e->getMessage()];
        }
        $hits = [];
        foreach (is_array($response['hits'] ?? null) ? $response['hits'] : [] as $hit) {
            if (is_array($hit)) {
                $hits[] = ['mid' => (int) ($hit['mid'] ?? 0), 'rid' => (int) ($hit['rid'] ?? 0), 'name' => (string) ($hit['name'] ?? '')];
            }
        }

        return ['ok' => true, 'estimated_total_hits' => (int) ($response['estimatedTotalHits'] ?? count($hits)), 'hits' => $hits, 'error' => ''];
    }

    /**
     * @return array{
     *     index_uid: string,
     *     interrupted: bool,
     *     total_processed: int,
     *     elapsed_ms: int,
     *     modules: array<int, array{table: string, total_visible: int, processed: int, failed: bool, error: string|null}>,
     * }
     */
    public function reindex(int $batchSize): array
    {
        $token = $this->acquireLockOrFail();

        try {
            return $this->reindexService->run($batchSize);
        } catch (Throwable $e) {
            Log::record('后台触发全量重建初始化索引失败：' . $e->getMessage(), 'error');

            throw new ApiException(ErrorCode::MeiliUnreachable);
        } finally {
            $this->lock->release($token);
        }
    }

    /**
     * @return array{index_uid: string, cleared: bool}
     */
    public function clear(): array
    {
        $token = $this->acquireLockOrFail();
        $uid   = $this->indexNaming->contentIndexUid();

        try {
            $this->client->deleteAllDocuments($uid);
        } catch (Throwable $e) {
            Log::record('后台清空索引失败：' . $e->getMessage(), 'error');

            throw new ApiException(ErrorCode::MeiliUnreachable);
        } finally {
            $this->lock->release($token);
        }

        return ['index_uid' => $uid, 'cleared' => true];
    }

    /**
     * @return array<int, array{uid: string, primary_key: string|null, created_at: string|null, updated_at: string|null}>
     */
    public function listOrphanIndexes(): array
    {
        try {
            return $this->orphanIndexService->listOrphans();
        } catch (Throwable $e) {
            Log::record('列出孤儿索引失败：' . $e->getMessage(), 'error');

            throw new ApiException(ErrorCode::MeiliUnreachable);
        }
    }

    /**
     * @param array<int, string> $uids
     *
     * @return array{deleted: array<int, string>, skipped: array<int, array{uid: string, reason: string}>}
     */
    public function deleteOrphanIndexes(array $uids): array
    {
        try {
            return $this->orphanIndexService->deleteOrphans($uids);
        } catch (Throwable $e) {
            Log::record('清理孤儿索引失败：' . $e->getMessage(), 'error');

            throw new ApiException(ErrorCode::MeiliUnreachable);
        }
    }

    /**
     * `reindex()`/`clear()` 共用的抢锁逻辑；拿不到锁直接抛
     * `ApiException(MeiliOperationInProgress)`，409，供控制器层直接冒泡给
     * `ExceptionHandle`（同 `AdminPermission` 中间件失败时的既有分工，业务
     * 服务层可以直接抛 `ApiException`，不需要控制器再包一层判断）。
     */
    private function acquireLockOrFail(): string
    {
        $token = $this->lock->acquire();
        if ($token === null) {
            throw new ApiException(ErrorCode::MeiliOperationInProgress);
        }

        return $token;
    }
}
