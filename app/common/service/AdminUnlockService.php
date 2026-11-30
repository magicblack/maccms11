<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\auth\LegacyPasswordVerifier;
use app\common\service\social\SocialRateLimiter;

/**
 * 后台锁屏解锁：校验当前管理员的登录密码，
 * 对就放行、错就报错，除此之外不改任何状态（锁屏本身是前端界面状态，没有服务端会话可「解」）。
 *
 * 限流（类别 2 安全）：这个端点是「已登录会话上的密码校验口」，会话令牌被盗时可被用来离线之外的在线猜密码，
 * v10 没有限制。这里复用 `DatabaseSqlService` 二次密码同款的 `SocialRateLimiter` 固定窗口：按管理员 id 计数，
 * 15 分钟内最多 10 次尝试（含成功），超限 429。
 */
final class AdminUnlockService
{
    private const RATE_DOMAIN = 'admin_unlock_password';
    private const RATE_MAX    = 10;
    private const RATE_WINDOW = 900;

    public function __construct(private readonly SocialRateLimiter $limiter)
    {
    }

    /**
     * @throws ApiException too_many_requests / admin_unlock_password_incorrect
     */
    public function unlock(Admin $admin, string $password): void
    {
        $this->limiter->assert(self::RATE_DOMAIN, (string) $admin->id, self::RATE_MAX, self::RATE_WINDOW);

        // ：口令可能仍是 v10 旧形态，与登录同一个校验器。
        if (!LegacyPasswordVerifier::verify($password, (string) $admin->password)) {
            throw new ApiException(ErrorCode::AdminUnlockPasswordIncorrect);
        }
    }
}
