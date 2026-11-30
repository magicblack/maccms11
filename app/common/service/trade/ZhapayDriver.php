<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

/**
 * 幻兮支付驱动（阶段 19「支付驱动对齐 v10」计划任务包 19B，v10 源码
 * `application/common/extend/pay/Zhapay.php`）。出站方式、子渠道选择均同
 * {@see CodepayDriver} 类文档。
 *
 * ** 起回调 `total_fee` 可缺省**：缺省时不比对金额（照 v10），带了才比对。以下是 19B 的原始说明。
 *
 * **`total_fee` 是 19B 的一处必要假设，非 v10 源码明文写出**：v10
 * `Zhapay.php::notify()` 完全没有校验任何金额字段（既不读 `total_fee`
 * 也不读其它字段），本包报告「v10 源码协议不完整之处」已列出这个真实
 * 缺口。但 `PaymentDriverInterface::verifyNotify()` 的返回契约要求
 * `amount` 必须来自"报文内经签名覆盖的字段"，不能凭空产生；`total_fee`
 * 是 v10 `submit()` 下单请求里使用的金额字段名，本驱动假设网关的异步
 * 回调会原样带回同名字段（第三方支付回调"原样回显下单请求字段"是这类
 * 协议的常见约定，但**没有 v10 源码或官方文档能验证这一具体字段名**）。
 * 上线前必须用真实商户号实测一次，核实回调报文里金额字段的真实名称
 * ——见本包报告「上线前真实商户检查清单」。
 *
 * **相对 v10 的一处硬化**：v10 `notify()` 同样没有校验任何业务状态
 * 字段，只要 `transaction_id`（网关流水号）非空 + 验签通过就视为成功。
 * 与 {@see CodepayDriver} 的 `pay_no` 同一形状——协议里没有独立于
 * "有没有流水号"之外的成功/失败状态字段，因此本驱动同样以
 * `transaction_id` 非空作为唯一的业务状态信号，不额外发明一个 v10
 * 源码和协议都不存在的状态字段。
 */
final class ZhapayDriver implements PaymentDriverInterface
{
    public function __construct(
        private readonly string $appId,
        private readonly string $secret,
        private readonly string $gatewayUrl,
        private readonly string $payType,
        private readonly string $settleMode,
    ) {
    }

    /**
     * 幻兮支付协议没有终端 IP 字段（见 v10 `Zhapay.php::submit()`），
     * `$clientIp` 只是为满足 `PaymentDriverInterface` 统一签名而接收，
     * 不参与本方法逻辑。
     *
     * @return array{pay_url: string}
     */
    public function createPayment(string $orderCode, int|float $amountYuan, string $notifyUrl, string $clientIp, ?string $payType = null, string $returnUrl = '', int $userId = 0): array
    {
        $params = [
            'mch_uid'      => $this->appId,
            'pay_type_id'  => $this->payTypeId($payType),
            'total_fee'    => (string) $amountYuan,
            'out_trade_no' => $orderCode,
            'notify_url'   => $notifyUrl,
            'return_url'   => $returnUrl !== '' ? $returnUrl : $notifyUrl,
            'debug'        => '1',
            'mepay_type'   => $this->settleMode,
            'return_type'  => '1',
            'param'        => '',
        ];
        $params['sign'] = self::sign($params, $this->secret);

        return ['pay_url' => $this->gatewayUrl . '?' . http_build_query($params)];
    }

    /**
     * `total_fee` 可缺省：缺省时 `amount=null`，调用方不比对金额；
     * 带了就必须是合法金额，由调用方与订单比对。
     *
     * @return array{order_code: string, amount: int|float|null}
     */
    public function verifyNotify(string $rawBody): array
    {
        parse_str($rawBody, $params);

        if (!isset($params['out_trade_no'], $params['transaction_id'], $params['sign'])
            || !is_string($params['out_trade_no']) || !is_string($params['transaction_id'])
        ) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        if ($params['transaction_id'] === '') {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        $amount = null;
        if (array_key_exists('total_fee', $params)) {
            $amount = is_string($params['total_fee']) ? YuanAmount::parse($params['total_fee']) : null;
            if ($amount === null) {
                throw new ApiException(ErrorCode::PaySignInvalid);
            }
        }

        if (!self::verify($params, $this->secret)) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        return ['order_code' => $params['out_trade_no'], 'amount' => $amount];
    }

    /**
     * v10 `Zhapay.php:11-14`：`!empty($param['paytype'])` 才用请求值，否则固定 `1`（微信）；`zhapay_pay_type` 只决定前台
     * 列出哪些可选项，不作缺省值。请求值非空时仍须在可选项内（{@see PayTypeSelector::resolve()}）。
     */
    private function payTypeId(?string $payType): string
    {
        if ($payType === null || $payType === '' || $payType === '0') {
            return '1';
        }

        return (string) PayTypeSelector::resolve($this->payType, $payType);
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

        unset($params['sign']);

        return hash_equals(self::sign($params, $secret), $sign);
    }

    /**
     * 签名基串：按键名升序排列，跳过空值与 `sign`，`key=原始值`
     * （不做 URL 编码）用 `&` 拼接，末尾直接拼接密钥（不带 `&key=`
     * 前缀），MD5，不转大写——与 v10 `Zhapay.php` 完全一致。
     *
     * @param array<int|string, mixed> $params
     */
    private static function signContent(array $params): string
    {
        unset($params['sign']);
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
