<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AdminAuthService;
use app\common\service\plugin\aivideo\AivideoAdminService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * AI 短视频插件（aivideo）后台任务台接口（docs/contracts/openapi.yaml admin-plugin-aivideo 标签，），对应 v10 `addons/mpt/controller/Api.php`。
 * 只做「入参校验 → 调 {@see AivideoAdminService} → 出参」；频率限制、插件启用检查、业务失败的错误码都在 Service。
 */
final class PluginAivideo extends BaseController
{
    public function __construct(
        App $app,
        private readonly AivideoAdminService $service,
        private readonly AdminAuthService $adminAuthService,
    ) {
        parent::__construct($app);
    }

    public function vods(): Response
    {
        $query = $this->only($this->request->get(), ['wd']);
        $wd    = $query['wd'] ?? null;
        if (!is_string($wd) || trim($wd) === '' || mb_strlen($wd) > 100) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $this->ok(['items' => $this->service->searchVods($this->adminId(), $wd)]);
    }

    public function preview(): Response
    {
        $data = $this->only((array) $this->request->post(), ['vod_id']);

        return $this->ok($this->service->preview($this->adminId(), $this->positiveInt($data['vod_id'] ?? null)));
    }

    public function tasks(): Response
    {
        $query = $this->only($this->request->get(), ['page', 'task_id', 'vod_id']);

        return $this->ok($this->service->list(
            $this->adminId(),
            isset($query['page']) ? $this->positiveInt($query['page']) : 1,
            isset($query['task_id']) ? $this->positiveInt($query['task_id']) : 0,
            isset($query['vod_id']) ? $this->positiveInt($query['vod_id']) : 0,
        ));
    }

    public function store(): Response
    {
        $data    = $this->only((array) $this->request->post(), ['vod_id', 'subject', 'script', 'terms']);
        $subject = $data['subject'] ?? '';
        $script  = $data['script']  ?? '';
        $terms   = $data['terms']   ?? '';
        if (!is_string($subject) || mb_strlen($subject) > 1000 || !is_string($script) || mb_strlen($script) > 5000) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (is_array($terms)) {
            if (!array_is_list($terms) || count($terms) > 50 || array_filter($terms, static fn (mixed $t): bool => !is_string($t) || mb_strlen($t) > 200) !== []) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        } elseif (!is_string($terms) || mb_strlen($terms) > 2000) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $this->ok($this->service->submit($this->adminId(), $this->positiveInt($data['vod_id'] ?? null), $subject, $script, $terms));
    }

    public function retry(int $id): Response
    {
        return $this->ok($this->service->retry($this->adminId(), $id));
    }

    public function destroy(int $id): Response
    {
        $this->service->remove($this->adminId(), $id);

        return $this->ok(['message' => '']);
    }

    public function cleanup(): Response
    {
        $data = $this->only((array) $this->request->post(), ['days']);
        $days = $data['days'] ?? 30;
        if (!is_int($days) && !(is_string($days) && preg_match('/^-?\d{1,6}$/', $days) === 1)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $removed = $this->service->cleanup($this->adminId(), (int) $days);

        return $this->ok(['removed' => $removed, 'message' => sprintf(\app\common\service\plugin\aivideo\AivideoText::t('tip_cleanup_done'), $removed)]);
    }

    public function advance(): Response
    {
        return $this->ok($this->service->advance($this->adminId()));
    }

    public function ping(): Response
    {
        return $this->ok(['message' => $this->service->ping($this->adminId())]);
    }

    public function status(): Response
    {
        return $this->ok($this->service->status());
    }

    public function cronUrl(): Response
    {
        return $this->ok($this->service->cronUrl());
    }

    private function adminId(): int
    {
        $admin = $this->adminAuthService->resolveRequestAdmin($this->request);

        return $admin !== null ? $admin->id : 0;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>         $allowed
     *
     * @return array<string, mixed>
     */
    private function only(array $input, array $allowed): array
    {
        if (array_diff_key($input, array_flip($allowed)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $input;
    }

    private function positiveInt(mixed $value): int
    {
        $int = filter_var($value, FILTER_VALIDATE_INT);
        if ($int === false || $int < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    /** @param array<string, mixed> $data */
    private function ok(array $data): Response
    {
        return ApiResponse::ok($data, (string) $this->request->traceId);
    }
}
