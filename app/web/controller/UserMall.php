<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\legacyapi\LegacyLang;
use app\common\service\trade\MallGoodsService;
use app\common\service\trade\MallOrderService;
use app\common\service\UserAuthService;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台会员中心「积分商城」「我的商城订单」（阶段 19「运维支撑与合规
 * 收尾」计划任务包 19U「前台会员中心」，对齐总表 P1-1，v10 事实：
 * `User::mall()`/`mall_orders()`）。兑换本身走既有
 * `POST /api/mall/orders`（`MallOrderService::redeem()`），不在这里
 * 重复实现。
 *
 * **范围简化**：v10 `mall()` 支持按 `type`（`vip`/`card`/
 * `download_quota`）筛选商品列表，`MallGoodsService::listForUser()`
 * 现状明确"不接受任何筛选参数"（阶段 11E 既定设计，类文档原文），
 * 本包不改动这条既有的设计决定，`/user/mall` 因此不透传 `type` 过滤——
 * 一次性返回全部上架商品，按 `type` 分组展示交给前端在客户端完成，见
 * 「范围外」一节。
 */
final class UserMall extends MemberPageController
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE     = 100;


    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly MallGoodsService $mallGoodsService,
        private readonly MallOrderService $mallOrderService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    /** `GET /user/mall`：上架商品列表（游客/会员均可浏览，v10 无独立登录门槛）。 */
    public function mall(): Response
    {
        // ：v10 `User::mall()`——type 服务端筛选、`limit<20 → 20`、分页链接。
        $type          = trim((string) $this->request->get('type', ''));
        $limit         = $this->limit();
        $data          = $this->baseEnvelope();
        $data['mall']  = $this->mallGoodsService->listForUser($this->page(), $limit, $type);
        $data['type']  = $type;
        $data['page']  = $this->page();
        $data['limit'] = $limit;

        return ThemeRenderer::render($this->app, 'user/mall', $data);
    }

    /** `GET /user/mall-orders`：本人商城兑换订单列表，需要登录。 */
    public function mallOrders(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $data                = $this->baseEnvelope();
        $data['mall_orders'] = $this->mallOrderService->pageListOwn($user->id, $this->page(), $this->limit());

        return ThemeRenderer::render($this->app, 'user/mall_orders', $data);
    }

    /**
     * v10 `index.php/user/ajax_mall_goods`：游客 `{code:1001,msg:未登录,list:[]}`，其余见
     * {@see MallGoodsService::legacyAjaxList()}。
     */
    public function ajaxMallGoods(): Response
    {
        if ($this->userAuthService->resolvePageUser($this->request) === null) {
            return json(self::legacyNotLogin());
        }

        return json($this->mallGoodsService->legacyAjaxList(trim((string) $this->request->param('type', '')), $this->page(), $this->limit()));
    }

    /** v10 `index.php/user/ajax_mall_orders`，见 {@see MallOrderService::legacyAjaxList()}。 */
    public function ajaxMallOrders(): Response
    {
        $user = $this->userAuthService->resolvePageUser($this->request);
        if ($user === null) {
            return json(self::legacyNotLogin());
        }

        return json($this->mallOrderService->legacyAjaxList($user->id, $this->page(), $this->limit()));
    }

    /**
     * v10 `ajax_mall_*` 未登录响应（`lang('index/no_login')`）。
     *
     * @return array{code: int, msg: string, list: list<never>}
     */
    private static function legacyNotLogin(): array
    {
        return ['code' => 1001, 'msg' => LegacyLang::t('index/no_login'), 'list' => []];
    }

    private function page(): int
    {
        return max(1, (int) $this->request->get('page', 1));
    }

    /** v10 `limit<20 → 20`。 */
    private function limit(): int
    {
        return min(self::MAX_PER_PAGE, max(self::DEFAULT_PER_PAGE, (int) $this->request->get('limit', self::DEFAULT_PER_PAGE)));
    }
}
