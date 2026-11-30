<?php

declare(strict_types=1);

namespace app\admin\middleware;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\plugin\PluginManager;
use app\Request;
use Closure;
use think\Response;

/**
 * 插件专属后台端点的安装状态门，路由用法 `PluginInstalled:<slug>`，排在 AdminPermission 之后。
 *
 * 插件未安装（`plugin` 表无行或 `status=0`）时一律 422 `plugin_not_installed`，不进控制器、不碰插件自带的表——
 * 「保留数据」卸载后不能继续增删改，「删除数据」卸载后表已 DROP、不再报 500。已安装未启用（`status=1`）照常放行，
 * 站长可以先配好再启用。
 */
final class PluginInstalled
{
    public function __construct(private readonly PluginManager $plugins)
    {
    }

    public function handle(Request $request, Closure $next, string $slug): Response
    {
        if (!$this->plugins->isInstalled($slug)) {
            throw new ApiException(ErrorCode::PluginNotInstalled);
        }

        return $next($request);
    }
}
