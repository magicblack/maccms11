<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\aichat\AiChatGate;
use app\common\service\aichat\AiChatService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\AiChatValidate;
use think\App;
use think\facade\Lang;
use think\Response;

/**
 * `POST /api/ai/chat`。只做「校验形状 -> 门槛 -> 调 Service -> 出参」，规则见
 * `AiChatGate`（限频/登录/验证码/预算/熔断）与 `AiChatService`（检索与 LLM）。可选鉴权同 `Search`：带合法 Bearer 视为会员，否则游客。
 */
final class AiChat extends BaseController
{
    public function __construct(
        App $app,
        private readonly AiChatGate $gate,
        private readonly AiChatService $chatService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function chat(): Response
    {
        $body = $this->request->post();
        $this->validate($body, AiChatValidate::class);

        $user        = $this->userAuthService->resolveRequestUser($this->request);
        $verifyToken = $this->request->header('X-Verify-Token');
        $this->gate->assertAllowed((string) $body['question'], ClientIp::resolve($this->request), $user !== null, is_string($verifyToken) ? $verifyToken : null);

        $payload = $this->chatService->buildPayload(
            trim((string) $body['question']),
            array_key_exists('mid', $body) ? (int) $body['mid'] : 0,
            array_key_exists('limit', $body) ? (int) $body['limit'] : 6,
        );

        return ApiResponse::ok($payload, (string) $this->request->traceId)
            ->header(['Content-Language' => Lang::getLangSet()]);
    }
}
