<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\SafeHttpClient;
use think\facade\Log;

/**
 * 支付宝驱动（阶段 11「会员变现」计划任务包 11C 首版，阶段 19「支付驱动
 * 对齐 v10」计划任务包 19B 改为双模式）。
 *
 * **两种模式并存，由 `config.pay.alipay_mode` 选择**（默认 `openapi`，
 * 保持 11C 交付时的既有行为不变）：
 *
 * - `openapi`：开放平台当面付 `alipay.trade.precreate`，RSA2
 *   （`SHA256withRSA`）签名，`alipay_private_key`/`alipay_public_key`。
 *   19B 在原有基础上修了两处：① `total_amount` 此前只按整数元传
 *   （如 `10`），改为「元，两位小数」（`10.00`，符合开放平台
 *   `total_amount` 字段的文档格式）；② 补上同步响应验签——此前只把
 *   `qr_code` 从 JSON 里挖出来就直接用，完全没有验证这段 JSON 真的来自
 *   支付宝、未被中间人篡改。
 * - `mapi`：v10 `application/common/extend/pay/Alipay.php` 的即时到账
 *   `create_direct_pay_by_user`（"mapi"，即时到账收银台），MD5 签名，
 *   `alipay_app_id`（此模式下含义是 mapi 的数字合作者身份 `partner`，
 *   与 openapi 模式的开放平台 APPID 复用同一个配置项，见
 *   `ConfigService` 里 `alipay_mode` 字段的注释）、`alipay_mapi_account`
 *   （收款支付宝账号，v10 `account`）、`alipay_mapi_key`（MD5 签名密钥，
 *   v10 `appkey`）。
 *
 * **`pay_url` 的形态在两种模式下是同一种东西**：都是一个跳转 URL
 * （查询串里带齐全部签名参数），前端拿到后整体 `location.href =
 * pay_url` 即可——v10 mapi 模式原本用的是"服务端渲染一个自动提交的
 * HTML 表单"，本驱动改为直接拼好 GET 查询串交给网关（`create_direct_
 * pay_by_user` 同时支持 GET 查询串与 POST 表单两种提交方式，是同一个
 * 服务的两种等价调用形状，protocol 本身没有强制要求 POST）——这样
 * `PaymentDriverInterface::createPayment()` 的返回契约 `{pay_url:
 * string}` 在两种模式下完全一致，不需要为 mapi 模式单独开一个"HTML
 * 表单字符串"的返回形状（该取舍见 `docs/contracts/api-trade.md`）。
 *
 * @see WeixinDriver 微信支付驱动，协议形状不同但类文档结构相同
 */
final class AlipayDriver implements PaymentDriverInterface
{
    public const MODE_OPENAPI = 'openapi';
    public const MODE_MAPI    = 'mapi';

    /** 支付宝开放平台当面付下单成功的 `code` 值。 */
    private const OPENAPI_SUCCESS_CODE = '10000';

    public function __construct(
        private readonly string $mode,
        private readonly string $appId,
        private readonly string $privateKey,
        private readonly string $publicKey,
        private readonly string $gatewayUrl,
        private readonly string $mapiAccount,
        private readonly string $mapiKey,
        private readonly SafeHttpClient $http,
    ) {
    }

    /**
     * 支付宝两种模式协议里都没有终端 IP、子渠道字段（v10 `Alipay.php`
     * 不接受 `paytype`，也不填终端 IP），`$clientIp`/`$payType` 只是为
     * 满足 `PaymentDriverInterface` 统一签名而接收，不参与本方法逻辑
     * （阶段 19「支付驱动对齐 v10」计划任务包 19B 验收返工）。
     *
     * @return array{pay_url: string}
     */
    public function createPayment(string $orderCode, int|float $amountYuan, string $notifyUrl, string $clientIp, ?string $payType = null, string $returnUrl = '', int $userId = 0): array
    {
        return $this->mode === self::MODE_MAPI
            ? $this->createMapiPayment($orderCode, $amountYuan, $notifyUrl, $returnUrl !== '' ? $returnUrl : $notifyUrl)
            : $this->createOpenapiPayment($orderCode, $amountYuan, $notifyUrl);
    }

