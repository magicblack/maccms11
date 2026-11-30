<?php

declare(strict_types=1);

// openapi 应用路由（阶段 15「API 平台」计划任务包 15D「对外端点编排与
// 文档」，v11 取舍 4：版本化用路径前缀 `/openapi/v1/`，不用 Accept 头协商——
// 网关/CDN 对路径的缓存与路由支持远好于头协商，排障时看日志就知道版本）。
// think-multi-app 按路径首段识别应用（`app/openapi/` 目录存在即命中），
// 同 admin/api/web 三个既有应用一致，不需要任何额外配置。
//
// 本文件只做路由编排 + 中间件挂载 + scope 声明，**不新增业务逻辑**：每条
// 路由的控制器要么是已有 Service 的薄封装（`ProvideService`/
// `IngestService`/`VodPublicService`，与 `app/api` 下同名端点复用同一份
// Service，规则不重复、不修改一行），要么是本包本身新增的、纯编排性质的
// ping/spec。
//
// 鉴权链固定两段：`OpenApiAuthMiddleware`（签名 → 时间戳 → nonce → 禁用
// 状态 → scope，见该类文档）必须排在前，`OpenApiQuotaMiddleware`（配额 +
// 限流，取舍 3）排在后——理由见 `OpenApiQuotaMiddleware` 类文档「必须排在
// OpenApiAuthMiddleware 之后」一节。`GET /openapi/v1/spec` 是唯一例外：
// 面向尚未持有凭据的潜在接入方的公开文档端点，不挂任何中间件。

use app\common\middleware\OpenApiAuthMiddleware;
use app\common\middleware\OpenApiQuotaMiddleware;
use app\common\service\openapi\OpenAppScope;
use think\facade\Route;

// 存活 + 签名自检探针（config/route.php 的 url_route_must 安全硬性要求，
// 未显式声明的路径一律 404，同 admin/api/web 三个既有应用一致的做法）。
Route::get('v1/ping', 'Ping/index')->completeMatch()
    ->middleware(OpenApiAuthMiddleware::class, OpenAppScope::CONTENT_READ)
    ->middleware(OpenApiQuotaMiddleware::class);

// 过滤后的 OpenAPI 文档子集（取舍 5，见 OpenApiSpecService 类文档）。
Route::get('v1/spec', 'Spec/index')->completeMatch();

// 内容检索与详情——只读（`content:read`）：复用 VodPublicService/
// ArtPublicService/MangaPublicService，与 `GET /api/vods`/`GET /api/arts`/
// `GET /api/mangas`（阶段 2D/3C）同一套查询/筛选/排序/受限判定规则，
// `Content` 控制器只按 `:type` 分发，不复制任何一条规则。
Route::get('v1/content/:type', 'Content/index')->pattern(['type' => 'vod|art|manga'])->completeMatch()
    ->middleware(OpenApiAuthMiddleware::class, OpenAppScope::CONTENT_READ)
    ->middleware(OpenApiQuotaMiddleware::class);
Route::get('v1/content/:type/:id', 'Content/show')->pattern(['type' => 'vod|art|manga', 'id' => '\d+'])->completeMatch()
    ->middleware(OpenApiAuthMiddleware::class, OpenAppScope::CONTENT_READ)
    ->middleware(OpenApiQuotaMiddleware::class);

// 阶段 8「采集与数据交换」计划任务包 8C 的对外供应/外部接收，纳入统一应用
// 凭据体系：在原有站点对站点的 `?key=` 令牌（`config.provide`，站长可选
// 是否继续要求）之上，叠加应用级 HMAC 签名鉴权 + scope + 配额，两层鉴权
// 各自独立生效、互不替代。
Route::get('v1/provide/:type', 'Provide/show')->pattern(['type' => 'vod|art|manga'])->completeMatch()
    ->middleware(OpenApiAuthMiddleware::class, OpenAppScope::CONTENT_READ)
    ->middleware(OpenApiQuotaMiddleware::class);
Route::post('v1/ingest/:type', 'Ingest/create')->pattern(['type' => 'vod|art|manga'])->completeMatch()
    ->middleware(OpenApiAuthMiddleware::class, OpenAppScope::CONTENT_INGEST)
    ->middleware(OpenApiQuotaMiddleware::class);
