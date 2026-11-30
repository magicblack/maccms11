<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\social\FeedService;
use app\common\util\ApiResponse;
use app\common\validate\FeedListValidate;
use think\App;
use think\Response;

/**
 * 前台动态流（docs/contracts/openapi.yaml api-feed 标签，阶段 9「互动与
 * 社交」计划任务包 9E）。两个时间线（自己的／关注的人的）均需要登录（路由层
 * 挂 `app\api\middleware\UserAuth`），只做「校验形状 → 调用 Service → 出参」，
 * 业务规则均在 `app\common\service\social\FeedService`。
 *
 * 游标分页：响应 `data.next_cursor` 为 `null` 表示已翻到最后一页；非 null
 * 时传给下一次请求的 `cursor` 查询参数续翻。不使用 `page`/`per_page`/
 * `offset`。
 */
final class Feed extends BaseController
{
    public function __construct(App $app, private readonly FeedService $feedService)
    {
        parent::__construct($app);
    }

    public function me(): Response
    {
        [$cursor, $limit] = $this->parseQuery();

        $result = $this->feedService->myTimeline($this->authUser()->id, $cursor, $limit);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function following(): Response
    {
        [$cursor, $limit] = $this->parseQuery();

        $result = $this->feedService->followingTimeline($this->authUser()->id, $cursor, $limit);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function parseQuery(): array
    {
        $query = $this->request->get();
        $this->validate($query, FeedListValidate::class);

        if (array_diff_key($query, ['cursor' => true, 'limit' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cursor = array_key_exists('cursor', $query) ? (int) $query['cursor'] : null;
        $limit  = array_key_exists('limit', $query) ? (int) $query['limit'] : null;

        return [$cursor, $limit];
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
