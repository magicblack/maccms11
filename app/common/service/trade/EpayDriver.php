<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

/**
 * 易支付（彩虹易支付协议）驱动（阶段 19「支付驱动对齐 v10」计划任务包
 * 19B，v10 源码 `application/common/extend/pay/Epay.php`）。协议形状、
 * 出站方式（本驱动不发起任何出站调用，纯本地签名拼 URL）、子渠道选择
 * 均同 {@see CodepayDriver} 类文档，不重复。
 *
 * **网关地址无默认值**：易支付协议是自托管软件（"彩虹易支付"及其各种
 * 衍生实现），不存在唯一的官方域名，`config.pay.epay_gateway_url` 必须
 * 由站长按自己接入的实例填写（本驱动会在其后拼接 `submit.php`，与 v10
 * `Epay.php::submit()` 的拼接方式一致）。
 *
 * **相对 v10 的一处硬化**：v10 `Epay.php::notify()` 只校验签名与
 * `out_trade_no` 非空，**没有校验业务状态字段 `trade_status`**——这是
 * v10 源码的协议不完整之处（本包报告「v10 源码协议不完整之处」一节
 * 已列出）。易支付协议标准回调报文里确有 `trade_status` 字段（成功值
 * `TRADE_SUCCESS`），与本仓库
 * `PaymentDriverInterface::verifyNotify()` 的硬性约定（验签通过不等于
 * 交易成功，必须额外校验签名覆盖的业务状态字段）一致，因此本驱动在此
 * 补上这条校验，不是纯照抄 v10。
 */
final class EpayDriver implements PaymentDriverInterface
{
    /** v10 `Epay.php:12` 的子渠道编号映射。 */
    private const PAY_TYPE_MAP = ['1' => 'alipay', '2' => 'qqpay', '3' => 'wxpay'];

    public function __construct(
        private readonly string $appId,
        private readonly string $secret,
        private readonly string $gatewayUrl,
        private readonly string $payType,
    ) {
    }

    /**
     * 易支付协议没有终端 IP 字段（见 v10 `Epay.php::submit()`），
     * `$clientIp` 只是为满足 `PaymentDriverInterface` 统一签名而接收，
     * 不参与本方法逻辑。
     *
     * @return array{pay_url: string}
     */
    public function createPayment(string $orderCode, int|float $amountYuan, string $notifyUrl, string $clientIp, ?string $payType = null, string $returnUrl = '', int $userId = 0): array
    {
        $params = [
            'pid'          => $this->appId,
            'notify_url'   => $notifyUrl,
            'return_url'   => $returnUrl !== '' ? $returnUrl : $notifyUrl,
            'out_trade_no' => $orderCode,
            // v10 `Epay.php:25` 写死中文并带会员 id。
            'name'  => '积分充值（UID：' . $userId . '）',
            'money' => (string) $amountYuan,
        ];

        // v10 `submit()`：请求子渠道是 1/2/3 时映射成 alipay/qqpay/wxpay，否则不传 `type`，网关展示自带的收银台
        // 让会员自己挑。请求直接给名称（alipay/qqpay/wxpay）也认；未传时沿用
        // `epay_pay_type` 第一项（出厂为空，即不传，同 v10）。
        $type = $payType === null
            ? (PayTypeSelector::allowedValues($this->payType)[0] ?? '')
            : (self::PAY_TYPE_MAP[$payType] ?? (in_array($payType, self::PAY_TYPE_MAP, true) ? $payType : ''));
        if ($type !== '') {
            $params['type'] = $type;
        }

        $params['sign'] = self::sign($params, $this->secret);
        // `sign_type` 与其它易支付实现的标准请求参数一致（v10
        // `submit()` 里没有显式带上这个字段，但 `notify()` 校验签名时
        // 明确把它当成"会出现在报文里、但不参与签名"的字段处理——为免
        // 网关侧把缺少 `sign_type` 的请求判为参数不全，这里按标准协议
        // 补上，不计入签名基串，做法与 v10 `notify()` 的这条既有排除
        // 逻辑完全对齐）。
        $params['sign_type'] = 'MD5';

        return ['pay_url' => $this->gatewayUrl . 'submit.php?' . http_build_query($params)];
    }

    /**
     * @return array{order_code: string, amount: int|float}
     */
    public function verifyNotify(string $rawBody): array
    {
        parse_str($rawBody, $params);

        if (!isset($params['out_trade_no'], $params['money'], $params['sign'], $params['trade_status'])
            || !is_string($params['out_trade_no']) || !is_string($params['money'])
            || !is_string($params['trade_status'])
        ) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        $amount = YuanAmount::parse($params['money']);
        if ($amount === null) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        if (!self::verify($params, $this->secret)) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        // 见类文档「相对 v10 的一处硬化」：v10 未校验这一项，本驱动按
        // v11 铁律补上。
        if ($params['trade_status'] !== 'TRADE_SUCCESS') {
            throw new ApiException(ErrorCode::PayTradeNotSuccess);
        }

        return ['order_code' => $params['out_trade_no'], 'amount' => $amount];
    }

    public function ackBody(): string
    {
        return 'success';
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function sign(array $params, string $secret): string
    {
        return md5(self::signContent($params) . $secret);
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function verify(array $params, string $secret): bool
    {
        // 见 CodepayDriver::verify() 同一处注释：显式 (string) 转换
        // 防止畸形输入（`sign[]=x`）让 hash_equals() 收到非字符串参数。
        $sign = (string) ($params['sign'] ?? '');
        if ($sign === '' || $secret === '') {
            return false;
        }

        unset($params['sign'], $params['sign_type']);

        return hash_equals(self::sign($params, $secret), $sign);
    }

    /**
     * 签名基串：按键名升序排列，跳过空值与 `sign`/`sign_type`，
     * `key=原始值`（不做 URL 编码）用 `&` 拼接，末尾直接拼接密钥（不带
     * `&key=` 前缀），MD5，不转大写——与 {@see CodepayDriver} 同一形状。
     *
     * @param array<int|string, mixed> $params
     */
    private static function signContent(array $params): string
    {
        unset($params['sign'], $params['sign_type']);
        ksort($params);

        $pairs = [];
        foreach ($params as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $pairs[] = $key . '=' . $value;
        }

        return implode('&', $pairs);
    }
}
