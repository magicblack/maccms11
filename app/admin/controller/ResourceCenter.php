<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\CollectCheckError;
use app\common\enum\CollectCheckStatus;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin as AdminModel;
use app\common\service\collect\CollectParseException;
use app\common\service\collect\CollectSourceClient;
use app\common\service\ext\ResourceCenterService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\resourcehub\ResourceHubActionService;
use app\common\service\resourcehub\ResourceHubPlayerService;
use app\common\service\resourcehub\ResourceHubService;
use app\common\service\resourcehub\ResourceSiteCheckService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 资源中心（docs/contracts/openapi.yaml admin-ext 标签，阶段 8「采集与
 * 数据交换」计划任务包 8E，v11 取舍 11：只读的 provider 列表 + 「加入
 * 采集」，权限点复用 `ext.read`/`ext.create`——加入采集本质是创建一条
 * `collect` 记录）。
 *
 * 阶段 18N-A「资源站中心对齐 v10」在本控制器上追加三个端点（`catalog`/
 * `check`/`catalogAddToCollect`）：v10 资源站中心的核心是"云端目录 + 按
 * URL 检测"，与本控制器已有的 `ext_provider` 只读列表同属"资源站中心"
 * 概念，因此不另开控制器。**检测不再要求先加入采集**——`check()` 只要
 * URL 出现在 云端目录 ∪ `ext_provider` ∪ `collect` 三者之一即可探测，
 * 是本包对前端既有交互（`admin-ui/src/api/resourceHub.ts` 的
 * `checkResourceHubProvider()` 曾要求先能在 `collect` 里查到同 URL 的行）
 * 的修正，详见 `docs/contracts/admin-ext.md`「资源站中心·云端目录」一节。
 */
final class ResourceCenter extends BaseController
{
    public function __construct(
        App $app,
        private readonly ResourceCenterService $resourceCenterService,
        private readonly ResourceHubService $resourceHubService,
        private readonly ResourceSiteCheckService $checkService,
        private readonly CollectSourceClient $sourceClient,
        private readonly ResourceHubPlayerService $playerService,
        private readonly ResourceHubActionService $actionService,
    ) {
        parent::__construct($app);
    }

