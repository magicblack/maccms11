<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User as UserModel;
use app\common\service\RecommendService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\RecommendListValidate;
use think\App;
use think\Response;

/**
 * 个性化推荐（docs/contracts/openapi.yaml api-recommend 标签，阶段 19
 * 「运维支撑与合规收尾」计划任务包 19M，v10 对照
 * `application/api/controller/Recommend.php`）。免鉴权公开端点（游客降级
 * 为热门榜），登录态由 `UserAuthService::resolveRequestUser()` 可选解析
 * （同 `app\api\controller\Topic::digg()` 的既定写法），限频/画像匹配/
 * 降级规则全部在 `RecommendService`，本控制器只做「校验形状 → 取客户端
 * IP/登录态 → 调用 Service → 出参」。
 */
final class Recommend extends BaseController
{
    /** @var array<string, bool> */
    private const ALLOWED_QUERY_KEYS = ['limit' => true, 'mid' => true];

    public function __construct(
        App $app,
        private readonly RecommendService $service,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        if (array_diff_key($query, self::ALLOWED_QUERY_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->validate($query, RecommendListValidate::class);

        $limit = array_key_exists('limit', $query) ? (int) $query['limit'] : 12;

        $ipBucket = ClientIp::rateLimitBucket(ClientIp::resolve($this->request));

        /** @var UserModel|null $user */
        $user = $this->userAuthService->resolveRequestUser($this->request);

        // `mid` 缺省 1（= v10 行为）；非法取值由 `RecommendListValidate` 与 Service 双层拒绝（422）。
        $mid = array_key_exists('mid', $query) ? (int) $query['mid'] : 1;

        $result = $this->service->list($ipBucket, $user?->id, $limit, $mid);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
