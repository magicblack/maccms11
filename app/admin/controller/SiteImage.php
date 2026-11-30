<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\SiteImageService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 站点图片资产（logo/waplogo/banner/App 启动图）接入附件台账（阶段 19
 * 「运维支撑与合规收尾」计划任务包 19Q，docs/contracts/openapi.yaml
 * admin-config 标签，v10 功能对齐总表 P1-7）。
 *
 * 图片本身必须先经既有 `POST /admin/uploads`（`type=image`）上传落对象
 * 存储，拿到返回的 `annex.id` 再传进这里——本控制器不接收
 * `multipart/form-data`（同 `AdminLoginBgImage` 既定分工）。请求体形状
 * 校验、annex 引用登记/解除、写回 `ConfigService` 全部在
 * `app\common\service\SiteImageService`，本类只做「取参 → 调用 →
 * 出参」。权限点沿用既有 `config.read`/`config.update`（这几个字段本来
 * 就属于 `site` scope，不另开权限点）。
 */
final class SiteImage extends BaseController
{
    public function __construct(App $app, private readonly SiteImageService $service)
    {
        parent::__construct($app);
    }

    public function setImage(string $field): Response
    {
        $data = (array) $this->request->put();
        $url  = $this->service->setImage($field, $data);

        return ApiResponse::ok([$field => $url], (string) $this->request->traceId);
    }

    public function clearImage(string $field): Response
    {
        $this->service->clearImage($field);

        return ApiResponse::ok([$field => ''], (string) $this->request->traceId);
    }

    public function addBanner(): Response
    {
        $data   = (array) $this->request->post();
        $banner = $this->service->addBanner($data);

        return ApiResponse::ok(['site_banner' => $banner], (string) $this->request->traceId);
    }

    public function removeBanner(): Response
    {
        $data   = (array) $this->request->delete();
        $banner = $this->service->removeBanner($data);

        return ApiResponse::ok(['site_banner' => $banner], (string) $this->request->traceId);
    }
}
