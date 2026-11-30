<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\service\LiveCounterService;
use app\common\service\LivePublicService;
use app\common\util\ApiResponse;
use app\common\validate\LivePublicListValidate;
use think\App;
use think\Response;

/**
 * 公开直播频道查询与计数接入（docs/contracts/openapi.yaml api-live 标签，
 * 阶段 4D「前台与计数」计划）。无需鉴权；只做「校验形状 → 调用 Service →
 * 出参」，具体业务规则在 `app\common\service\LivePublicService`（查询/
 * 筛选、可见性）与 `app\common\service\LiveCounterService`（点击计数，
 * 成功一律 204 无响应体，暂不限流——刷量防护留待阶段 7 风控）。`live`
 * 不支持多语言（见 `LivePublicService` 类注释），不带 `?lang=` 也不设
 * `Content-Language` 响应头。
 */
final class Live extends BaseController
{
    public function __construct(
        App $app,
        private readonly LivePublicService $livePublicService,
        private readonly LiveCounterService $liveCounterService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, LivePublicListValidate::class);

        $result = $this->livePublicService->list($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function show(int $id): Response
    {
        $detail = $this->livePublicService->detail($id);

        return ApiResponse::ok($detail, (string) $this->request->traceId);
    }

    public function hit(int $id): Response
    {
        return ApiResponse::ok($this->liveCounterService->hit($id), (string) $this->request->traceId);
    }
}
