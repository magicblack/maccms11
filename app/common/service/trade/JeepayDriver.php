<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\SafeHttpClient;
use think\facade\Log;

/**
 * JeePay 驱动（阶段 19「支付驱动对齐 v10」计划任务包 19B，v10 源码
 * `application/common/extend/pay/Jeepay.php`）。四个聚合网关里唯一一个
 * "服务端调用网关 API 拿到响应"的（其余三个是浏览器跳转型，见
 * {@see CodepayDriver} 类文档），协议是标准 JSON POST，出站走
 * `SafeHttpClient::post()`。
 *
 * 签名算法（v10 `makeSign()`）：删除 `sign` 字段与值为 null/去空格后为
 * 空串的字段，按参数名**不区分大小写**（`uksort(..., 'strcasecmp')`，
 * 与其余五个驱动"区分大小写的 `ksort()`"不同，是四个聚合网关里唯一
 * 这样处理的）升序排列，`key=value` 用 `&` 拼接，末尾拼 `&key=<secret>`
 * （与微信经典签名同一形状，与 Codepay/Epay/Zhapay 的"直接拼接不带
 * `&key=`"不同），MD5 转大写。
 *
 * **网关地址无默认值**：JeePay 同样是自托管网关（开源支付网关系统），
 * 不存在唯一的官方域名，`config.pay.jeepay_gateway_url` 必须由站长
 * 按自己部署的实例填写。
 *
 * `clientIp` 使用调用方传入的 `$clientIp`（`PaymentDriverInterface::
 * createPayment()` 阶段 19B 验收返工新增，与注册限流同一来源的解析结果，
 * 见 {@see PaymentDriverInterface}）。子渠道（`wayCode`）选择同
 * {@see CodepayDriver}，但 v10 `Jeepay.php::submit()` 在匹配允许列表前
 * 会先 `strtoupper()` 请求值（wayCode 惯例全大写，如 `ALI_WAP`），本驱动
 * 照抄这个大小写处理——与 Codepay/Epay/Zhapay 的原样区分大小写匹配不同，
 * 是 v10 源码本身的差异，非本驱动新引入的不一致。
 *
 * **TLS 证书校验**：照 v10 `Jeepay.php:243-248` 的 `verify_ssl`，`config.pay.jeepay_verify_ssl=false` 时
 * `PaymentDriverRegistry::make()` 传进来的 `$http` 是 {@see SafeHttpClient::withoutTlsVerification()} 的副本（只关证书校验，
 * SSRF 防线不变），本类不感知这个开关。
 */
final class JeepayDriver implements PaymentDriverInterface
{
    /** JeePay 统一下单成功的 `code` 值。 */
    private const SUCCESS_CODE = 0;

    /** JeePay 回调 `state` 字段：2 表示支付成功。 */
    private const STATE_SUCCESS = 2;

    public function __construct(
        private readonly string $appId,
        private readonly string $mchNo,
        private readonly string $secret,
        private readonly string $gatewayUrl,
        private readonly string $wayCodes,
        private readonly SafeHttpClient $http,
    ) {
    }

    /**
     * @return array{pay_url: string}
     */
    public function createPayment(string $orderCode, int|float $amountYuan, string $notifyUrl, string $clientIp, ?string $payType = null, string $returnUrl = '', int $userId = 0): array
    {
        // v10 `submit()` 匹配允许列表前先 strtoupper() 请求值，见类文档。
        $wayCode = PayTypeSelector::resolve($this->wayCodes, $payType !== null ? strtoupper($payType) : null) ?? 'ALI_WAP';

        $data = [
            'version'    => '1.0',
            'signType'   => 'MD5',
            'reqTime'    => (string) (int) round(microtime(true) * 1000),
            'mchNo'      => $this->mchNo,
            'appId'      => $this->appId,
            'mchOrderNo' => $orderCode,
            'wayCode'    => $wayCode,
            // v10 `Jeepay.php:40-43`：不足 1 分按 1 分。
            'amount'   => max(1, YuanAmount::toCents($amountYuan)),
            'currency' => 'CNY',
            'clientIp' => $clientIp,
            // v10 `sprintf(lang('pay/jeepay/recharge'), user_id)` / `lang('pay/jeepay/recharge_body')`。
            'subject'      => (string) lang('web.pay_jeepay_subject', ['uid' => $userId]),
            'body'         => (string) lang('web.pay_jeepay_body'),
            'notifyUrl'    => $notifyUrl,
            'returnUrl'    => $returnUrl !== '' ? $returnUrl : $notifyUrl,
            'channelExtra' => (string) json_encode(['payDataType' => 'payurl']),
        ];
        $data['sign'] = self::sign($data, $this->secret);

        $url      = rtrim($this->gatewayUrl, '/') . '/api/pay/unifiedOrder';
        $response = $this->http->post($url, (string) json_encode($data, JSON_UNESCAPED_UNICODE), ['Content-Type' => 'application/json']);

        /** @var array<string, mixed> $result */
        $result = (array) json_decode($response->body, true);

        if ((int) ($result['code'] ?? -1) !== self::SUCCESS_CODE) {
            Log::record(sprintf(
                'JeepayDriver 统一下单失败：order_code=%s code=%s msg=%s',
                $orderCode,
                (string) ($result['code'] ?? ''),
                (string) ($result['msg'] ?? ''),
            ), 'warning');

            throw new ApiException(ErrorCode::PayGatewayError);
        }

        /** @var array<string, mixed> $payData */
        $payData = (array) ($result['data'] ?? []);
        $payUrl  = (string) ($payData['payData'] ?? '');
        if ($payUrl === '') {
            throw new ApiException(ErrorCode::PayGatewayError);
        }

        return ['pay_url' => $payUrl];
    }

