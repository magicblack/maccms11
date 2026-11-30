<?php

declare(strict_types=1);

namespace app\admin\middleware;

use app\Request;
use Closure;
use think\Response;

/**
 * `admin.php`/`admin.php/<any>` 字面量旧入口 301 到 `/admin/`（阶段 19L
 * 「v10 旧入口兼容」计划批次一，验收方裁定路由方案，理由同
 * `app\api\middleware\LegacyProvideAlias` 类文档）。
 *
 * 判断依据同样是 `$request->url()`——原样返回 `REQUEST_URI`，不受
 * `think\app\MultiApp::parseMultiApp()` 剥离 `.php` 后缀影响
 * （`admin.php` 剥完是本仓库真实存在的 `admin` 应用目录，请求落到既有
 * `admin` 应用，`admin.php/<path>` 这类带路径的请求在 admin 应用路由表
 * 里找不到匹配，只能在应用最外层的中间件里、用原始 URI 拦截）。
 * `app\admin\controller\Index::index()` 判断"无斜杠时重定向"用的是同一
 * 手法，是仓库里已经验证过的既有先例。
 *
 * 裸路径（`admin.php`）与带子路径（`admin.php/vod/index`）一律重定向到
 * `/admin/`，不保留原始子路径/查询串——旧协议里 `admin.php` 之后的路径段
 * 是 v10 自己的控制器/方法/参数寻址方式，在 v11 后台是单页应用（hash
 * 路由）的世界里没有对应关系，能做到的只有把用户带回后台入口，交给
 * 前端自己处理登录态与页面跳转。
 */
final class LegacyPathRedirect
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        if (preg_match('#^/?admin\.php(/.*)?$#', $path) === 1) {
            return redirect('/admin/', 301);
        }

        return $next($request);
    }
}
