<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\SocialRateLimiter;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `PublicApi::apiRateLimit($action, $user_id, $limit, $window)` 的 v11 落点
 * （阶段 19L 批次七 G3，Coupon/Seckill/Order 等写动作共用）：会员桶与来源 IP 桶各自
 * 独立计数，任一超限返回 v10 原样 `{"code":1020,"msg":"请求过于频繁，请在 <window> 秒后再试"}`。
 * 计数后端由 v10 的 Redis（无 Redis 回退缓存）换成 v11 统一的 {@see SocialRateLimiter}
 * （Valkey 固定窗口，Valkey 不可用时 fail-closed）。
 */
final class LegacyApiRateLimiter
{
    public function __construct(private readonly SocialRateLimiter $rateLimiter)
    {
    }

    public function check(Request $request, string $domain, int $userId, int $limit, int $window): ?Response
    {
        try {
            $this->rateLimiter->assert($domain, 'u:' . $userId, $limit, $window);
            $this->rateLimiter->assert(
                $domain,
                'ip:' . ClientIp::rateLimitBucket(ClientIp::resolve($request)),
                $limit,
                $window,
            );
        } catch (ApiException $e) {
            if ($e->code() !== ErrorCode::TooManyRequests) {
                throw $e;
            }

            return LegacyApiEnvelope::fail(1020, LegacyLang::t('anti_scrape/rate_limited', $window));
        }

        return null;
    }
}
