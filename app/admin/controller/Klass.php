<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\KlassService;
use app\common\util\ApiResponse;
use app\common\validate\ClassWriteValidate;
use app\common\validate\DictionaryDeleteValidate;
use app\common\validate\KlassListValidate;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 后台扩展分类字典维护（docs/contracts/openapi.yaml admin-class 标签，
 * 阶段 1「配置入库」计划做法第 5 条）。类名 `Klass`——`class` 是 PHP 保留字，
 * 只影响类名，路由路径与 API 字段命名对外仍是 `class`/`classes`
 * （计划「实施修订」第 6 条）。
 */
final class Klass extends BaseController
{
    public function __construct(App $app, private readonly KlassService $klassService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $midRaw = $this->request->get('mid');
        $mid    = null;
        if ($midRaw !== null && $midRaw !== '') {
            // 独立审核第一轮 P3-1：先严格校验（拒绝 "abc"/"1.5"/mid[]=1 这类
            // 畸形值）再转型，不能反过来先 (int) 强转再校验——强转本身就会把
            // 畸形值悄悄变成一个"看起来合法"的整数，校验也就形同虚设。
            $this->validate(['mid' => $midRaw], KlassListValidate::class);
            $mid = (int) $midRaw;
        }
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->klassService->list($mid, $page, $perPage);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = $this->request->post();
        $this->validate($data, ClassWriteValidate::class);

        $class = $this->klassService->create((string) $data['name'], (int) $data['mid']);

        return ApiResponse::ok($class, (string) $this->request->traceId);
    }

    public function update(int $id): Response
    {
        $data = $this->request->put();
        $this->validate($data, ClassWriteValidate::class);

        $class = $this->klassService->update($id, (string) $data['name'], (int) $data['mid']);

        return ApiResponse::ok($class, (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        $data = $this->request->delete();
        $this->validate($data, DictionaryDeleteValidate::class);

        $this->klassService->delete((array) $data['ids']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }
}
