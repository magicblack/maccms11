<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\SafeHttpClient;
use SimpleXMLElement;
use think\facade\Log;

/**
 * 微信支付驱动（阶段 11「会员变现」计划任务包 11C 首版，阶段 19「支付
 * 驱动对齐 v10」计划任务包 19B 改为真实协议）。
 *
 * **11C 版本的问题**：`SafeHttpClient` 当时只支持不带请求体的 GET，
 * 于是把统一下单改成 GET+查询串、回调改成表单 `k=v` 而非官方 XML——
 * 微信支付 v2 `pay/unifiedorder` 实际上**只接受 POST + XML 请求体、
 * 只返回 XML**，对接真实网关必然失败，站长会以为"已接入微信支付"却
 * 收不到钱（阶段 19「v10 功能对齐总表」P0-3）。19B 用新增的
 * `SafeHttpClient::post()`（见其类文档）改回真实协议：POST XML 请求体，
 * 解析 XML 响应，回调同样收发 XML。
 *
 * 签名算法本身（微信支付经典 MD5 签名，`config.pay.weixin_api_key`）
 * 11C 版本已经写对，19B 未改动。
 *
 * **XML 解析安全**：`parseXml()` 在调用 `simplexml_load_string()` 之前
 * 显式拒绝任何包含 `<!DOCTYPE`/`<!ENTITY` 的报文（大小写不敏感）——
 * 双重防线：① 现代 libxml（≥2.9，PHP 8.3 内置版本）默认已不加载外部
 * 实体，`libxml_disable_entity_loader()` 这个显式开关函数本身在 PHP 8
 * 已被移除；② 但"默认不加载"不等于"报文里出现 DOCTYPE 完全无害"——
 * 内部实体展开仍可能被用来做"billion laughs"式的资源耗尽攻击，直接
 * 整体拒绝任何 DOCTYPE 声明比依赖 libxml 版本行为更简单、更可审计。
 * 额外传 `LIBXML_NONET` 禁止解析过程中的任何网络访问。
 */
final class WeixinDriver implements PaymentDriverInterface
{
    public function __construct(
        private readonly string $appId,
        private readonly string $mchId,
        private readonly string $apiKey,
        private readonly string $gatewayUrl,
        private readonly SafeHttpClient $http,
    ) {
    }

    /**
     * 微信支付协议没有子渠道选择概念（v10 `Weixin.php::submit()` 不接受
     * `paytype` 参数，本方法固定 `trade_type=NATIVE`），`$payType` 只是
     * 为满足 `PaymentDriverInterface` 统一签名而接收，不参与本方法逻辑
     * （阶段 19「支付驱动对齐 v10」计划任务包 19B 验收返工）。
     */
    public function createPayment(string $orderCode, int|float $amountYuan, string $notifyUrl, string $clientIp, ?string $payType = null, string $returnUrl = '', int $userId = 0): array
    {
        $params = [
            'appid'     => $this->appId,
            'mch_id'    => $this->mchId,
            'nonce_str' => bin2hex(random_bytes(16)),
            'body'      => '积分充值',
            'fee_type'  => 'CNY',
            // 统一下单接口要求的终端 IP：v10 `Weixin.php::submit()` 用
            // `mac_get_client_ip()` 填这个字段——确认是发起充值请求的
            // 会员客户端 IP，不是服务器自身 IP（阶段 19B 验收返工，
            // 与注册限流同一来源的解析结果，见 PaymentDriverInterface）。
            'spbill_create_ip' => $clientIp,
            'out_trade_no'     => $orderCode,
            'total_fee'        => (string) YuanAmount::toCents($amountYuan),
            'notify_url'       => $notifyUrl,
            'trade_type'       => 'NATIVE',
            'product_id'       => '1',
        ];
        $params['sign'] = self::sign($params, $this->apiKey);

        $response = $this->http->post($this->gatewayUrl, self::buildXml($params), ['Content-Type' => 'text/xml; charset=utf-8']);

        $decoded = self::parseXml($response->body, ErrorCode::PayGatewayError);

        if (($decoded['return_code'] ?? '') !== 'SUCCESS') {
            Log::record(sprintf(
                'WeixinDriver 统一下单通信层失败：order_code=%s return_code=%s return_msg=%s',
                $orderCode,
                (string) ($decoded['return_code'] ?? ''),
                (string) ($decoded['return_msg'] ?? ''),
            ), 'warning');

            throw new ApiException(ErrorCode::PayGatewayError);
        }

        if (($decoded['result_code'] ?? '') !== 'SUCCESS') {
            Log::record(sprintf(
                'WeixinDriver 统一下单业务层失败：order_code=%s err_code=%s err_code_des=%s',
                $orderCode,
                (string) ($decoded['err_code'] ?? ''),
                (string) ($decoded['err_code_des'] ?? ''),
            ), 'warning');

            throw new ApiException(ErrorCode::PayGatewayError);
        }

        $codeUrl = (string) ($decoded['code_url'] ?? '');
        if ($codeUrl === '') {
            throw new ApiException(ErrorCode::PayGatewayError);
        }

        return ['pay_url' => $codeUrl];
    }

