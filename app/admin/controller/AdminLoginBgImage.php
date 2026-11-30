<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\plugin\adminloginbg\AdminLoginBgImageService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台登录背景图集合管理（docs/contracts/openapi.yaml admin-adminloginbg
 * 标签，阶段 18「插件体系」计划任务包 18B）。字段少且都是标量，未知键/
 * 类型/长度校验放在 `AdminLoginBgImageService`（与 `Link` 控制器同一
 * 分工）。排序与启用/禁用通过普通 `PUT` 局部字段更新完成，不单独开端点。
 * 权限点沿用 18A 的 `plugin.read`/`plugin.update`（计划裁定：这是
 * `adminloginbg` 插件自己的资源管理，不另开权限点）。
 */
final class AdminLoginBgImage extends BaseController
{
    public function __construct(App $app, private readonly AdminLoginBgImageService $service)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, Pagination::class);

        $page    = (int) ($query['page'] ?? 1);
        $perPage = (int) ($query['per_page'] ?? 20);

        $result = $this->service->list($page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();

        $image = $this->service->create($data);

        return ApiResponse::ok($image, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = (array) $this->request->put();

        $image = $this->service->update($id, $data);

        return ApiResponse::ok($image, (string) $this->request->traceId);
    }

    public function destroy(int $id): Response
    {
        $this->service->delete($id);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }
}
