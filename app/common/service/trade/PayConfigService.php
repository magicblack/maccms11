<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\model\User;
use app\common\service\ConfigService;

/**
 * `GET /api/trade/pay-config`（THM-1 前台主题缺口）：充值弹层需要的公开支付配置。
 *
 * 字段语义照 v10 `application/api/controller/Payment.php::get_config()` 与
 * `payMethodsForConfig()`：
 *
 * - `min`/`scale`：v10 `pay.min`/`pay.scale`（v11 `config.pay.min`/`scale`）。
 * - `is_login`/`user_points`：v10 `checkLogin()` 的登录态与 `user_points`；游客为 `false`/`0`。
 * - `pay_types`：v10 `methods` 里 `enabled=1` 的通道（就绪判定 {@see PayChannelCatalog::isReady()}，
 *   对应 v10 `isPayChannelReady()`），并且驱动在 {@see PaymentDriverRegistry} 中已实现；按通道键升序。
 *   codepay/zhapay/jeepay 的子渠道对应 v10 `paytypes`，输出为 `sub_types:[{value,label,label_key}]`
 *   （v10 另有 `label_en`，v11 前台按站点语言取文案，不输出；`label_key` 是  的语言包键，没有时为空串）。
 * - `card`：v10 `card_config`（`pay.card.url` 非空即启用）。v11 配置键为 `config.pay.card_url`。
 * - `enabled`：`config.pay.enabled` 总开关；关闭时前台不展示充值、会员购买与
 *   内容解锁的支付入口。总开关不改变内容权限判定，已有积分仍可用于积分解锁。
 *
 * **响应只含展示信息**：不含任何密钥、商户号、应用 id、网关地址（`PayChannelCatalog` 同口径）。
 */
final class PayConfigService
{
    /** 前台展示名（THM-1 派单指定）。 */
    private const DISPLAY_NAMES = [
        PaymentDriverRegistry::ALIPAY  => '支付宝',
        PaymentDriverRegistry::WEIXIN  => '微信',
        PaymentDriverRegistry::CODEPAY => '码支付',
        PaymentDriverRegistry::EPAY    => '易支付',
        PaymentDriverRegistry::JEEPAY  => 'PGpay', // ：渠道键仍是 jeepay，展示名改成运营对接的 PGpay
        PaymentDriverRegistry::ZHAPAY  => '幻兮',
    ];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly PayChannelCatalog $catalog,
    ) {
    }

    /**
     * @return array{enabled: bool, is_login: bool, user_points: int, min: int|float, scale: int, pay_types: array<int, array<string, mixed>>, card: array{enabled: bool, url: string}}
     */
    public function get(?User $user): array
    {
        $cfg = $this->configService->get('pay');

        $payTypes = [];
        foreach ($this->catalog->methods($cfg) as $method) {
            $code = (string) $method['key'];
            if ($method['enabled'] !== 1 || !PaymentDriverRegistry::isImplemented($code)) {
                continue;
            }

            $row = ['code' => $code, 'name' => self::DISPLAY_NAMES[$code], 'icon' => ''];
            if (isset($method['paytypes'])) {
                $row['sub_types'] = array_map(
                    static fn (array $type): array => ['value' => (string) $type['value'], 'label' => (string) $type['label'], 'label_key' => (string) $type['label_key']],
                    $method['paytypes'],
                );
            }
            $payTypes[] = $row;
        }

        $cardUrl = trim((string) ($cfg['card_url'] ?? ''));

        return [
            'enabled'     => (bool) ($cfg['enabled'] ?? true),
            'is_login'    => $user !== null,
            'user_points' => $user !== null ? $user->points : 0,
            'min'         => YuanAmount::normalize(is_int($cfg['min']) || is_float($cfg['min']) || is_string($cfg['min']) ? $cfg['min'] : 0),
            'scale'       => (int) $cfg['scale'],
            'pay_types'   => $payTypes,
            'card'        => ['enabled' => $cardUrl !== '', 'url' => $cardUrl],
        ];
    }
}
