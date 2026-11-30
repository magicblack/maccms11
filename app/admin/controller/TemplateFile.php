<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\template\TemplatePackageService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * 模板包目录浏览 + 在线编辑（docs/contracts/openapi.yaml admin-template
 * 标签，阶段 19「模板/主题管理」计划任务包 TPL-1，设计文档第 4 节，
 * 权限点 `template.file.read`/`template.file.write`）。
 *
 * 只做「入参校验 → 调用 Service → 出参」，业务逻辑全部在
 * `app\common\service\template\TemplatePackageService`。
 *
 * **历史/回滚两个端点未出现在设计文档第 4 节的表格里**——设计文档 3.2
 * 节要求"编辑快照与回滚"能力，但落地表格漏列了对应端点，本包按派单
 * 要求补上（`GET .../file-history`、`POST .../file-history/rollback`），
 * 已同步写进设计文档「实现记录」一节。`path` 走查询参数/请求体字段而
 * 不是 URL 路径段——`{relpath}` 本身含 `/`，与 `/history`/`/rollback`
 * 这类固定后缀字面量拼在同一条贪婪正则路由里容易产生歧义（`.+` 既能
 * 匹配出"到 `/history` 之前"也能匹配出"整个含 `/history` 的字符串"，
 * 取决于路由注册顺序），改用查询参数/请求体彻底避免这类歧义。
 */
final class TemplateFile extends BaseController
{
    public function __construct(App $app, private readonly TemplatePackageService $templatePackageService)
    {
        parent::__construct($app);
    }

    public function tree(string $dir): Response
    {
        $items = $this->templatePackageService->tree($dir);

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    public function show(string $dir, string $relpath): Response
    {
        $data = $this->templatePackageService->readFile($dir, $relpath);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function save(string $dir, string $relpath): Response
    {
        $data = (array) $this->request->put();
        if (!array_key_exists('content', $data) || !is_string($data['content'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->templatePackageService->saveFile($dir, $relpath, $data['content']);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function destroy(string $dir, string $relpath): Response
    {
        $result = $this->templatePackageService->deleteFile($dir, $relpath);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function history(string $dir): Response
    {
        $relpath = (string) $this->request->get('path', '');
        if ($relpath === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $items = $this->templatePackageService->fileHistory($dir, $relpath);

        return ApiResponse::ok(['items' => $items], (string) $this->request->traceId);
    }

    public function rollback(string $dir): Response
    {
        $data      = (array) $this->request->post();
        $path      = $data['path']      ?? null;
        $timestamp = $data['timestamp'] ?? null;
        if (!is_string($path) || $path === '' || !is_string($timestamp) || $timestamp === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->templatePackageService->rollbackFile($dir, $path, $timestamp);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
