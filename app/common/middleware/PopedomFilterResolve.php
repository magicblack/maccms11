<?php

declare(strict_types=1);

namespace app\common\middleware;

use app\common\service\PopedomFilterService;
use app\common\service\UserAuthService;
use app\common\util\ClientIdentity;
use app\Request;
use Closure;
use think\Response;

/**
 * 前台列表分类可见性过滤的请求级入口，只挂在 web 应用：
 * 解析本次请求身份，交给 {@see PopedomFilterService::activate()} 算出隐藏分类集合。开关关闭时什么都不做（不解析身份、不查库）。
 */
final class PopedomFilterResolve
{
    public function __construct(
        private readonly PopedomFilterService $popedomFilter,
        private readonly UserAuthService $userAuthService,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->popedomFilter->isEnabled()) {
            $this->popedomFilter->activate(ClientIdentity::resolve($request, $this->userAuthService));
        }

        return $next($request);
    }
}
