<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\sign\SignMilestoneService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use app\common\validate\SignMilestoneWriteValidate;
use think\App;
use think\Response;

/**
 * 后台签到里程碑维护（docs/contracts/admin-points.md「签到里程碑」一节，
 * 阶段 11「会员变现」计划任务包 11B「签到 + 任务 + 里程碑」），权限点
 * `sign.read`/`sign.create`/`sign.update`/`sign.delete`。只做「校验形状
 * → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\sign\SignMilestoneService`。
 */
final class SignMilestone extends BaseController
{
    public function __construct(App $app, private readonly SignMilestoneService $signMilestoneService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $status = $this->request->get('status', '');
        if ($status !== '' && !in_array($status, ['0', '1'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->signMilestoneService->list($page, $perPage, $status === '' ? null : (int) $status);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, SignMilestoneWriteValidate::class);

        $milestone = $this->signMilestoneService->create($data);

        return ApiResponse::ok($milestone, (string) $this->request->traceId, 201);
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->signMilestoneService->detail($id), (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();
        if ($data === [] || array_diff_key($data, array_flip(SignMilestoneService::WRITABLE_KEYS)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, SignMilestoneWriteValidate::class . '.update');

        $milestone = $this->signMilestoneService->update($id, $data);

        return ApiResponse::ok($milestone, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->signMilestoneService->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }
}
