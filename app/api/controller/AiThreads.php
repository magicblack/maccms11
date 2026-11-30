<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\aichat\AiResponsesService;
use app\common\service\aichat\AiThreadOwner;
use app\common\service\aichat\AiThreadService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * AI 找片会话：列表、详情、归档、删除。不是自己的会话一律 404（`AiThreadService`）。
 */
final class AiThreads extends BaseController
{
    public function __construct(
        App $app,
        private readonly AiThreadService $threads,
        private readonly AiResponsesService $responses,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    /** `GET /api/ai/threads`（`?archived=1` 看已归档）。 */
    public function index(): Response
    {
        $this->assertEnabled();
        $query = $this->request->get();
        if (array_diff(array_keys($query), ['archived']) !== [] || !in_array($query['archived'] ?? '0', ['0', '1'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok(['items' => $this->threads->list($this->owner(), ($query['archived'] ?? '0') === '1')], (string) $this->request->traceId);
    }

    /** `GET /api/ai/threads/{id}`。 */
    public function show(string $id): Response
    {
        $this->assertEnabled();

        return ApiResponse::ok($this->threads->show($this->owner(), $id), (string) $this->request->traceId);
    }

    /** `POST /api/ai/threads/{id}/archive`。 */
    public function archive(string $id): Response
    {
        $this->assertEnabled();
        $this->threads->archive($this->owner(), $id);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    /** `DELETE /api/ai/threads/{id}`。 */
    public function delete(string $id): Response
    {
        $this->assertEnabled();
        $this->threads->delete($this->owner(), $id);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    private function assertEnabled(): void
    {
        if (!$this->responses->enabled()) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }

    private function owner(): AiThreadOwner
    {
        return AiThreadOwner::fromRequest($this->request, $this->userAuthService);
    }
}
