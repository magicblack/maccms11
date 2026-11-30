<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Admin;
use app\common\service\upload\AnnexToolService;
use app\common\util\ApiResponse;
use app\common\validate\AdminAnnexToolExecuteValidate;
use think\App;
use think\Response;

/**
 * 附件台账三个工具：`verify` 核对台账 / `init` 台账重建 / `scan` 扫存储
 * （阶段 18T「图片本地化与附件台账工具」计划 §2）。业务逻辑全部在
 * `AnnexToolService`，本控制器只做「校验形状 -> 调用 Service -> 出参」，
 * 三个工具的 12 个方法结构完全一致，只是传给 Service 的 `type` 不同。
 *
 * 权限点统一复用 `annex.manage`（计划文档 §3：「台账工具复用
 * annex.manage」，不区分预览/执行的读写级别）。
 */
final class AnnexTool extends BaseController
{
    public function __construct(
        App $app,
        private readonly AnnexToolService $toolService,
    ) {
        parent::__construct($app);
    }

    // ==================== verify ====================

    public function verify(): Response
    {
        return $this->trigger(AnnexToolService::TYPE_VERIFY);
    }

    public function verifyShow(int $id): Response
    {
        return $this->show($id);
    }

    public function verifyExecute(): Response
    {
        return $this->executeSubmit(AnnexToolService::TYPE_VERIFY);
    }

    public function verifyExecutionShow(int $id): Response
    {
        return $this->executionShow($id);
    }

    // ==================== init ====================

    public function init(): Response
    {
        return $this->trigger(AnnexToolService::TYPE_INIT);
    }

    public function initShow(int $id): Response
    {
        return $this->show($id);
    }

    public function initExecute(): Response
    {
        return $this->executeSubmit(AnnexToolService::TYPE_INIT);
    }

    public function initExecutionShow(int $id): Response
    {
        return $this->executionShow($id);
    }

    // ==================== scan ====================

    public function scan(): Response
    {
        return $this->trigger(AnnexToolService::TYPE_SCAN);
    }

    public function scanShow(int $id): Response
    {
        return $this->show($id);
    }

    public function scanExecute(): Response
    {
        return $this->executeSubmit(AnnexToolService::TYPE_SCAN);
    }

    public function scanExecutionShow(int $id): Response
    {
        return $this->executionShow($id);
    }

    // ==================== 共用实现 ====================

    private function trigger(string $type): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->toolService->triggerPreview($type, (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    private function show(int $id): Response
    {
        return ApiResponse::ok($this->toolService->previewDetail($id), (string) $this->request->traceId);
    }

    private function executeSubmit(string $type): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminAnnexToolExecuteValidate::class);

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->toolService->submitExecution($type, (int) $data['task_id'], (string) $data['fingerprint'], (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    private function executionShow(int $id): Response
    {
        return ApiResponse::ok($this->toolService->executionDetail($id), (string) $this->request->traceId);
    }
}
