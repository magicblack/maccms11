<?php

declare(strict_types=1);

namespace app\api\middleware;

use app\common\service\DomainResolver;
use app\Request;
use Closure;
use think\Response;

/**
 * 多域名解析中间件（阶段 14「SEO、静态化、多域名」计划任务包 14A，v11
 * 取舍 3：`Host` 头不可信）。
 *
 * 挂在 api 应用（`app/api/middleware.php`，'app' 分组，每个 api 请求都会
 * 经过）与 web 应用（`app/web/middleware.php`，阶段 18U「静态生成」补挂，
 * 供 `app\common\util\PageCacheGate` 构造页面缓存 key 的域名分量）——供
 * 14B 页面缓存/14C SEO 数据读取当前请求命中的域名绑定信息。类本身不含任何
 * api 专属逻辑，构造函数只依赖 `DomainResolver`，挂载在哪个 app 不影响
 * 行为，因此两个 app 共用同一个类，不各自复制一份。**不挂在 admin 应用**：
 * 后台走主域访问即可，没有多域名解析的需要，强行挂上去只会让后台平白
 * 多一次 Valkey 读。
 *
 * 本类是仓库里**唯一**读取原始请求 `Host` 的地方（`$request->host(true)`，
 * `strict=true` 只是顺手去掉端口，真正的信任边界校验在
 * `DomainResolver::resolve()` 内部）；读到之后立刻整体交给
 * `DomainResolver::resolve()`，本类自己不对这个原始字符串做任何加工、
 * 不写日志、不拼 URL、不当缓存 key 用，解析结果原样写入
 * `$request->domainContext` 后即弃置原始值。
 */
final class DomainResolve
{
    public function __construct(private readonly DomainResolver $domainResolver)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $request->domainContext = $this->domainResolver->resolve($request->host(true));

        return $next($request);
    }
}
