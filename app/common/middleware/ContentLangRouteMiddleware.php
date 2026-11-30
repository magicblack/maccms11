<?php

declare(strict_types=1);

namespace app\common\middleware;

use Closure;
use think\App;
use think\Request;
use think\Response;

final class ContentLangRouteMiddleware
{
    public function __construct(private readonly App $app)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (trim($request->pathinfo(), '/') === 'lang/switch') {
            $this->app->http->name('web');
        }

        return $next($request);
    }
}
