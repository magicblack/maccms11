<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\SafeHttpClient;

/**
 * 支付驱动显式注册表（阶段 11「会员变现」计划任务包 11C 首版，阶段 19
 * 「支付驱动对齐 v10」计划任务包 19B 补齐四个聚合网关；同阶段 10/16
 * 驱动注册表裁定：驱动必须显式登记，不允许用配置值拼类名做动态实例化）。
 *
 * 六个网关全部实现：`alipay`（`config.pay.alipay_mode` 二选一）、
 * `weixin`、`codepay`/`epay`/`jeepay`/`zhapay`（v10 遗留的第三方聚合
 * 支付，19B 补齐，协议要点见各自驱动类文档）。
 */
final class PaymentDriverRegistry
{
    public const ALIPAY  = 'alipay';
    public const WEIXIN  = 'weixin';
    public const CODEPAY = 'codepay';
    public const EPAY    = 'epay';
    public const JEEPAY  = 'jeepay';
    public const ZHAPAY  = 'zhapay';

    /** @var array<int, string> */
    private const IMPLEMENTED = [
        self::ALIPAY,
        self::WEIXIN,
        self::CODEPAY,
        self::EPAY,
        self::JEEPAY,
        self::ZHAPAY,
    ];

    private function __construct()
    {
    }

    public static function isImplemented(string $driver): bool
    {
        return in_array($driver, self::IMPLEMENTED, true);
    }

    /**
     * @throws ApiException pay_driver_not_supported
     */
    public static function assertImplemented(string $driver): void
    {
        if (!self::isImplemented($driver)) {
            throw new ApiException(ErrorCode::PayDriverNotSupported);
        }
    }

    /**
     * @param array<string, mixed> $payConfig `ConfigService::get('pay')` 的完整返回值
     *
     * @throws ApiException pay_driver_not_supported
     */
    public static function make(string $driver, array $payConfig, SafeHttpClient $http): PaymentDriverInterface
    {
        return match ($driver) {
            self::ALIPAY => new AlipayDriver(
                (string) $payConfig['alipay_mode'],
                (string) $payConfig['alipay_app_id'],
                (string) $payConfig['alipay_private_key'],
                (string) $payConfig['alipay_public_key'],
                (string) $payConfig['alipay_gateway_url'],
                (string) $payConfig['alipay_mapi_account'],
                (string) $payConfig['alipay_mapi_key'],
                $http,
            ),
            self::WEIXIN => new WeixinDriver(
                (string) $payConfig['weixin_app_id'],
                (string) $payConfig['weixin_mch_id'],
                (string) $payConfig['weixin_api_key'],
                (string) $payConfig['weixin_gateway_url'],
                $http,
            ),
            self::CODEPAY => new CodepayDriver(
                (string) $payConfig['codepay_app_id'],
                (string) $payConfig['codepay_secret'],
                (string) $payConfig['codepay_gateway_url'],
                (string) $payConfig['codepay_pay_type'],
                (string) $payConfig['codepay_act'],
            ),
            self::EPAY => new EpayDriver(
                (string) $payConfig['epay_app_id'],
                (string) $payConfig['epay_secret'],
                (string) $payConfig['epay_gateway_url'],
                (string) $payConfig['epay_pay_type'],
            ),
            self::JEEPAY => new JeepayDriver(
                (string) $payConfig['jeepay_app_id'],
                (string) $payConfig['jeepay_mch_no'],
                (string) $payConfig['jeepay_secret'],
                (string) $payConfig['jeepay_gateway_url'],
                (string) $payConfig['jeepay_way_codes'],
                // ：照 v10 `Jeepay.php:243-248`，只有显式关闭时才不校验证书（缺键按出厂 true）。
                ($payConfig['jeepay_verify_ssl'] ?? true) === false ? $http->withoutTlsVerification() : $http,
            ),
            self::ZHAPAY => new ZhapayDriver(
                (string) $payConfig['zhapay_app_id'],
                (string) $payConfig['zhapay_secret'],
                (string) $payConfig['zhapay_gateway_url'],
                (string) $payConfig['zhapay_pay_type'],
                (string) $payConfig['zhapay_settle_mode'],
            ),
            default => throw new ApiException(ErrorCode::PayDriverNotSupported),
        };
    }
}