    public function verifyNotify(string $rawBody): array
    {
        $params = self::parseXml($rawBody, ErrorCode::PaySignInvalid);

        if (!isset($params['out_trade_no'], $params['total_fee'], $params['sign'],
            $params['return_code'], $params['result_code'])
        ) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        // 微信金额单位为分，必须是纯数字；换算成元由 YuanAmount 完成（整元 int，带小数 float）。
        if (preg_match('/^\d+$/', $params['total_fee']) !== 1) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        if (!self::verify($params, $this->apiKey)) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        // 验签只证明报文来自微信、未被篡改，不代表交易成功——通信层
        // `return_code` 与业务层 `result_code` 必须同时为 `SUCCESS`，任一为
        // `FAIL` 都一律拒绝，不入账。
        if ($params['return_code'] !== 'SUCCESS' || $params['result_code'] !== 'SUCCESS') {
            throw new ApiException(ErrorCode::PayTradeNotSuccess);
        }

        return [
            'order_code' => $params['out_trade_no'],
            'amount'     => YuanAmount::fromCents((int) $params['total_fee']),
        ];
    }

    public function ackBody(): string
    {
        return '<xml><return_code><![CDATA[SUCCESS]]></return_code></xml>';
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function sign(array $params, string $apiKey): string
    {
        return strtoupper(md5(self::signContent($params) . '&key=' . $apiKey));
    }

    /**
     * @param array<string, string> $params
     */
    private static function verify(array $params, string $apiKey): bool
    {
        $sign = $params['sign'] ?? '';
        if ($sign === '' || $apiKey === '') {
            return false;
        }

        unset($params['sign']);

        return hash_equals(self::sign($params, $apiKey), strtoupper($sign));
    }

    /**
     * 微信签名基串：按键名升序排列，跳过空值与 `sign` 本身，
     * `key=原始值` 用 `&` 拼接（末尾另行拼 `&key=<apiKey>`）。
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

    /**
     * 微信支付 XML 请求体：`<xml><key><![CDATA[value]]></key>...</xml>`
     * ——非数字值套 CDATA，数字值不套，与 v10 `mac_array2xml()` 一致。
     * 键名只来自本类内部写死的协议字段（不接受任意外部输入作为键名），
     * 值全部经 CDATA 包裹，不需要对值做 XML 转义。
     *
     * @param array<string, string> $params
     */
    private static function buildXml(array $params): string
    {
        $body = '';
        foreach ($params as $key => $value) {
            $body .= is_numeric($value)
                ? sprintf('<%s>%s</%s>', $key, $value, $key)
                : sprintf('<%s><![CDATA[%s]]></%s>', $key, $value, $key);
        }

        return '<xml>' . $body . '</xml>';
    }

    /**
     * 微信支付 XML 响应/回调报文解析，见类文档「XML 解析安全」。报文
     * 里出现 DOCTYPE/ENTITY 声明、或整体不是合法 XML 时，一律拒绝
     * 解析并抛 `$onFailure`——调用方按各自场景传入对应的错误码
     * （`verifyNotify()` 场景下无法安全解析的报文按验签失败同等处理，
     * 不读取、不入账；`createPayment()` 场景下按下单失败处理）。
     *
     * @return array<string, string>
     *
     * @throws ApiException $onFailure
     */
    private static function parseXml(string $raw, ErrorCode $onFailure): array
    {
        if (preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $raw) === 1) {
            throw new ApiException($onFailure);
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($raw, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($xml === false) {
            throw new ApiException($onFailure);
        }

        $decoded = json_decode((string) json_encode($xml), true);
        if (!is_array($decoded)) {
            return [];
        }

        // 正常报文里每个字段都是叶子节点（标量）；如果攻击者构造了嵌套
        // 子标签（如 `<total_fee><a>1</a></total_fee>`），json_decode()
        // 后对应的值会是数组而不是标量——这里显式把非标量值收窄成空
        // 字符串（而不是让 `(string) $array` 触发 "Array to string
        // conversion" 警告），后续的格式校验（如 `total_fee` 必须是纯
        // 数字）会自然拒绝这种畸形报文。
        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = is_scalar($value) ? (string) $value : '';
        }

        return $result;
    }
}
