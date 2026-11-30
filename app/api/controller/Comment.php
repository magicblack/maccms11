<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\CommentService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIdentity;
use app\common\util\ClientIp;
use app\common\validate\CommentCreateValidate;
use app\common\validate\CommentListValidate;
use app\common\validate\DiggRequestValidate;
use think\App;
use think\Response;

/**
 * 前台评论（docs/contracts/openapi.yaml api-comment 标签，阶段 9「互动与
 * 社交」计划任务包 9B）。只做「校验形状 → 调用 Service → 出参」，业务规则
 * 全部在 `app\common\service\social\CommentService`。
 */
final class Comment extends BaseController
{
    public function __construct(
        App $app,
        private readonly CommentService $commentService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, CommentListValidate::class);

        if (array_diff_key($query, ['mid' => true, 'rid' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->commentService->list($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, CommentCreateValidate::class);

        // captcha_id/captcha_code（阶段 19C「图形验证码与找回密码」计划
        // 新增）需要跟着一起放行，否则形状校验通过后会在这道白名单上
        // 被拒（表现为 validation_failed 而不是 captcha 相关的判定）。
        if (array_diff_key($data, [
            'mid'        => true, 'rid' => true, 'pid' => true, 'content' => true, 'name' => true,
            'captcha_id' => true, 'captcha_code' => true,
        ]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user = $this->userAuthService->resolveRequestUser($this->request);
        $ip   = ClientIp::resolve($this->request);

        $result = $this->commentService->create($user, $ip, $data);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function vote(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, DiggRequestValidate::class);

        if (array_diff_key($data, ['direction' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user     = $this->userAuthService->resolveRequestUser($this->request);
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $this->commentService->vote($id, (string) $data['direction'], $user, $identity);

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function report(int $id): Response
    {
        $ip       = ClientIp::resolve($this->request);
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $this->commentService->report($id, $ip, $identity);

        return ApiResponse::noContent((string) $this->request->traceId);
    }
}
