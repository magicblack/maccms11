<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AdminAuthService;
use app\common\service\social\ChatroomService;
use app\common\util\ApiResponse;
use app\common\util\BatchDeleteTarget;
use app\common\validate\ChatroomAdminListValidate;
use app\common\validate\ChatroomIdsValidate;
use app\common\validate\ChatroomMuteValidate;
use think\App;
use think\Response;

/**
 * 后台聊天室管理（docs/contracts/openapi.yaml admin-chatroom 标签，阶段 9
 * 「互动与社交」计划任务包 9D），权限点 `chatroom.read`/`chatroom.update`/
 * `chatroom.delete`。只做「校验形状 → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\social\ChatroomService`。
 */
final class Chatroom extends BaseController
{
    public function __construct(
        App $app,
        private readonly ChatroomService $chatroomService,
        private readonly AdminAuthService $adminAuthService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, ChatroomAdminListValidate::class);

        if (array_diff_key($query, ['vod_id' => true, 'status' => true, 'report' => true, 'keyword' => true, 'user_id' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->chatroomService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function audit(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ChatroomIdsValidate::class);

        $count = $this->chatroomService->audit(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function block(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ChatroomIdsValidate::class);

        $count = $this->chatroomService->block(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        // ：`{ids}` 或 `{all:true}`（v10 `admin/controller/Chatroom.php:64-82` 的 `all=1` 一键清空）。
        $count = $this->chatroomService->delete(BatchDeleteTarget::parse((array) $this->request->delete()));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }

    public function mute(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ChatroomMuteValidate::class);

        if (array_diff_key($data, ['user_id' => true, 'minutes' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $admin   = $this->adminAuthService->resolveRequestAdmin($this->request);
        $adminId = $admin !== null ? $admin->id : 0;

        $result = $this->chatroomService->mute(
            (int) $data['user_id'],
            array_key_exists('minutes', $data) ? (int) $data['minutes'] : null,
            $adminId,
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function unmute(int $userId): Response
    {
        $admin   = $this->adminAuthService->resolveRequestAdmin($this->request);
        $adminId = $admin !== null ? $admin->id : 0;

        $result = $this->chatroomService->unmute($userId, $adminId);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
