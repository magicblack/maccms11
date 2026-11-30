<?php

declare(strict_types=1);

namespace app\common\service\search;

use app\common\service\ConfigService;
use think\Cache;
use think\facade\Log;
use Throwable;

/**
 * 阶段 5D-2「查询接入与降级」计划（作者裁定并入本批：「异步任务级失败的
 * 可观测性」）：Meili 文档写入是异步任务，`MeiliClient::addOrUpdateDocuments()`
 * /`deleteDocuments()` 的 HTTP 202 只代表「已入队」，真正成败要查
 * `GET /tasks/{taskUid}`。5D-1 交付说明记录过一次真实教训——索引首次自动
 * 创建时按文档字段推断主键失败（`index_primary_key_multiple_candidates_found`），
 * HTTP 层显示成功，只有查 `/tasks` 才看得到。
 *
 * **设计取舍（定时轮询 vs 写入后异步核查，本类选前者）**：写入后立即核查
 * 要求每次 `addOrUpdateDocuments()` 都额外记住 taskUid 再回头查，等于给
 * 写路径（`MeiliSyncService`，5D-1 已交付、本批次只允许改一处）新增一个
 * 关联状态，侵入面更大；定时轮询只需要"每隔一段时间问一次 Meili 自己
 * 有没有最近失败的任务"，与站内已有的 `search:cache-clear`/`buffer:flush`
 * 这类周期性命令同属一种运维模式，不需要改动写路径一行代码。冷却/去重
 * 状态（"上次看到的最大 taskUid"）同样只进 Valkey，不写本地磁盘。
 *
 * 与 `MeiliBreaker`（查询路径健康信号）是同一个"Meili 健康监测"体系下的
 * 两个互补维度：`MeiliBreaker` 管的是"连不上/超时"这类传输层故障，本类
 * 管的是"连上了、请求也返回 202 了，但 Meili 处理这批文档时判定为无效"
 * 这类任务级故障——两者都只记日志、不影响任何用户可见的请求结果。
 */
final class MeiliTaskMonitor
{
    private const LAST_SEEN_UID_KEY = 'meili:tasks:last_seen_uid';

    private const POLL_LIMIT = 100;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly MeiliClient $client,
        private readonly MeiliIndexNaming $indexNaming,
        private readonly Cache $cache,
    ) {
    }

    /**
     * 拉取最新一批任务，把「上次已看到的最大 taskUid」之后、状态为
     * `failed` 的任务记进日志；无论失败与否，都把游标推进到这批任务里
     * 见过的最大 uid（成功任务同样推进游标，避免下次重复扫描同一批）。
     * 任何一步失败（含本方法自身）都在这里 catch 掉记日志，不向调用方
     * （`meili:check-tasks` 命令）抛出——同 `MeiliSearchGateway`/
     * `MeiliSyncService` 的既有失败隔离原则。
     *
     * @return int 本次新发现并记录的失败任务数
     */
    public function checkFailedTasks(): int
    {
        try {
            if (!(bool) $this->configService->get('meili')['enabled']) {
                return 0;
            }

            $uid      = $this->indexNaming->contentIndexUid();
            $lastSeen = (int) ($this->store()->get(self::LAST_SEEN_UID_KEY) ?? 0);

            $tasks = $this->client->listTasks($uid, self::POLL_LIMIT);

            $maxUid      = $lastSeen;
            $failedCount = 0;

            foreach ($tasks as $task) {
                $taskUid = (int) ($task['uid'] ?? -1);
                if ($taskUid <= $lastSeen) {
                    continue;
                }

                $maxUid = max($maxUid, $taskUid);

                if (($task['status'] ?? '') === 'failed') {
                    Log::record(
                        sprintf(
                            'meili 任务失败 taskUid=%d type=%s error=%s',
                            $taskUid,
                            (string) ($task['type'] ?? ''),
                            (string) json_encode($task['error'] ?? null, JSON_UNESCAPED_UNICODE),
                        ),
                        'error',
                    );
                    $failedCount++;
                }
            }

            if ($maxUid > $lastSeen) {
                $this->store()->set(self::LAST_SEEN_UID_KEY, $maxUid);
            }

            return $failedCount;
        } catch (Throwable $e) {
            Log::record(sprintf('meili 任务检查失败：%s', $e->getMessage()), 'error');

            return 0;
        }
    }

    private function store(): \think\cache\Driver
    {
        return $this->cache->store('redis');
    }
}
