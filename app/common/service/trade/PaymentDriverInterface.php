<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\exception\ApiException;

/**
 * 支付网关驱动契约（阶段 11「会员变现」计划任务包 11C，v11 取舍 4）。
 *
 * 只定义「创建一笔待支付订单」「验签一次回调」两个动作，均不直接操作
 * `payment_order`/`points_log`——落库与积分入账在 `OrderService`，驱动
 * 只做与具体网关协议相关的部分（签名/验签/出站调用）。
 */
interface PaymentDriverInterface
{
    /**
     * @param string $clientIp 发起充值请求的会员客户端 IP（阶段 19「支付驱动对齐
     *                         v10」计划任务包 19B 返工新增：`app\common\util\ClientIp::
     *                         resolve()` 在下单入口解析出的结果，与注册限流同一来源）。
     *                         Weixin `spbill_create_ip`、Jeepay `clientIp` 直接使用；
     *                         其余四个驱动的协议里没有这个字段，忽略不用（协议形状见
     *                         各驱动类文档，非本方法遗漏）。
     * @param string|null $payType 请求方指定的子渠道（v10 `paytype`，同一批返工新增），
     *                              只有 Codepay/Epay/Zhapay/Jeepay 支持——驱动内部按
     *                              自身 `config.pay.*` 允许列表校验并在为 null 时取
     *                              列表第一项（{@see PayTypeSelector::resolve()}）；
     *                              Alipay/Weixin 协议没有子渠道概念，忽略不用。是否
     *                              校验"该驱动不支持却收到非 null 值"由调用方
     *                              （`OrderService::createOrder()`）负责，不在这里做。
     *
     * @param string $returnUrl 付款后浏览器同步回跳地址（，照 v10：Alipay/Codepay/Epay/Zhapay 是 v10 旧回调地址
     *                          `index.php/payment/notify/pay_type/<驱动>`，GET 回跳即验签入账；Jeepay 是会员订单页；Weixin 没有）。
     *                          空串时沿用 `$notifyUrl`（直接调驱动的单测场景），`OrderService` 总是显式给出
     *
     * @param int $userId 下单会员 id，0 表示未知（直接调驱动的单测场景）
     *
     * @return array{pay_url: string} 供前端跳转/展示二维码的地址
     */
    public function createPayment(string $orderCode, int|float $amountYuan, string $notifyUrl, string $clientIp, ?string $payType = null, string $returnUrl = '', int $userId = 0): array;

    /**
     * 验签 + 从回调原始报文里解析出订单号与金额（元，整元为 `int`，带小数为 `float`，见 {@see YuanAmount}）。**只信任报文
     * 内经签名覆盖的字段，不接受任何未经验签的旁路输入**（v11 取舍 5）。
     *
     * 验签通过只表示报文确实来自该网关、未被篡改，**不等于这笔交易成功**
     * ——驱动必须在返回前一并校验报文里签名覆盖的业务状态字段（Alipay
     * `trade_status` 需 ∈ {`TRADE_SUCCESS`, `TRADE_FINISHED`}；Weixin
     * `return_code`/`result_code` 需同时为 `SUCCESS`），非成功值一律按
     * 验签失败同等处理：抛异常，不返回，调用方不入账、不改订单状态。
     *
     * `amount` 为 `null` 表示该网关回调报文不带金额字段，调用方不做金额比对；
     * 报文带了金额就必须返回解析结果，由调用方比对。
     *
     * @return array{order_code: string, amount: int|float|null}
     *
     * @throws ApiException pay_sign_invalid / pay_trade_not_success
     */
    public function verifyNotify(string $rawBody): array;

    /**
     * 处理成功后应答给网关的原始响应体（各网关约定不同，如支付宝要求
     * 收到后原样返回字符串 `success`）。
     */
    public function ackBody(): string;
}
