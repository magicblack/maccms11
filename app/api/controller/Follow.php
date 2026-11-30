<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\social\FollowService;
use app\common\service\social\UserPublicService;
use app\common\util\ApiResponse;
use app\common\validate\FollowListValidate;
use think\App;
use think\Response;

/**
 * 前台关注（docs/contracts/openapi.yaml api-follow 标签，阶段 9「互动与
 * 社交」计划任务包 9E）。全部端点需要登录（路由层挂
 * `app\api\middleware\UserAuth`），只做「校验形状 → 调用 Service → 出参」，
 * 业务规则均在 `app\common\service\social\FollowService`。
 */
final class Follow extends BaseController
{
    public function __construct(
        App $app,
        private readonly FollowService $followService,
        private readonly UserPublicService $userPublicService,
    ) {
        parent::__construct($app);
    }

    public function follow(int $id): Response
    {
        $result = $this->followService->follow($this->authUser(), $id);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function unfollow(int $id): Response
    {
        $this->followService->unfollow($this->authUser(), $id);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function following(): Response
    {
        $query = $this->request->get();
        $this->validate($query, FollowListValidate::class);

        if (array_diff_key($query, ['user_id' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $targetUserId = array_key_exists('user_id', $query) ? (int) $query['user_id'] : $this->authUser()->id;

        $result = $this->followService->following($targetUserId, array_diff_key($query, ['user_id' => true]));

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function followers(): Response
    {
        $query = $this->request->get();
        $this->validate($query, FollowListValidate::class);

        if (array_diff_key($query, ['user_id' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $targetUserId = array_key_exists('user_id', $query) ? (int) $query['user_id'] : $this->authUser()->id;

        $result = $this->followService->followers($targetUserId, array_diff_key($query, ['user_id' => true]));

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function mutual(int $id): Response
    {
        $this->validateRelationInput($id);

        return ApiResponse::ok($this->userPublicService->mutual($this->authUser()->id, $id), (string) $this->request->traceId);
    }

    public function status(int $id): Response
    {
        $this->validateRelationInput($id);

        return ApiResponse::ok($this->userPublicService->status($this->authUser()->id, $id), (string) $this->request->traceId);
    }

    private function validateRelationInput(int $id): void
    {
        $this->validate(['id' => $id], ['id' => 'integer|gt:0']);

        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * 当前请求的会员——路由层 `UserAuth` 中间件已保证鉴权通过才会进到这里
     * （同 `UserRecord::authUser()` 既定写法）。
     */
    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
