<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\UserPublicService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\validate\UserPublicListValidate;
use think\App;
use think\Response;

final class UserPublic extends BaseController
{
    public function __construct(
        App $app,
        private readonly UserPublicService $userPublicService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function profile(int $id): Response
    {
        $this->validateInput($id, false);
        $viewer = $this->userAuthService->resolveRequestUser($this->request);

        return ApiResponse::ok($this->userPublicService->profile($id, $viewer->id ?? 0), (string) $this->request->traceId);
    }

    public function following(int $id): Response
    {
        $query  = $this->validateInput($id, true);
        $result = $this->userPublicService->following($id, $query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function followers(int $id): Response
    {
        $query  = $this->validateInput($id, true);
        $result = $this->userPublicService->followers($id, $query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function feed(int $id): Response
    {
        $query  = $this->validateInput($id, true);
        $result = $this->userPublicService->feed($id, $query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    /** @return array<string, mixed> */
    private function validateInput(int $id, bool $paginated): array
    {
        $this->validate(['id' => $id], ['id' => 'integer|gt:0']);
        $query = $this->request->get();

        if ($paginated) {
            $this->validate($query, UserPublicListValidate::class);
        }

        $allowed = $paginated ? ['page' => true, 'per_page' => true] : [];
        if (array_diff_key($query, $allowed) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $query;
    }
}
