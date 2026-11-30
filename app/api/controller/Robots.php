<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\seo\RobotsService;
use think\App;
use think\Response;

/**
 * `GET /api/robots`（docs/contracts/openapi.yaml api-robots 标签，阶段
 * 14「SEO、静态化、多域名」计划任务包 14C）。按域名返回不同的
 * `robots.txt` 内容（v11 取舍 5），域名信息来自
 * `app\api\middleware\DomainResolve` 中间件写入的
 * `$request->domainContext`（api 应用全局中间件，见该中间件类文档），
 * 本控制器不读取 `Host`。
 *
 * **前端/CDN 边界**（写进 `docs/contracts/theme-seo.md`）：本端点返回
 * `text/plain`，供 Caddy/前端在各域名的 `/robots.txt` 路径反代到本接口，
 * 或由前台直接请求展示；本仓库不在 web 应用额外声明一条
 * `GET /robots.txt` 路由（避免同一份内容有两个不同的生成入口）。
 *
 * 站点关闭（维护模式）期间本端点仍返回 200：`MaintenanceMode` 豁免精确路径 `robots`（，照 v10 静态
 * robots.txt 不受站点关闭影响，爬虫在维护期收到 503 会把整站当作禁抓）。
 */
final class Robots extends BaseController
{
    public function __construct(App $app, private readonly RobotsService $robotsService)
    {
        parent::__construct($app);
    }

    public function show(): Response
    {
        $domainContext = $this->request->domainContext ?? [
            'domain'    => null,
            'bind_type' => 'site',
            'bind_id'   => null,
            'is_mobile' => false,
            'matched'   => false,
        ];

        $content = $this->robotsService->render($domainContext);

        return Response::create($content, 'html')->header(['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
