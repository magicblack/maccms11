<?php

declare(strict_types=1);

namespace app\admin\middleware;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\Request;
use Closure;
use think\Response;

/**
 * 后台权限点中间件（规范第十章、计划决策 6），路由用法 `AdminPermission:<资源>.<动作>`。
 *
 * 必须排在 AdminAuth 之后，依赖 $request->authUser 已由其写入；权限点数组里含 `*`
 * 或恰好含目标点即放行，否则 403 forbidden。
 *
 * ：参数可写成 `粗点|细点`，持有任一即放行——细点与 v10 的单个页面/动作一一对应，让 v10 子管理员升级后
 * 能做的事不少于 v10，同时不授予粗点包含的其它动作。`{var}` 占位符取路由变量（`config_scope.{scope}`），路由变量缺失时该候选
 * 不匹配；替换后按原样精确比较，`auth` 里的点已由目录校验，任何路由取值都拼不出别的已授权点。
 */
final class AdminPermission
{
    public function handle(Request $request, Closure $next, string $point): Response
    {
        $admin = $request->authUser;

        if (!$admin instanceof Admin || !$this->allows($admin, $request, $point)) {
            throw new ApiException(ErrorCode::Forbidden);
        }

        return $next($request);
    }

    private function allows(Admin $admin, Request $request, string $spec): bool
    {
        foreach (explode('|', $spec) as $candidate) {
            $resolved = preg_replace_callback('/\{([a-z_]+)\}/', static function (array $m) use ($request): string {
                $value = $request->route($m[1]);

                return is_string($value) ? $value : "\0";
            }, $candidate);
            if (is_string($resolved) && !str_contains($resolved, "\0") && $admin->hasPermission($resolved)) {
                return true;
            }
        }

        return false;
    }
}
