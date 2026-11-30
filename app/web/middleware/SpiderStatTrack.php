<?php

declare(strict_types=1);

namespace app\web\middleware;

use app\common\service\SpiderStatService;
use Closure;
use think\Request;
use think\Response;

/**
 * 前台请求的搜索引擎蜘蛛计数。只看 UA，命中 v10 关键词才计入缓冲；
 * 计数在响应之后、失败不影响页面（`CounterBuffer::incr()` 自带 Valkey 故障降级）。
 */
final class SpiderStatTrack
{
    public function __construct(private readonly SpiderStatService $spiderStat)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $userAgent = $request->header('user-agent', '');
        $this->spiderStat->track(is_string($userAgent) ? $userAgent : '');

        return $response;
    }
}
