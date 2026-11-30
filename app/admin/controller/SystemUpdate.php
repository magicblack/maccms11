<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AdminAuthService;
use app\common\service\update\UpdateAdminService;
use app\common\service\update\UpdateErrorCode;
use app\common\service\update\UpdateVerificationException;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 官方安全更新后台接口（，契约见 `docs/contracts/openapi.yaml`
 * `/admin/system/update-status`、`/update-check/refresh`、`/update/stage`、`/update/install`、
 * `/update/cancel`、`/update/policy`）。
 *
 * 只做「入参形状校验 → 调 Service → 出参」；GET 无安装副作用，安装只创建受限任务行，
 * 执行能力在 #1732 宿主执行器。错误按契约：检查失败仍 200 且 `data.error` 为协议错误码；
 * 权限/限流/冲突用统一错误信封。
 */
final class SystemUpdate extends BaseController
{
    public function __construct(
        App $app,
        private readonly UpdateAdminService $updateService,
        private readonly AdminAuthService $adminAuthService,
    ) {
        parent::__construct($app);
    }

    public function status(): Response
    {
        $this->assertNoInput();

        return ApiResponse::ok($this->updateService->status(), (string) $this->request->traceId);
    }

    public function refresh(): Response
    {
        $this->assertNoInput();

        return $this->call(fn (): array => $this->updateService->check(true, $this->adminId()));
    }

    public function stage(): Response
    {
        $data = $this->body(['version']);
        $this->assertVersion((string) $data['version']);

        return $this->call(fn (): array => $this->updateService->stage((string) $data['version']));
    }

    public function install(): Response
    {
        $data = $this->body(['version', 'confirm_version', 'task_id'], ['task_id']);
        $this->assertVersion((string) $data['version']);
        $this->assertVersion((string) $data['confirm_version']);

        return $this->call(fn (): array => $this->updateService->install(
            $this->adminId(),
            (string) $data['version'],
            (string) $data['confirm_version'],
        ));
    }

    public function cancel(): Response
    {
        $data = $this->body(['task_id']);
        if (!is_string($data['task_id']) || $data['task_id'] === '' || strlen($data['task_id']) > 26) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $this->call(fn (): array => $this->updateService->cancel($this->adminId(), (string) $data['task_id']));
    }

    public function policy(): Response
    {
        $data = $this->body(['enabled']);
        if (!is_bool($data['enabled'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $this->call(fn (): array => $this->updateService->setPolicy($this->adminId(), (bool) $data['enabled']));
    }

    private function adminId(): int
    {
        $admin = $this->adminAuthService->resolveRequestAdmin($this->request);

        return $admin !== null ? (int) $admin->id : 0;
    }

    private function assertNoInput(): void
    {
        if ($this->request->get() !== [] || (string) $this->request->getContent() !== '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * @param list<string>      $required
     * @param list<string>      $optional
     *
     * @return array<string, mixed>
     */
    private function body(array $required, array $optional = []): array
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $data = (array) $this->request->post();
        foreach ($required as $key) {
            if (!array_key_exists($key, $data)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        if (array_diff_key($data, array_fill_keys([...$required, ...$optional], true)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $data;
    }

    private function assertVersion(string $version): void
    {
        if (preg_match('/\A[0-9][0-9A-Za-z._+-]{0,63}\z/', $version) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * @param callable(): array<string, mixed> $callback
     */
    private function call(callable $callback): Response
    {
        try {
            return ApiResponse::ok($callback(), (string) $this->request->traceId);
        } catch (UpdateVerificationException $exception) {
            throw match ($exception->errorCode) {
                UpdateErrorCode::RATE_LIMITED   => new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => '600']),
                UpdateErrorCode::NOT_AUTHORIZED => new ApiException(ErrorCode::Forbidden),
                default                         => new ApiException(ErrorCode::ValidationFailed, $exception->errorCode),
            };
        }
    }
}
