<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\aichat\AiChatGate;
use app\common\service\aichat\AiClientActionService;
use app\common\service\aichat\AiResponseEventWriter;
use app\common\service\aichat\AiResponseFeedbackService;
use app\common\service\aichat\AiResponsesRequest;
use app\common\service\aichat\AiResponsesService;
use app\common\service\aichat\AiResponseTurn;
use app\common\service\aichat\AiSuggestService;
use app\common\service\aichat\AiThreadOwner;
use app\common\service\sse\FrameSink;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\facade\Lang;
use think\Response;

/**
 * AI 找片流式响应、客户端动作回传、反馈与联想。登录态可选：带合法 Bearer 是会员，否则游客
 * （会话按 `X-Client-Id`）。只做「校验形状 → 门槛 → 调 Service → 出参」：门槛在 `AiChatGate`（与 `POST /api/ai/chat` 同一套），
 * 会话、额度、检索与模型调用在 `AiResponsesService`。
 */
final class AiResponses extends BaseController
{
    public function __construct(
        App $app,
        private readonly AiResponsesService $service,
        private readonly AiSuggestService $suggestService,
        private readonly AiChatGate $gate,
        private readonly UserAuthService $userAuthService,
        private readonly FrameSink $sink,
        private readonly AiClientActionService $actions,
        private readonly AiResponseFeedbackService $feedback,
    ) {
        parent::__construct($app);
    }

    /** `POST /api/ai/responses`：事件流（`text/event-stream`）。开始输出之前的失败走普通错误信封。 */
    public function create(): Response
    {
        if (!$this->service->enabled()) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $body = $this->request->post();
        $req  = AiResponsesRequest::fromBody(is_array($body) ? $body : []);

        $owner       = $this->owner();
        $verifyToken = $this->request->header('X-Verify-Token');
        $this->gate->assertAllowed($req->input, ClientIp::resolve($this->request), $owner->isMember(), is_string($verifyToken) ? $verifyToken : null);

        return $this->stream($this->service->prepare($owner, $req));
    }

    /**
     * `POST /api/ai/responses/client-tool-results`：回传客户端动作的执行结果，返回续接生成的事件流。
     * 门槛同 `create()`（以工具名作为「问题」过长度判定）；校验与抢占在 `AiClientActionService::prepareResult()`。
     */
    public function clientToolResults(): Response
    {
        if (!$this->service->enabled()) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $body = $this->request->post();
        $body = is_array($body) ? $body : [];
        if (!is_string($body['action'] ?? null) || $body['action'] === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $owner       = $this->owner();
        $verifyToken = $this->request->header('X-Verify-Token');
        $this->gate->assertAllowed(mb_substr($body['action'], 0, 40), ClientIp::resolve($this->request), $owner->isMember(), is_string($verifyToken) ? $verifyToken : null);

        return $this->stream($this->actions->prepareResult($owner, $body));
    }

    /** `POST /api/ai/responses/{response_id}/feedback`。 */
    public function feedback(string $id): Response
    {
        if (!$this->service->enabled()) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $body = $this->request->post();

        return ApiResponse::ok($this->feedback->submit($this->owner(), $id, is_array($body) ? $body : []), (string) $this->request->traceId);
    }

    /** `GET /api/ai/suggest`。 */
    public function suggest(): Response
    {
        if (!$this->service->enabled()) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $query = $this->request->get();
        if (array_diff(array_keys($query), ['q']) !== [] || (isset($query['q']) && !is_string($query['q']))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->suggestService->suggest((string) ($query['q'] ?? ''), ClientIp::resolve($this->request)), (string) $this->request->traceId);
    }

    private function stream(AiResponseTurn $turn): Response
    {
        $headers = [
            'Content-Type'      => 'text/event-stream; charset=utf-8',
            'Cache-Control'     => 'no-cache',
            'X-Accel-Buffering' => 'no',
            'X-Trace-Id'        => (string) $this->request->traceId,
            'Content-Language'  => Lang::getLangSet(),
        ];
        $this->sink->start(200, $headers);
        // 客户端断开时不要让 PHP 直接终止脚本：要先退还会员额度（AiResponsesService::run()）。EchoFrameSink::start() 设的是 false。
        ignore_user_abort(true);
        $this->service->run($turn, new AiResponseEventWriter($this->sink, static fn (): bool => connection_aborted() === 1));

        return Response::create($this->sink->body(), 'html', 200)->header($headers);
    }

    private function owner(): AiThreadOwner
    {
        return AiThreadOwner::fromRequest($this->request, $this->userAuthService);
    }
}
