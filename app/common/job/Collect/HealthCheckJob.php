<?php

declare(strict_types=1);

namespace app\common\job\Collect;

use app\common\enum\CollectCheckError;
use app\common\enum\CollectCheckStatus;
use app\common\service\collect\CollectParseException;
use app\common\service\collect\CollectService;
use app\common\service\collect\CollectSourceClient;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use think\facade\Db;
use think\queue\Job;

/**
 * 资源站健康检测（队列 `collect.health_check`，阶段 18M「资源站健康检测」
 * 计划 §3.5）：由 `php think collect:health-check` 投递，单个资源站探测
 * 一次 `ac=list`，与手动检测
 * （`app\admin\controller\Collect::testConnection()`）共用同一条落库路径
 * `CollectService::recordCheckResult()`，异常分类同样经
 * `CollectCheckError::classify()`——两条路径捕获的异常联合类型必须保持
 * 一致（同 `Collect::testConnection()` 类文档）。
 *
 * 出队即先查资源站是否还存在——它可能在命令投递之后、Job 出队之前被
 * 删除，此时静默结束，不发起任何请求也不落库（同 `FetchJob` 对已取消
 * `collect_run` 的处理思路）。
 */
final class HealthCheckJob
{
    public function __construct(
        private readonly CollectService $collectService,
        private readonly CollectSourceClient $sourceClient,
    ) {
    }

    /**
     * @param array{collect_id: int} $data
     */
    public function fire(Job $job, array $data): void
    {
        $id = (int) $data['collect_id'];

        $collect = Db::name('collect')->where('id', $id)->find();
        if ($collect === null) {
            $job->delete();

            return;
        }

        $startedAt = microtime(true);
        try {
            $this->sourceClient->fetchPage($collect, ['ac' => 'list'], 1);
        } catch (BlockedUrlException|NetworkException|ResponseTooLargeException|CollectParseException $e) {
            $this->collectService->recordCheckResult($id, CollectCheckStatus::Failed, null, CollectCheckError::classify($e));
            $job->delete();

            return;
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
        $this->collectService->recordCheckResult($id, CollectCheckStatus::Ok, $latencyMs, null);
        $job->delete();
    }
}
