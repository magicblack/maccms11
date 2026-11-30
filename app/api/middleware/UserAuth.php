<?php

declare(strict_types=1);

namespace app\api\middleware;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\UserAuthService;
use app\Request;
use Closure;
use think\Response;

/**
 * 前台会员鉴权中间件（阶段 6 前置批次「前台会员鉴权」计划）。仿
 * app\admin\middleware\AdminAuth：非全局、逐路由挂载（计划明确要求，不做成
 * 全局中间件——大量前台接口本就允许游客访问）。
 *
 * 请求头 `Authorization: Bearer <token>` 缺失或 token 无效/过期一律 401
 * unauthenticated（不区分具体原因，避免探测）。RBAC 整块砍掉（`user` 表没有
 * `auth` 列），因此没有对应 AdminPermission 的权限点中间件。
 */
final class UserAuth
{
    public function __construct(private readonly UserAuthService $service)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->service->resolveRequestUser($request);

        if ($user === null) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        return $next($request);
    }
}
