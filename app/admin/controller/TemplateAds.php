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
 * 广告位脚本管理（docs/contracts/openapi.yaml admin-template 标签，阶段
 * 19「模板/主题管理」计划任务包 TPL-1，设计文档第 3.5 节、「验收方决定」
 * 第 3 条，权限点 `template.ads.read`/`template.ads.write`）。
 *
 * 管理的是模板包 `asset/{ads_dir}/*.js` 这批文件本身（`ads_dir` 照 v10 取站点配置 `template.ads_dir`，）（对齐总表 #25「广告位
 * 管理」）——只作为静态资源经对象存储/Caddy 返回，服务端永不执行或
 * include，编辑/删除复用与 `TemplateFile` 同一套写入通道
 * （`TemplatePackageService::writeVersion()`：`AdminAuditLogger` 自动
 * 审计 + `history/edits/` 旧内容快照），只是路径与扩展名限定不同。
 */
final class TemplateAds extends BaseController
{
    public function __construct(App $app, private readonly TemplatePackageService $templatePackageService)
    {
        parent::__construct($app);
    }

    public function index(string $dir): Response
    {
        $items = $this->templatePackageService->listAds($dir);

        return ApiResponse::ok(['items' => $items, 'ads_dir' => $this->templatePackageService->adsDir()], (string) $this->request->traceId);
    }

    public function save(string $dir, string $name): Response
    {
        $data = (array) $this->request->put();
        if (!array_key_exists('content', $data) || !is_string($data['content'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->templatePackageService->saveAds($dir, $name, $data['content']);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function destroy(string $dir, string $name): Response
    {
        $result = $this->templatePackageService->deleteAds($dir, $name);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
