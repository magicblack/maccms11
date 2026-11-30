<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\LiveCategoryPublicService;
use app\common\util\ApiResponse;
use app\common\validate\LiveCategoryPublicListValidate;
use think\App;
use think\Response;

/**
 * 公开直播分类查询（docs/contracts/openapi.yaml api-live 标签，阶段 4D
 * 「前台与计数」计划）：`GET /api/live-categories`。无需鉴权，只做
 * 「校验形状 → 调用 Service → 出参」。只有列表，没有单条详情端点、没有
 * 点击计数（见 `LiveCategoryPublicService` 类注释）。
 */
final class LiveCategory extends BaseController
{
    public function __construct(App $app, private readonly LiveCategoryPublicService $liveCategoryPublicService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, LiveCategoryPublicListValidate::class);

        $result = $this->liveCategoryPublicService->list($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }
}
