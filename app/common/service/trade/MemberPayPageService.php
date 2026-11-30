<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ConfigService;

/**
 * 前台会员中心充值页 `/user/buy`、支付页 `/user/pay`、发起支付 `/user/gopay`（，v10
 * `index/controller/User.php::buy()`/`pay()`/`gopay()`）的判定顺序与结果。建单、找单、发起支付全部是既有
 * {@see OrderService}（与 api.php `order/create`、`payment/gopay` 同一份），充值卡是 {@see CardService::redeem()}，
 * 本类不另写交易逻辑。
 *
 * 失败结果是 v10 `error()` 在 AJAX 请求下的 `{code, msg}`：数字码取 v10 api.php 同一动作的码，文案取 v10 index
 * 语言项（`web.pay_*`，九种语言）。
 */
final class MemberPayPageService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly PayConfigService $payConfigService,
        private readonly PayChannelCatalog $catalog,
        private readonly OrderService $orderService,
        private readonly CardService $cardService,
    ) {
    }

    /**
     * 充值页与支付页共用的支付配置（已启用的支付方式、下限、换算比例、充值卡入口）。
     *
     * @return array<string, mixed>
     */
    public function payConfig(?User $user): array
    {
        return $this->payConfigService->get($user);
    }

    /**
     * `POST /user/buy`：`flag=card` 用充值卡，否则按 `price` 建一张待支付订单（不调网关，v10 `buy()` 同样只建单）。
     *
     * @param array<string, mixed> $params
     *
     * @return array{code: int, msg: string, data?: array<string, mixed>}
     */
    public function buy(User $user, array $params): array
    {
        if (self::str($params, 'flag') === 'card') {
            return $this->useCard($user, self::str($params, 'card_no'), self::str($params, 'card_pwd'));
        }

        $raw   = self::str($params, 'price');
        $price = $raw === '' ? null : YuanAmount::parse($raw);
        if ($price === null || YuanAmount::toCents($price) <= 0) {
            return ['code' => 1001, 'msg' => (string) lang('web.pay_param_err')];
        }

        try {
            $order = $this->orderService->createOrderRecord($user->id, $price);
        } catch (ApiException $e) {
            if ($e->code() === ErrorCode::ValidationFailed) {
                return ['code' => 1002, 'msg' => (string) lang('web.pay_min', ['min' => $this->orderService->minAmount()])];
            }
            throw $e;
        }

        return ['code' => 1, 'msg' => (string) lang('web.pay_order_created'), 'data' => [
            'order_id'     => $order['id'],
            'order_code'   => $order['code'],
            'order_price'  => $order['price'],
            'order_points' => $order['points'],
            'url'          => '/user/pay?order_code=' . rawurlencode($order['code']),
        ]];
    }

    /**
     * `GET /user/pay`：本人订单，取不到（不存在或是别人的）给 null。
     *
     * @return array<string, mixed>|null
     */
    public function ownOrder(User $user, string $code): ?array
    {
        if (preg_match('/^[0-9A-Za-z]{1,30}$/', $code) !== 1) {
            return null;
        }

        return $this->orderService->legacyFindOwn($user->id, null, $code);
    }

    /**
     * `POST /user/gopay`：判定顺序照 v10——三参数全空 → 通道未开启 → 本人订单 → 未支付 → 调驱动。
     *
     * @param array<string, mixed> $params
     *
     * @return array{code: int, msg: string}|array{code: 1, payment: string, order: array<string, mixed>, pay_url: string}
     */
    public function gopay(User $user, array $params, string $clientIp): array
    {
        $code    = self::str($params, 'order_code');
        $id      = (int) self::str($params, 'order_id');
        $payment = strtolower(self::str($params, 'payment'));

        if ($code === '' && $id === 0 && $payment === '') {
            return ['code' => 1001, 'msg' => (string) lang('web.pay_param_err')];
        }

        // v10 只看该通道 appid 是否为空（`$GLOBALS['config']['pay'][$payment]['appid'] == ''`）。
        if (!$this->catalog->isOpenForPayment($payment, $this->configService->get('pay'))) {
            return ['code' => 1002, 'msg' => (string) lang('web.pay_payment_off')];
        }

        $order = $this->orderService->findOwnByIdAndCode($user->id, $id, $code);
        if ($order === null) {
            return ['code' => 1003, 'msg' => (string) lang('web.pay_order_not')];
        }
        if ((int) $order['status'] === 1) {
            return ['code' => 1004, 'msg' => (string) lang('web.pay_order_paid')];
        }

        $payType = self::str($params, 'paytype');
        $result  = $this->orderService->startPayment($order, $payment, $clientIp, $payType === '' ? null : $payType);

        return ['code' => 1, 'payment' => $payment, 'order' => $order, 'pay_url' => $result['pay_url']];
    }

    /**
     * @return array{code: int, msg: string}
     */
    private function useCard(User $user, string $no, string $password): array
    {
        if ($no === '' || $password === '') {
            return ['code' => 1001, 'msg' => (string) lang('web.pay_param_err')];
        }

        try {
            $result = $this->cardService->redeem($user->id, $no, $password);
        } catch (ApiException $e) {
            // v10 `Card::useData()`：卡号不存在 / 口令错 / 已用过都是 1002「充值卡信息有误」；限频是 v11 的可选防线（出厂关闭）。
            return match ($e->code()) {
                ErrorCode::CardInvalid, ErrorCode::CardAlreadyUsed => ['code' => 1002, 'msg' => (string) lang('web.pay_card_err')],
                default                                            => ['code' => 1004, 'msg' => (string) lang($e->code()->messageKey())],
            };
        }

        return ['code' => 1, 'msg' => (string) lang('web.pay_card_ok', ['points' => $result['points']])];
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function str(array $params, string $key): string
    {
        $value = $params[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
