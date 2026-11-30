<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\GbookService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\GbookCreateValidate;
use app\common\validate\GbookListValidate;
use think\App;
use think\Response;

/**
 * 前台留言板（docs/contracts/openapi.yaml api-gbook 标签，阶段 9「互动与
 * 社交」计划任务包 9C）。只做「校验形状 → 调用 Service → 出参」，业务规则
 * 全部在 `app\common\service\social\GbookService`。
 */
final class Gbook extends BaseController
{
    public function __construct(
        App $app,
        private readonly GbookService $gbookService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, GbookListValidate::class);

        if (array_diff_key($query, ['rid' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user   = $this->userAuthService->resolveRequestUser($this->request);
        $result = $this->gbookService->list($user, $query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, GbookCreateValidate::class);

        // captcha_id/captcha_code（阶段 19C「图形验证码与找回密码」计划
        // 新增）需要跟着一起放行，否则形状校验通过后会在这道白名单上
        // 被拒（表现为 validation_failed 而不是 captcha 相关的判定）。
        if (array_diff_key($data, [
            'rid'        => true, 'content' => true, 'name' => true,
            'captcha_id' => true, 'captcha_code' => true,
        ]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user = $this->userAuthService->resolveRequestUser($this->request);
        $ip   = ClientIp::resolve($this->request);

        $result = $this->gbookService->store($user, $ip, $data);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