    /**
     * @return array{order_code: string, amount: int|float}
     */
    public function verifyNotify(string $rawBody): array
    {
        return $this->mode === self::MODE_MAPI
            ? $this->verifyMapiNotify($rawBody)
            : $this->verifyOpenapiNotify($rawBody);
    }

    public function ackBody(): string
    {
        // 两种模式的回调应答文案一致：支付宝要求收到后原样返回纯文本
        // `success`（mapi 模式 v10 源码里另有 `success2`/`fail`/`fail2`
        // 几种变体，那是把"验签通过但订单已支付/找不到订单"等本类
        // 职责之外的业务分支也编码进了应答字符串——本类只在
        // `verifyNotify()` 真正通过之后才会被调用 `ackBody()`，因此只需
        // 这一种取值，其余分支由调用方 `OrderService` 直接抛异常处理，
        // 不落到这里）。
        return 'success';
    }

    // ------------------------------------------------------------------
    // openapi 模式（RSA2，当面付 alipay.trade.precreate）
    // ------------------------------------------------------------------

    /**
     * @return array{pay_url: string}
     */
    private function createOpenapiPayment(string $orderCode, int|float $amountYuan, string $notifyUrl): array
    {
        $bizContent = json_encode([
            'out_trade_no' => $orderCode,
            'total_amount' => sprintf('%.2f', $amountYuan),
            'subject'      => '积分充值',
        ], JSON_UNESCAPED_UNICODE);

        $params = [
            'app_id'      => $this->appId,
            'method'      => 'alipay.trade.precreate',
            'format'      => 'JSON',
            'charset'     => 'utf-8',
            'sign_type'   => 'RSA2',
            'timestamp'   => date('Y-m-d H:i:s'),
            'version'     => '1.0',
            'notify_url'  => $notifyUrl,
            'biz_content' => (string) $bizContent,
        ];
        $params['sign'] = self::rsaSign($params, $this->privateKey);

        $response = $this->http->get($this->gatewayUrl . '?' . http_build_query($params));

        $inner = self::verifiedOpenapiResponse($response->body, 'alipay_trade_precreate_response', $this->publicKey, $orderCode);

        if ((string) ($inner['code'] ?? '') !== self::OPENAPI_SUCCESS_CODE) {
            Log::record(sprintf(
                'AlipayDriver(openapi) 下单失败：order_code=%s code=%s sub_code=%s',
                $orderCode,
                (string) ($inner['code'] ?? ''),
                (string) ($inner['sub_code'] ?? ''),
            ), 'warning');

            throw new ApiException(ErrorCode::PayGatewayError);
        }

        $qrCode = (string) ($inner['qr_code'] ?? '');
        if ($qrCode === '') {
            throw new ApiException(ErrorCode::PayGatewayError);
        }

        return ['pay_url' => $qrCode];
    }

