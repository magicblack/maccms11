<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\model\User;
use app\common\service\seckill\SeckillService;
use app\common\util\ApiResponse;
use app\common\validate\Pagination;
use think\App;
use think\Response;

/**
 * 前台秒杀（docs/contracts/api-seckill.md，阶段 11「会员变现」计划
 * 任务包 11D「优惠券 + 秒杀」）。只做「校验形状 → 调用 Service → 出参」，
 * 业务规则全部在 `app\common\service\seckill\SeckillService`。
 */
final class Seckill extends BaseController
{
    public function __construct(App $app, private readonly SeckillService $seckillService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /api/seckills`：当前进行中的秒杀活动。
     */
    public function index(): Response
    {
        $page    = (int) $this->request->get('page', 1);
        $perPage = (int) $this->request->get('per_page', 20);
        $this->validate(['page' => $page, 'per_page' => $perPage], Pagination::class);

        $result = $this->seckillService->listActive($page, $perPage, (int) $this->authUser()->id);

        return ApiResponse::paginated($result['items'], $page, $perPage, $result['total'], (string) $this->request->traceId);
    }

    /**
     * `POST /api/seckills/:id/purchase`：秒杀下单。
     */
    public function purchase(int $id): Response
    {
        $result = $this->seckillService->purchase($this->authUser()->id, $id);

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
