<?php

declare(strict_types=1);

namespace app\admin\middleware;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\AdminAuthService;
use app\Request;
use Closure;
use think\Response;

/**
 * 后台鉴权中间件（规范第十章、计划决策 6）。
 *
 * 请求头 `Authorization: Bearer <token>` 缺失或 token 无效/过期一律 401 unauthenticated
 * （不区分具体原因，避免探测）。鉴权结果解析与 token 续期都交给
 * AdminAuthService::resolveRequestAdmin()（写入 $request->authUser 供后续
 * AdminPermission 与控制器复用），同一次请求内重复调用不会重复触发续期
 * （审核 P2 决议第 11 条）。
 */
final class AdminAuth
{
    public function __construct(private readonly AdminAuthService $service)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $admin = $this->service->resolveRequestAdmin($request);

        if ($admin === null) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        return $next($request);
    }
}
