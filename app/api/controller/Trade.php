<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\trade\CardService;
use app\common\service\trade\ContentUnlockService;
use app\common\service\trade\GroupUpgradeService;
use app\common\service\trade\OrderService;
use app\common\service\trade\PayConfigService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\validate\TradeCreateOrderValidate;
use app\common\validate\TradeRedeemCardValidate;
use app\common\validate\TradeUnlockContentValidate;
use app\common\validate\TradeUpgradeGroupValidate;
use think\App;
use think\Response;

/**
 * 前台储值订单 + 支付方式 + 卡密（docs/contracts/api-trade.md，阶段 11
 * 「会员变现」计划任务包 11C）。只做「校验形状 → 调用 Service → 出参」，
 * 业务规则全部在 `app\common\service\trade` 各 Service。
 */
final class Trade extends BaseController
{
    public function __construct(
        App $app,
        private readonly OrderService $orderService,
        private readonly CardService $cardService,
        private readonly ContentUnlockService $contentUnlockService,
        private readonly GroupUpgradeService $groupUpgradeService,
        private readonly PayConfigService $payConfigService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    /**
     * `GET /api/trade/pay-config`：充值弹层所需的公开支付配置（THM-1）。
     * 公开端点，登录态可选（`resolveRequestUser()`）：有有效 Bearer 时回显
     * `is_login`/`user_points`，否则按游客处理。不接受任何查询参数（未声明的
     * 查询键一律 422，同其它前台公开端点口径）。
     */
    public function payConfig(): Response
    {
        if ($this->request->get() !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user = $this->userAuthService->resolveRequestUser($this->request);

        return ApiResponse::ok($this->payConfigService->get($user), (string) $this->request->traceId);
    }

    /**
     * `POST /api/trade/orders`：创建储值订单。`payment`（可选）：用户自选的
     * 支付通道，照 v10 `gopay`，未传用 `config.pay.driver`，判定在
     * `OrderService::createOrder()`。`pay_type`（阶段 19「支付
     * 驱动对齐 v10」计划任务包 19B 验收返工新增，可选）：所选通道的
     * 子渠道，是否合法由 `OrderService::createOrder()` 按运行时配置判断
     * （见其类文档），这里只透传。
     */
    public function createOrder(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, TradeCreateOrderValidate::class);

        if (array_diff_key($data, ['amount' => true, 'coupon_id' => true, 'pay_type' => true, 'payment' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $couponId = array_key_exists('coupon_id', $data) ? (int) $data['coupon_id'] : null;
        $payType  = array_key_exists('pay_type', $data) ? (string) $data['pay_type'] : null;
        $payment  = array_key_exists('payment', $data) ? (string) $data['payment'] : null;

        $result = $this->orderService->createOrder(
            $this->authUser()->id,
            (int) $data['amount'],
            $couponId,
            $payType,
            ClientIp::resolve($this->request),
            $payment,
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `GET /api/trade/orders/{code}`：本人订单查询。
     */
    public function showOrder(string $code): Response
    {
        $result = $this->orderService->showOrder($this->authUser()->id, $code);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /api/trade/pay/notify/{driver}`：支付网关回调。不挂鉴权
     * 中间件（路由层未挂 `UserAuth`），限频在
     * `OrderService::handleNotify()` 内部处理。回调只信任报文内经验签
     * 的数据，不信任 URL 上的 `:driver` 之外的任何参数。
     */
    public function notify(string $driver): Response
    {
        $rawBody = $this->request->getInput();
        if ($rawBody === '') {
            // 测试/极少数客户端场景下请求体走的是标准表单字段而非原始流
            // （见 tests/Feature/Trade/OrderNotifyTest.php），按同样的
            // key=value&key=value 形状重新序列化，驱动的验签逻辑不区分
            // 数据来源，只要签名基串与网关计算时一致即可。
            $rawBody = http_build_query($this->request->post());
        }
        if ($rawBody === '') {
            // ：已经发出的 v11 订单把本地址当成了浏览器回跳地址，付款后浏览器 GET 回来，参数在查询串里；
            // 照 v10（回调地址 GET/POST 都接、同一个验签入账）按同样形状序列化。
            $rawBody = http_build_query($this->request->get());
        }

        $result = $this->orderService->handleNotify($driver, $rawBody, $this->request->ip());

        return Response::create($result['ack'], 'html')->header(['X-Trace-Id' => (string) $this->request->traceId]);
    }

    /**
     * `POST /api/trade/cards/redeem`：核销卡密。
     */
    public function redeemCard(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, TradeRedeemCardValidate::class);

        if (array_diff_key($data, ['no' => true, 'password' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->cardService->redeem($this->authUser()->id, (string) $data['no'], (string) $data['password']);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /api/trade/content/unlock`：花积分购买内容权限。
     */
    public function unlockContent(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, TradeUnlockContentValidate::class);

        if (array_diff_key($data, ['mid' => true, 'dimension' => true, 'id' => true, 'sid' => true, 'nid' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user   = $this->authUser();
        $result = $this->contentUnlockService->unlock(
            $user->id,
            (string) $data['mid'],
            (string) $data['dimension'],
            (int) $data['id'],
            (int) ($data['sid'] ?? 0),
            (int) ($data['nid'] ?? 0),
            ClientIp::resolve($this->request),
            $user->name,
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /api/trade/groups/upgrade`：花积分升级会员组。
     */
    public function upgradeGroup(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, TradeUpgradeGroupValidate::class);

        if (array_diff_key($data, ['group_id' => true, 'duration' => true, 'idempotency_key' => true, 'coupon_id' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->groupUpgradeService->upgrade(
            $this->authUser()->id,
            (int) $data['group_id'],
            (string) $data['duration'],
            (string) $data['idempotency_key'],
            array_key_exists('coupon_id', $data) ? (int) $data['coupon_id'] : null,
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    private function authUser(): User
    {
        /** @var User $user */
        $user = $this->request->authUser;

        return $user;
    }
}
