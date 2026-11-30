<?php

declare(strict_types=1);

namespace app\common\service;

use think\App;

/**
 * 后台界面（admin-ui）静态入口读取（阶段 18O「首个管理员与后台界面
 * 入口」计划）。
 *
 * `admin-ui/` 打包到 `public/admin/`（`vite.config.ts` 的 `outDir`，
 * `base` 为 `/admin/`，`createWebHashHistory` hash 路由——静态资源
 * `/admin/assets/*` 是真实文件，由 Web 服务器直接返回、不经过 PHP，
 * 本类只负责 `index.html` 这一个入口文件）。
 *
 * **只读 `index.html`，不接受请求里的任何路径片段**：扫描根目录固定是
 * `basePath()`，只在测试里通过 `config('adminui.path')` 覆盖，生产环境
 * 恒为默认值 `public_path('admin')`。走 `$this->app->config` 而不是
 * `Config` 静态门面——门面绑定的是"当前"容器实例，Feature 用例的
 * `dispatchRequest()` 每次都 `new App(...)` 换掉进程级容器单例，测试
 * helper 往这次请求实际用的容器写的 `adminui.path` 在门面那里读不到
 * （同 `TemplateListService::basePath()` 的既有教训，见该方法 PHPDoc）。
 */
final class AdminUiService
{
    public function __construct(private readonly App $app)
    {
    }

    public function basePath(): string
    {
        $configured = (string) $this->app->config->get('adminui.path', '');

        return $configured !== '' ? $configured : public_path('admin');
    }

    /**
     * 读取 `index.html` 内容；文件不存在或读取失败返回 null，调用方据此
     * 回退到骨架 JSON 探针（不 500、不 404——见
     * `app\admin\controller\Index::index()`）。
     */
    public function readIndexHtml(): ?string
    {
        $path = rtrim($this->basePath(), '/\\') . DIRECTORY_SEPARATOR . 'index.html';

        if (!is_file($path)) {
            return null;
        }

        $content = file_get_contents($path);

        return $content === false ? null : $content;
    }
}
