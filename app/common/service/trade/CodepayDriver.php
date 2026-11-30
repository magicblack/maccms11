<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

/**
 * 码支付驱动（阶段 19「支付驱动对齐 v10」计划任务包 19B，v10 源码
 * `application/common/extend/pay/Codepay.php`）。
 *
 * **协议形状**：与支付宝/微信不同，码支付（以及 Epay/Zhapay，
 * 但不含 JeePay）的下单不是"服务端调用网关 API 拿到响应"，而是
 * "服务端把签名后的参数拼进一个跳转 URL，交给会员浏览器直接跳转过去，
 * 会员在网关自己的收银台页面完成支付"——`createPayment()` 因此**不经
 * `SafeHttpClient` 发起任何出站请求**，只是本地拼接、签名一个 URL。
 * 真正的支付结果通过网关异步 POST 回调 `verifyNotify()` 得知。
 *
 * 签名算法（v10 `submit()`/`notify()` 完全一致的写法，`buildRequestPara()`
 * 一类的支付宝签名基串同源但独立实现，不能混用）：参数按键名升序排列，
 * 跳过空值与 `sign` 本身，`key=原始值`（不做 URL 编码）用 `&` 拼接，
 * 末尾**直接拼接**密钥（不带 `&key=` 前缀，与微信经典签名不同）,MD5，
 * **不转大写**（与支付宝 mapi/微信经典签名的大小写处理也不同，三者
 * 形状相近但互不可替换）。
 *
 * **子渠道选择**（阶段 19「支付驱动对齐 v10」计划任务包 19B 验收返工）：
 * v10 `submit()` 接受请求方传入的 `paytype`（1=支付宝 2=QQ钱包 3=微信）
 * 选择本次下单用哪个子渠道；`createPayment()` 的 `$payType` 参数即为
 * 此值，校验/默认取第一项的逻辑见 {@see PayTypeSelector::resolve()}，
 * 允许列表来自 `config.pay.codepay_pay_type`（逗号分隔）。
 */
final class CodepayDriver implements PaymentDriverInterface
{
    public function __construct(
        private readonly string $appId,
        private readonly string $secret,
        private readonly string $gatewayUrl,
        private readonly string $payType,
        private readonly string $act,
    ) {
    }

    /**
     * 码支付协议没有终端 IP 字段（见 v10 `Codepay.php::submit()`），
     * `$clientIp` 只是为满足 `PaymentDriverInterface` 统一签名而接收，
     * 不参与本方法逻辑。
     *
     * @return array{pay_url: string}
     */
    public function createPayment(string $orderCode, int|float $amountYuan, string $notifyUrl, string $clientIp, ?string $payType = null, string $returnUrl = '', int $userId = 0): array
    {
        $params = [
            'id'         => $this->appId,
            'type'       => PayTypeSelector::resolve($this->payType, $payType) ?? '1',
            'price'      => sprintf('%.2f', $amountYuan),
            'pay_id'     => $orderCode,
            'notify_url' => $notifyUrl,
            'return_url' => $returnUrl !== '' ? $returnUrl : $notifyUrl,
            'debug'      => '1',
            'ac'         => $this->act,
            'param'      => '',
        ];
        $params['sign'] = self::sign($params, $this->secret);

        return ['pay_url' => $this->gatewayUrl . '?' . http_build_query($params)];
    }

    /**
     * @return array{order_code: string, amount: int|float}
     */
    public function verifyNotify(string $rawBody): array
    {
        parse_str($rawBody, $params);

        if (!isset($params['pay_id'], $params['pay_no'], $params['money'], $params['sign'])
            || !is_string($params['pay_id']) || !is_string($params['pay_no'])
            || !is_string($params['money'])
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

        // 码支付协议没有独立的"业务状态"字段——`pay_no`（网关流水号）
        // 非空本身就是"这笔已支付成功"的唯一信号（v10 `notify()`：
        // `if (!$param['pay_no'] || ...) 视为失败`）。`isset()` 只保证
        // 键存在，不保证非空字符串（`pay_no=` 这种空值同样 `isset`
        // 为真），因此这里必须单独判一次非空。
        if ($params['pay_no'] === '') {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        return ['order_code' => $params['pay_id'], 'amount' => $amount];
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
        // parse_str() 对形如 `sign[]=x` 的畸形输入会把 `sign` 解析成
        // 数组而不是字符串——显式 (string) 转换后最坏情况是产出字面量
        // 字符串 "Array"（PHP 层面只是警告，不是致命错误），必然验签
        // 失败，不会让 hash_equals() 收到非字符串参数抛 TypeError（同
        // AlipayDriver/WeixinDriver 既有写法）。
        $sign = (string) ($params['sign'] ?? '');
        if ($sign === '' || $secret === '') {
            return false;
        }

        unset($params['sign']);

        return hash_equals(self::sign($params, $secret), $sign);
    }

    /**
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
