<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\ChatroomService;
use app\common\service\social\ReportOutcome;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIdentity;
use app\common\util\ClientIp;
use app\common\validate\ChatroomPullValidate;
use app\common\validate\ChatroomSendValidate;
use think\App;
use think\Response;

/**
 * 前台聊天室（docs/contracts/openapi.yaml api-chatroom 标签，阶段 9「互动与
 * 社交」计划任务包 9D）。只做「校验形状 → 调用 Service → 出参」，业务规则
 * 全部在 `app\common\service\social\ChatroomService`。实时下行走 9A 的
 * `GET /api/sse/stream?channels=room:vod:<vod_id>`，本控制器只负责上行
 * 发送与兜底拉取。
 */
final class Chatroom extends BaseController
{
    public function __construct(
        App $app,
        private readonly ChatroomService $chatroomService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, ChatroomPullValidate::class);

        if (array_diff_key($query, ['vod_id' => true, 'after_id' => true, 'limit' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        return ApiResponse::ok($this->chatroomService->pull($query, $identity), (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ChatroomSendValidate::class);

        if (array_diff_key($data, ['vod_id' => true, 'content' => true, 'name' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user     = $this->userAuthService->resolveRequestUser($this->request);
        $ip       = ClientIp::resolve($this->request);
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        $result = $this->chatroomService->send($user, $ip, $identity, $data);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * 照 v10：举报要求登录；同一会员对同一目标 24 小时内重复举报是幂等成功
     * （204，不重复计数）；目标已被处理（`status!=1`）仍按 404，与不存在同一出口。
     */
    public function report(int $id): Response
    {
        $user = $this->userAuthService->resolveRequestUser($this->request);
        $ip   = ClientIp::resolve($this->request);

        if ($this->chatroomService->report($id, $user, $ip) === ReportOutcome::Closed) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return ApiResponse::noContent((string) $this->request->traceId);
    }
}