    /**
     * @return array{order_code: string, amount: int|float}
     */
    public function verifyNotify(string $rawBody): array
    {
        parse_str($rawBody, $params);

        if (!isset($params['mchOrderNo'], $params['state'], $params['amount'], $params['sign'])
            || !is_string($params['mchOrderNo']) || !is_string($params['state'])
            || !is_string($params['amount'])
        ) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        // JeePay 金额单位为分，必须是纯数字；换算成元由 YuanAmount 完成（整元 int，带小数 float）。
        if (preg_match('/^\d+$/', $params['amount']) !== 1) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        if (!self::verify($params, $this->secret)) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        // 币种校验（v10 notify() 同样有这一步，非 CNY 视为不匹配）：
        // 折进业务状态判定——验签通过不代表这笔按预期币种成功入账。
        if (isset($params['currency']) && is_string($params['currency']) && $params['currency'] !== ''
                                       && strtoupper($params['currency'])                       !== 'CNY'
        ) {
            throw new ApiException(ErrorCode::PayTradeNotSuccess);
        }

        // `state=2` 才是支付成功，其它状态一律按业务状态失败拒绝，不入账。
        if ((int) $params['state'] !== self::STATE_SUCCESS) {
            throw new ApiException(ErrorCode::PayTradeNotSuccess);
        }

        return ['order_code' => $params['mchOrderNo'], 'amount' => YuanAmount::fromCents((int) $params['amount'])];
    }

    public function ackBody(): string
    {
        return 'SUCCESS';
    }

    /**
     * JeePay 签名算法（v10 `makeSign()`）：删除 `sign` 字段与值为
     * null/去空格后为空串的字段，按参数名不区分大小写升序排列，
     * `key=value` 用 `&` 拼接，末尾拼 `&key=<secret>`，MD5 转大写。
     *
     * @param array<int|string, mixed> $params
     */
    private static function sign(array $params, string $secret): string
    {
        unset($params['sign']);

        $filtered = [];
        foreach ($params as $key => $value) {
            if ($value === null || trim((string) $value) === '') {
                continue;
            }
            $filtered[$key] = $value;
        }

        // 显式 (string) 转换两侧键名：`parse_str()` 对纯数字键名的查询
        // 串字段（理论上的畸形输入，JeePay 协议字段名从不是纯数字）会
        // 把数组键自动转成 int，`strcasecmp()` 只接受 string 参数，
        // 直接传函数名字符串给 phpstan 推断不出这层隐式转换总是安全的。
        uksort($filtered, static fn (int|string $a, int|string $b): int => strcasecmp((string) $a, (string) $b));

        $pairs = [];
        foreach ($filtered as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }

        return strtoupper(md5(implode('&', $pairs) . '&key=' . $secret));
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function verify(array $params, string $secret): bool
    {
        // 见 CodepayDriver::verify() 同一处注释：显式 (string) 转换
        // 防止畸形输入（`sign[]=x`）让 hash_equals()/strtoupper() 收到
        // 非字符串参数。
        $sign = (string) ($params['sign'] ?? '');
        if ($sign === '' || $secret === '') {
            return false;
        }

        unset($params['sign']);

        return hash_equals(self::sign($params, $secret), strtoupper($sign));
    }
}
