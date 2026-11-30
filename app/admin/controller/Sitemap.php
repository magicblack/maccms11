<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\schedule\ScheduleService;
use app\common\service\seo\SitemapBuildService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 后台 sitemap 管理（docs/contracts/openapi.yaml admin-sitemap 标签，
 * 阶段 14「SEO、静态化、多域名」计划任务包 14C）。
 *
 * 权限点 `sitemap.read`（清单）/`sitemap.update`（触发生成，POST 类复用
 * `.update`，同 `domain`/`link` 既定口径，不新发明 `.create`/`.build`）。
 *
 * `build()` **入队，不同步生成**（v11 取舍 4）：复用既有的
 * `ScheduleService::trigger('sitemap_build', ...)`（阶段 12F「定时任务
 * 管理」既有基础设施）——`sitemap_build` 已登记进
 * `app\common\service\schedule\ScheduleRegistry`，`trigger()` 本身就是
 * "写一条 running 记录 + 入队 `RunJob`"，与本包另起一条队列做的事情
 * 完全重复，直接复用即可获得并发保护（同一时刻只有一次 sitemap 生成在
 * 跑）与执行历史（`GET /admin/schedules/sitemap_build/runs`），不需要
 * 重新造一遍。
 */
final class Sitemap extends BaseController
{
    public function __construct(
        App $app,
        private readonly SitemapBuildService $sitemapBuildService,
        private readonly ScheduleService $scheduleService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        if ($query !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok(['items' => $this->sitemapBuildService->adminList()], (string) $this->request->traceId);
    }

    public function build(): Response
    {
        $data = (array) $this->request->post();
        if ($data !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->scheduleService->trigger('sitemap_build', (int) $admin->id);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }
}
