<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\schedule\ScheduleService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 定时任务管理（docs/contracts/openapi.yaml admin-schedule 标签，阶段 12
 * 「后台管理全集」计划任务包 12F），权限点 `schedule.read`/`schedule.run`
 * （手动触发独立权限点，不与只读共用）/`schedule.toggle`（单任务启停，issue
 * #395，同样独立）。只做「入参校验 → 调用 Service →
 * 出参」，注册表内容与并发保护全部在 `ScheduleService`。
 */
final class Schedule extends BaseController
{
    public function __construct(App $app, private readonly ScheduleService $scheduleService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        return ApiResponse::ok(['items' => $this->scheduleService->list()], (string) $this->request->traceId);
    }

    public function run(string $key): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->scheduleService->trigger($key, (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    /**
     * `PUT /admin/schedules/{key}/enabled`：请求体必须是 `{"enabled": <JSON 布尔>}`，
     * 字符串 `"false"`、数字 `0` 一律 422。
     */
    public function setEnabled(string $key): Response
    {
        $data = (array) $this->request->put();

        if (!array_key_exists('enabled', $data) || !is_bool($data['enabled'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->scheduleService->setEnabled($key, $data['enabled']), (string) $this->request->traceId);
    }

    public function runs(string $key): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->scheduleService->listRuns($key, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }
}
