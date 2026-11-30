<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\alert\AlertRuleService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 告警规则 CRUD（`docs/contracts/openapi.yaml` admin-alert 标签，阶段 17C； 照 v10）。字段级校验、白名单枚举、
 * `channels`/`channel_target` 联动校验全在 `AlertRuleService`，本类只做「校验形状 → 调用 Service → 出参」。
 * 渠道测试见 {@see AlertChannel}（v10 按渠道名测试，不依赖规则）。
 */
final class AlertRule extends BaseController
{
    public function __construct(
        App $app,
        private readonly AlertRuleService $service,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, Pagination::class);

        if (array_diff_key($query, ['page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);

        $result = $this->service->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function enableRecommended(): Response
    {
        if ($this->request->post() !== [] || $this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok(['enabled' => $this->service->enableRecommended()], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $rule = $this->service->findOrFail($id);

        return ApiResponse::ok($rule, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $rule = $this->service->create($data);

        return ApiResponse::ok($rule, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $rule = $this->service->update($id, $data);

        return ApiResponse::ok($rule, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->service->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function updateStatus(int $id): Response
    {
        $data = (array) $this->request->put();

        if (array_diff_key($data, ['enabled' => true]) !== [] || !array_key_exists('enabled', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $rule = $this->service->updateStatus($id, $data['enabled']);

        return ApiResponse::ok($rule, (string) $this->request->traceId);
    }
}
