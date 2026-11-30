<?php

declare(strict_types=1);

namespace app\common\job\ResourceHub;

use app\common\enum\CollectCheckError;
use app\common\enum\CollectCheckStatus;
use app\common\service\collect\CollectParseException;
use app\common\service\collect\CollectSourceClient;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\resourcehub\ResourceSiteCheckService;
use think\queue\Job;

/**
 * 资源站中心·自动健康检测（阶段 18N-A「资源站中心对齐 v10」计划 §2.3）：
 * 由 `php think resource-hub:health-check` 投递，对云端目录/自定义站点里
 * 到期未检测的 URL 探测一次 `ac=list`，落库路径与手动检测
 * （`ResourceCenter::check()`）共用同一个
 * `ResourceSiteCheckService::recordCheckResult()`——两条路径的探测/分类/
 * 落库逻辑保持一致，同 18M `HealthCheckJob` 与
 * `Collect::testConnection()` 的既有关系。
 *
 * 复用队列 `collect.health_check`（阶段 18M 已登记进
 * `app\common\service\queue\QueueRegistry`）：本任务与
 * `app\common\job\Collect\HealthCheckJob` 是同一类"资源站健康探测"工作，
 * 没有必要为此另开一条队列（计划正文："如需新队列，登记进
 * QueueRegistry"——本包不需要）。
 */
final class CheckJob
{
    public function __construct(
        private readonly ResourceSiteCheckService $checkService,
        private readonly CollectSourceClient $sourceClient,
    ) {
    }

    /**
     * @param array{url: string, type: int, appid: string, appkey: string, param: string} $data
     */
    public function fire(Job $job, array $data): void
    {
        $url  = (string) $data['url'];
        $site = [
            'url'    => $url,
            'type'   => (int) $data['type'],
            'appid'  => (string) $data['appid'],
            'appkey' => (string) $data['appkey'],
            'param'  => (string) $data['param'],
        ];

        $startedAt = microtime(true);
        try {
            $this->sourceClient->fetchPage($site, ['ac' => 'list'], 1);
        } catch (BlockedUrlException|NetworkException|ResponseTooLargeException|CollectParseException $e) {
            $this->checkService->recordCheckResult($url, CollectCheckStatus::Failed, null, CollectCheckError::classify($e));
            $job->delete();

            return;
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
        $this->checkService->recordCheckResult($url, CollectCheckStatus::Ok, $latencyMs, null);
        $job->delete();
    }
}
