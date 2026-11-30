<?php

declare(strict_types=1);

namespace app\api\middleware;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ai\MemberWriteRateLimit as MemberWriteRateLimitService;
use app\common\util\ClientIp;
use app\Request;
use Closure;
use think\Response;

/**
 * 会员 AI 写接口的按会员 + 按 IP 限流，挂在 `POST /api/ai/images`、
 * `POST /api/ai/voice/transcriptions`、`POST /api/ai/playlists` 三条路由上，**排在
 * `UserAuth` 之后**（会员 id 来自鉴权结果）。
 *
 * 只做「调 Service → 超限由 `ApiException` 转 429」，不含业务逻辑。放在中间件而不是各
 * Controller：三个端点分属 `MemberAi` / `MemberPlaylist` 两个控制器，且限流必须发生在
 * 入参校验、扣额度、入队之前，中间件是唯一不会漏挂的位置。
 *
 * 具体口径（会员桶 + IP 桶、`member_write_rate_max=0` 关闭、Valkey 不可用 fail-closed）见
 * `app\common\service\ai\MemberWriteRateLimit` 类文档。
 */
final class MemberWriteRateLimit
{
    public function __construct(private readonly MemberWriteRateLimitService $limit)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        // `UserAuth` 已经把解析结果缓存在请求上；同一路由上排在本中间件之前，这里必定有值。
        // 兜底再取一次，避免将来有人把本中间件单独挂到别的路由上时把会员桶记成 0。
        $user = $request->authUser instanceof User
            ? $request->authUser
            : null;

        if ($user === null) {
            // 与 UserAuth 同口径，不暴露「差在哪一步」。
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        $this->limit->assertAllowed((int) $user->id, ClientIp::resolve($request));

        return $next($request);
    }
}