    public function providers(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->resourceCenterService->listProviders($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function addToCollect(int $id): Response
    {
        return ApiResponse::ok($this->resourceCenterService->addToCollect($id), (string) $this->request->traceId);
    }

    /**
     * 云端资源站目录（阶段 18N-A 计划 §2.1）：按 `main/vod/short/anime/
     * art/midnight` 固定顺序分组，追加 `custom`（来自 `ext_provider`）。
     * 云端完全不可用且无备份缓存时返回空目录 + `cloud_unavailable=true`，
     * 不报 5xx。
     */
    public function catalog(): Response
    {
        return ApiResponse::ok($this->resourceHubService->catalog(), (string) $this->request->traceId);
    }

    /**
     * 按 URL 检测（阶段 18N-A 计划 §2.2）：不要求先加入采集，但只接受
     * 出现在 云端目录 ∪ `ext_provider` ∪ `collect` 之一的 URL，否则 422
     * `resource_hub_unknown_url`——不能让本端点变成任意地址探测器。
     *
     * 异常处理与落库路径同 `Collect::testConnection()`：网络错误/出站
     * 拦截/响应体超限/解析失败统一映射到 502
     * `collect_source_unreachable`；检测结果经
     * `ResourceSiteCheckService::recordCheckResult()` 落
     * `resource_site_check`，若该 URL 同时存在于 `collect` 会顺带更新
     * 那一行的 18M 检测四列。
     */
    public function check(): Response
    {
        $url           = (string) $this->request->post('url', '');
        $requestedType = (int) $this->request->post('type', 1);
        if ($url === '' || mb_strlen($url) > 255 || !in_array($requestedType, [1, 2], true)) {
            return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
        }

        $context = $this->resourceHubService->resolveKnownUrl($url, $requestedType);

        $site = [
            'url'    => $url,
            'type'   => $context['type'],
            'appid'  => $context['appid'],
            'appkey' => $context['appkey'],
            'param'  => $context['param'],
        ];

        $startedAt = microtime(true);
        try {
            $page = $this->sourceClient->fetchPage($site, ['ac' => 'list'], 1);
        } catch (BlockedUrlException|NetworkException|ResponseTooLargeException|CollectParseException $e) {
            $this->checkService->recordCheckResult($url, CollectCheckStatus::Failed, null, CollectCheckError::classify($e));

            throw new ApiException(ErrorCode::CollectSourceUnreachable, $e->getMessage());
        }

        $latencyMs = (int) round((microtime(true) - $startedAt) * 1000);
        $checkedAt = $this->checkService->recordCheckResult($url, CollectCheckStatus::Ok, $latencyMs, null);

        return ApiResponse::ok([
            'url'          => $url,
            'check_status' => CollectCheckStatus::Ok->value,
            'checked_at'   => $checkedAt,
            'latency_ms'   => $latencyMs,
            // ：v10「检测成功 (total)」。
            'total' => (int) $page['total'],
        ], (string) $this->request->traceId);
    }

    /**
     * 从目录一键加入采集（阶段 18N-A 计划 §2.4）：`url` 必须出现在 云端
     * 目录 ∪ `ext_provider` 之一，否则 422 `resource_hub_unknown_url`。
     * 幂等：`collect` 表已有同 URL 的行时直接返回该行，`created=false`，
     * 同既有 `providers/{id}/add-to-collect` 的口径。
     */
    public function catalogAddToCollect(): Response
    {
        $url = (string) $this->request->post('url', '');
        if ($url === '' || mb_strlen($url) > 255) {
            return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
        }

        return ApiResponse::ok($this->resourceHubService->addToCollect($url), (string) $this->request->traceId);
    }

    /**
     * 自动补建缺失的播放器。`url` 须已在云端目录/自定义站点/采集里（同 `check()`），
     * 规则见 `ResourceHubPlayerService`；权限 `player.create`（本质是创建播放器）。
     */
    public function autoPlayer(): Response
    {
        $url  = (string) $this->request->post('url', '');
        $type = (int) $this->request->post('type', 1);
        if ($url === '' || mb_strlen($url) > 255 || !in_array($type, [1, 2], true)) {
            return ApiResponse::error(ErrorCode::ValidationFailed, (string) $this->request->traceId);
        }

        return ApiResponse::ok($this->playerService->autoAdd($url, $type), (string) $this->request->traceId);
    }

    /**
     * ：资源站中心卡片按 URL 的一键操作（同步分类/自动配置/加入定时采集/进入资源库），
     * 需要时自动为该 URL 建采集行，规则见 `ResourceHubActionService`。
     */
    public function syncTypes(): Response
    {
        return ApiResponse::ok($this->actionService->syncTypes($this->urlParam()), (string) $this->request->traceId);
    }

    public function autoConfig(): Response
    {
        return ApiResponse::ok($this->actionService->autoConfig($this->urlParam(), $this->typeParam()), (string) $this->request->traceId);
    }

    public function addTiming(): Response
    {
        $hours = $this->request->post('hours');
        if (!is_int($hours) && !(is_string($hours) && preg_match('/\A\d{1,3}\z/', $hours) === 1)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        /** @var AdminModel $admin */
        $admin = $this->request->authUser;

        return ApiResponse::ok(
            $this->actionService->addTiming($this->urlParam(), (int) $hours, (int) $admin->id),
            (string) $this->request->traceId,
            201,
        );
    }

    public function quickCollect(): Response
    {
        return ApiResponse::ok($this->actionService->quickCollect($this->urlParam(), $this->typeParam()), (string) $this->request->traceId);
    }

    private function urlParam(): string
    {
        $url = $this->request->post('url', '');
        if (!is_string($url) || $url === '' || mb_strlen($url) > 255) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $url;
    }

    private function typeParam(): int
    {
        $type = (int) $this->request->post('type', 1);
        if (!in_array($type, [1, 2], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $type;
    }
}