    /**
     * @return array{order_code: string, amount: int|float}
     */
    private function verifyOpenapiNotify(string $rawBody): array
    {
        parse_str($rawBody, $params);

        if (!isset($params['out_trade_no'], $params['total_amount'], $params['sign'], $params['trade_status'])
            || !is_string($params['out_trade_no']) || !is_string($params['total_amount'])
            || !is_string($params['trade_status'])
        ) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        $amount = YuanAmount::parse((string) $params['total_amount']);
        if ($amount === null) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        if (!self::rsaVerify($params, $this->publicKey)) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        // 验签只证明报文来自支付宝、未被篡改，不代表交易成功——`trade_status`
        // 非成功值（如 `TRADE_CLOSED`/`WAIT_BUYER_PAY`）一律拒绝，不入账。
        if (!in_array($params['trade_status'], ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)) {
            throw new ApiException(ErrorCode::PayTradeNotSuccess);
        }

        return ['order_code' => (string) $params['out_trade_no'], 'amount' => $amount];
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function rsaSign(array $params, string $privateKeyPem): string
    {
        $content = self::signContent($params);

        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        openssl_sign($content, $signature, $key, OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function rsaVerify(array $params, string $publicKeyPem): bool
    {
        $sign = (string) ($params['sign'] ?? '');
        if ($sign === '' || $publicKeyPem === '') {
            return false;
        }

        unset($params['sign'], $params['sign_type']);
        $content = self::signContent($params);

        $key = openssl_pkey_get_public($publicKeyPem);
        if ($key === false) {
            return false;
        }

        return openssl_verify($content, (string) base64_decode($sign, true), $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * 支付宝开放平台**同步响应**验签（19B 新增，此前完全没有做）：签名
     * 覆盖的不是重新序列化后的数组，而是原始响应体里
     * `"<responseKey>":{...}` 这一段**逐字节原样的子串**——支付宝服务端
     * 计算签名时用的就是它实际吐出来的那段 JSON 文本，任何重新
     * `json_encode()` 都可能因为键顺序/转义方式不同而产出字节不同的
     * 字符串，导致验签总是失败（或者更危险：如果验签实现偷懒到只比较
     * "反序列化后的数组值"而不是"原始字节"，会验不出"网关响应被中间人
     * 篡改但恰好保持数组语义等价"这类攻击）。因此这里用手写的括号计数
     * 从原始字符串里精确切出这段子串，不经过任何反序列化再序列化。
     *
     * @return array<string, mixed> 验签通过后的内层业务响应（已反序列化，
     *                               仅供读取字段用，不再用于验签）
     *
     * @throws ApiException pay_gateway_error 响应格式不可解析/验签失败
     */
    private static function verifiedOpenapiResponse(string $rawBody, string $responseKey, string $publicKeyPem, string $orderCode): array
    {
        $substring = self::extractJsonObjectSubstring($rawBody, $responseKey);
        if ($substring === null) {
            Log::record(sprintf('AlipayDriver(openapi) 同步响应缺少 %s 字段：order_code=%s', $responseKey, $orderCode), 'warning');

            throw new ApiException(ErrorCode::PayGatewayError);
        }

        /** @var array<string, mixed> $decoded */
        $decoded = (array) json_decode($rawBody, true);
        $sign    = (string) ($decoded['sign'] ?? '');

        if ($sign === '' || $publicKeyPem === '') {
            Log::record(sprintf('AlipayDriver(openapi) 同步响应缺少签名或未配置验签公钥：order_code=%s', $orderCode), 'warning');

            throw new ApiException(ErrorCode::PayGatewayError);
        }

        $key = openssl_pkey_get_public($publicKeyPem);
        if ($key === false) {
            throw new ApiException(ErrorCode::PayGatewayError);
        }

        $signatureBytes = base64_decode($sign, true);
        if ($signatureBytes === false || openssl_verify($substring, $signatureBytes, $key, OPENSSL_ALGO_SHA256) !== 1) {
            Log::record(sprintf('AlipayDriver(openapi) 同步响应验签失败：order_code=%s', $orderCode), 'warning');

            throw new ApiException(ErrorCode::PayGatewayError);
        }

        /** @var array<string, mixed> $inner */
        $inner = (array) json_decode($substring, true);

        return $inner;
    }

    /**
     * 从原始 JSON 文本里精确切出 `"<key>":{...}` 这一段（含首尾花括号），
     * 用括号计数处理任意嵌套深度，字符串内的花括号（含转义引号）不计数。
     * 找不到该键、或该键的值不是以 `{` 开头的对象时返回 `null`。
     */
    private static function extractJsonObjectSubstring(string $raw, string $key): ?string
    {
        $needle = '"' . $key . '":';
        $pos    = strpos($raw, $needle);
        if ($pos === false) {
            return null;
        }

        $start = $pos + strlen($needle);
        $len   = strlen($raw);
        while ($start < $len && ($raw[$start] === ' ' || $raw[$start] === "\t" || $raw[$start] === "\n" || $raw[$start] === "\r")) {
            $start++;
        }

        if (!isset($raw[$start]) || $raw[$start] !== '{') {
            return null;
        }

        $depth    = 0;
        $inString = false;
        $escaped  = false;

        for ($i = $start; $i < $len; $i++) {
            $ch = $raw[$i];

            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($ch === '"') {
                $inString = true;

                continue;
            }

            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($raw, $start, $i - $start + 1);
                }
            }
        }

        return null;
    }

    /**
     * 支付宝签名基串：按键名升序排列，跳过空值与 `sign` 本身，
     * `key=原始值`（不做 URL 编码）用 `&` 拼接。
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

    // ------------------------------------------------------------------
    // mapi 模式（MD5，即时到账 create_direct_pay_by_user，v10 照搬）
    // ------------------------------------------------------------------

    /**
     * @return array{pay_url: string}
     */
    private function createMapiPayment(string $orderCode, int|float $amountYuan, string $notifyUrl, string $returnUrl): array
    {
        $params = [
            'service'        => 'create_direct_pay_by_user',
            'payment_type'   => '1',
            'quantity'       => '1',
            '_input_charset' => 'utf-8',
            'partner'        => $this->appId,
            'seller_email'   => $this->mapiAccount,
            'out_trade_no'   => $orderCode,
            'notify_url'     => $notifyUrl,
            'return_url'     => $returnUrl,
            'subject'        => '积分充值',
            'total_fee'      => sprintf('%.2f', $amountYuan),
        ];
        $params['sign']      = self::mapiSign($params, $this->mapiKey);
        $params['sign_type'] = 'MD5';

        return ['pay_url' => $this->gatewayUrl . '?' . http_build_query($params)];
    }

    /**
     * @return array{order_code: string, amount: int|float}
     */
    private function verifyMapiNotify(string $rawBody): array
    {
        parse_str($rawBody, $params);

        if (!isset($params['out_trade_no'], $params['total_fee'], $params['sign'], $params['trade_status'])
            || !is_string($params['out_trade_no']) || !is_string($params['total_fee'])
            || !is_string($params['trade_status'])
        ) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        $amount = YuanAmount::parse((string) $params['total_fee']);
        if ($amount === null) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        if (!self::mapiVerify($params, $this->mapiKey)) {
            throw new ApiException(ErrorCode::PaySignInvalid);
        }

        // v10 `Alipay.php::notify()` 只判定 `TRADE_SUCCESS`（不像开放
        // 平台当面付那样额外接受 `TRADE_FINISHED`）——mapi 即时到账协议
        // 里没有 `TRADE_FINISHED` 这个终态，照抄 v10 原样只认一个值。
        if ($params['trade_status'] !== 'TRADE_SUCCESS') {
            throw new ApiException(ErrorCode::PayTradeNotSuccess);
        }

        return ['order_code' => (string) $params['out_trade_no'], 'amount' => $amount];
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function mapiSign(array $params, string $key): string
    {
        return md5(self::mapiSignContent($params) . $key);
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private static function mapiVerify(array $params, string $key): bool
    {
        $sign = (string) ($params['sign'] ?? '');
        if ($sign === '' || $key === '') {
            return false;
        }

        unset($params['sign'], $params['sign_type']);

        return hash_equals(self::mapiSign($params, $key), $sign);
    }

    /**
     * mapi 签名基串，与 v10 `buildRequestMysign()`/`createLinkstring()`
     * 完全一致：按键名升序排列，跳过空值与 `sign`/`sign_type`，
     * `key=原始值`（不做 URL 编码）用 `&` 拼接，末尾直接拼接密钥（不带
     * `&key=` 前缀，这一点与微信经典签名不同，与 openapi 的 RSA 签名
     * 基串也不同——三者形状相近但不可混用）。
     *
     * @param array<int|string, mixed> $params
     */
    private static function mapiSignContent(array $params): string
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
