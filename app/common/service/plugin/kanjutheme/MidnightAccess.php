<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\UserAuthService;
use app\Request;

/**
 * 午夜剧场门闸：与页面三态一致——已登录且已确认 18+（cookie）。
 */
final class MidnightAccess
{
    public const CONSENT_COOKIE = 'k_midnight_ok';

    public function __construct(
        private readonly UserAuthService $userAuth,
    ) {
    }

    public function assertAllowed(Request $request): void
    {
        if ($this->userAuth->resolvePageUser($request) === null) {
            throw new ApiException(ErrorCode::KanjuthemeMidnightForbidden);
        }
        if ((string) $request->cookie(self::CONSENT_COOKIE) !== '1') {
            throw new ApiException(ErrorCode::KanjuthemeMidnightForbidden);
        }
    }
}
