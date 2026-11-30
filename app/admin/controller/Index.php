<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\AdminUiService;
use think\App;
use think\Response;

/**
 * admin 应用根路径（阶段 18O「首个管理员与后台界面入口」计划）。
 *
 * `Route::get('/', 'Index/index')`（见 `app/admin/route/route.php`）
 * 同时命中 `GET /admin` 与 `GET /admin/`——`think\app\MultiApp`
 * 解析多应用时把应用名从 pathinfo 里摘除，两者摘除后剩下的应用内
 * pathinfo 都是空串，路由层面无法区分（已用框架源码逐行验证：
 * `MultiApp::parseMultiApp()` 对 `admin`/`admin/` 都把
 * `setPathinfo('')`）。因此"无斜杠时重定向"这条区分只能在这里做，
 * 靠 `$this->request->url()`（原样返回 `REQUEST_URI`，不受 pathinfo
 * 归一化影响）看请求路径是否以 `/` 结尾。
 *
 * 三种响应：
 * 1. 无斜杠（`/admin`）→ 302 重定向到 `/admin/`——hash 路由
 *    （`createWebHashHistory`）下页面内的相对资源路径依赖结尾斜杠。
 * 2. 有斜杠且 `public/admin/index.html` 存在（已构建后台界面）→ 原样
 *    返回该文件内容，`Content-Type: text/html; charset=utf-8`
 *    （`Response::create($html, 'html')` 默认值）、`Cache-Control:
 *    no-cache`——index.html 必须每次重新验证，否则发布新版后浏览器
 *    还拿着旧的入口文件去引用已经不存在的旧 `assets/*` 文件。
 * 3. 有斜杠但未构建（`index.html` 不存在，开发/未部署前端环境的常态）→
 *    回退为原骨架 JSON 探针，不 500、不 404，保持发布前的既有行为不变
 *    （`tests/Feature/RouteMustHttpTest.php` 的既有存活探针用例覆盖这条）。
 *
 * 本入口不挂 `AdminAuth`（登录页的壳，未登录也要能打开）；`GET` 请求
 * 天然不触发 `app\admin\middleware\AdminAuditLogger`
 * （`AdminAuditRecorder::LOGGED_METHODS` 只含
 * POST/PUT/PATCH/DELETE），不需要额外处理。
 */
class Index extends BaseController
{
    public function __construct(App $app, private readonly AdminUiService $adminUiService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $path = (string) parse_url($this->request->url(), PHP_URL_PATH);

        if ($path !== '' && !str_ends_with($path, '/')) {
            return redirect('/admin/');
        }

        $html = $this->adminUiService->readIndexHtml();

        if ($html !== null) {
            return Response::create($html, 'html')->header(['Cache-Control' => 'no-cache']);
        }

        return json(['status' => 'ok', 'data' => ['app' => 'admin'], 'trace_id' => null]);
    }
}
