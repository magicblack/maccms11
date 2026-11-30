<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\seo\SeoMetaService;
use app\common\util\ApiResponse;
use think\App;
use think\Response;

/**
 * SEO 元数据（docs/contracts/openapi.yaml api-seo 标签，阶段 14「SEO、
 * 静态化、多域名」计划任务包 14C）。入参校验 + 出参在本类，域名/模板/
 * 内容查询全在 `SeoMetaService`（同既有分工）。
 *
 * `path` 只用来拼 `canonical`/`alternate` 的路径部分与识别页型——**不是**
 * 域名来源，域名恒来自 `SeoMetaService` 内部调用的
 * `DomainResolver::canonicalDomain()`/`mobileDomain()`，本控制器不读取
 * 原始 `Host`（见 `SeoMetaService` 类文档"取舍 3"一节）。
 *
 * **`site_id`（阶段 18W「多站（站群）能力」计划任务包 18W-5「多站 SEO
 * 集成、预热与推送按站点扇出」新增）**：本控制器现在会读取
 * `$request->domainContext['site_id']` 传给 `SeoMetaService::meta()`——
 * 与读取原始 `Host` 不是同一件事：`domainContext` 由 `app\api\middleware\
 * DomainResolve` 中间件写入，`site_id` 是 `DomainResolver::resolve()`
 * 命中 `domain` 表白名单后才算出的派生整数（未命中时恒为 `null`），不
 * 采信任何未经校验的请求方输入，不违反"不信任 Host"这条取舍。
 */
final class Seo extends BaseController
{
    private const PATH_PATTERN = '/^\/(?!\/|\\\\)\S*$/D';

    private const PATH_MAX_LENGTH = 500;

    public function __construct(App $app, private readonly SeoMetaService $seoMetaService)
    {
        parent::__construct($app);
    }

    public function meta(): Response
    {
        $query = $this->request->get();

        if (array_diff_key($query, ['path' => true]) !== [] || !array_key_exists('path', $query)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $path = $query['path'];
        if (!is_string($path) || mb_strlen($path) > self::PATH_MAX_LENGTH || preg_match(self::PATH_PATTERN, $path) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        /** @var array{domain: ?string, bind_type: string, bind_id: ?int, site_id: ?int, is_mobile: bool, matched: bool}|null $domainContext */
        $domainContext = $this->request->domainContext;
        $siteId        = $domainContext['site_id'] ?? null;

        $data = $this->seoMetaService->meta($path, $siteId);

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }
}
