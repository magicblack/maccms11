<?php

declare(strict_types=1);

namespace app\common\service\trade;

/**
 * 支付通道「是否已配齐」判定与可用支付方式列表（阶段 19L 批次七 G3，v10
 * `Payment::isPayChannelReady()`/`payMethodsForConfig()` 的 v11 落点）。
 *
 * v10 判定的是「后台必填项是否都填了」，字段名按 v10 `config.pay.<渠道>.*`；v11 的
 * 同名概念在 `config.pay` scope 的扁平键里：
 *
 * | 渠道 | v10 必填 | v11 必填 |
 * |---|---|---|
 * | alipay | appid + account | `alipay_mode=mapi`：`alipay_app_id` + `alipay_mapi_account` + `alipay_mapi_key`；`openapi`：`alipay_app_id` + `alipay_private_key` + `alipay_public_key` |
 * | weixin | appid + mchid + appkey | `weixin_app_id` + `weixin_mch_id` + `weixin_api_key` |
 * | epay | api_url + appid + appkey | `epay_gateway_url` + `epay_app_id` + `epay_secret` |
 * | codepay / zhapay | appid + appkey | `*_app_id` + `*_secret` |
 * | jeepay | api_url + mch_no + appid + appkey | `jeepay_gateway_url` + `jeepay_mch_no` + `jeepay_app_id` + `jeepay_secret` |
 *
 * 本类只输出「渠道键 / 显示名 / 是否可用 / 子渠道」，**任何密钥、商户号、应用 id、网关地址都不会
 * 出现在返回值里**。
 */
final class PayChannelCatalog
{
    /** v10 `extend/pay/*.php` 各类的 `$name`。 */
    private const NAMES = [
        PaymentDriverRegistry::ALIPAY  => '支付宝',
        PaymentDriverRegistry::CODEPAY => '码支付',
        PaymentDriverRegistry::EPAY    => '易支付',
        // ：渠道键仍是 jeepay（协议是 JeePay），运营对接的是 PGpay，展示名改成 PGpay
        PaymentDriverRegistry::JEEPAY => 'PGpay',
        PaymentDriverRegistry::WEIXIN => '微信支付',
        PaymentDriverRegistry::ZHAPAY => '幻兮支付',
    ];

    /** 子渠道值 => [中文, 英文]（v10 原表） */
    private const PAY_TYPE_LABELS = [
        PaymentDriverRegistry::CODEPAY => ['1' => ['支付宝', 'Alipay'], '2' => ['QQ钱包', 'QQ Wallet'], '3' => ['微信', 'WeChat']],
        PaymentDriverRegistry::ZHAPAY  => ['1' => ['微信', 'WeChat'], '2' => ['支付宝', 'Alipay']],
        PaymentDriverRegistry::JEEPAY  => [
            'ALI_WAP'    => ['支付宝H5', 'Alipay H5'],
            'ALI_QR'     => ['支付宝扫码', 'Alipay QR'],
            'WX_H5'      => ['微信H5', 'WeChat H5'],
            'WX_NATIVE'  => ['微信扫码', 'WeChat Native'],
            'USDT_TRC20' => ['USDT-TRC20', 'USDT-TRC20'],
        ],
    ];

    /** @var array<string, string> 提供子渠道的驱动 => 允许列表所在的 `config.pay` 键 */
    private const PAY_TYPE_KEYS = [
        PaymentDriverRegistry::CODEPAY => 'codepay_pay_type',
        PaymentDriverRegistry::ZHAPAY  => 'zhapay_pay_type',
        PaymentDriverRegistry::JEEPAY  => 'jeepay_way_codes',
    ];

    /**
     * @param array<string, mixed> $cfg `ConfigService::get('pay')` 的完整返回值
     */
    public function isReady(string $driver, array $cfg): bool
    {
        $t = static fn (string $key): bool => trim((string) ($cfg[$key] ?? '')) !== '';

        return match ($driver) {
            PaymentDriverRegistry::ALIPAY => (string) ($cfg['alipay_mode'] ?? 'openapi') === 'mapi'
                ? $t('alipay_app_id')                                  && $t('alipay_mapi_account') && $t('alipay_mapi_key')
                : $t('alipay_app_id')                                  && $t('alipay_private_key') && $t('alipay_public_key'),
            PaymentDriverRegistry::WEIXIN  => $t('weixin_app_id')      && $t('weixin_mch_id') && $t('weixin_api_key'),
            PaymentDriverRegistry::EPAY    => $t('epay_gateway_url')   && $t('epay_app_id') && $t('epay_secret'),
            PaymentDriverRegistry::CODEPAY => $t('codepay_app_id')     && $t('codepay_secret'),
            PaymentDriverRegistry::ZHAPAY  => $t('zhapay_app_id')      && $t('zhapay_secret'),
            PaymentDriverRegistry::JEEPAY  => $t('jeepay_gateway_url') && $t('jeepay_mch_no') && $t('jeepay_app_id') && $t('jeepay_secret'),
            default                        => false,
        };
    }

    /**
     * v10 `Payment::gopay()` 的通道判定：只看该通道 `appid` 是否为空（`empty($pay_config[$payment]['appid'])`），
     * 加上 v11 驱动已实现。**不是** {@see self::isReady()}（那是 `notify()` 的「必填项配齐」判定）。
     * 用户自选通道下单（原生 `POST /api/trade/orders` 的 `payment`）与旧入口 `gopay` 共用这一处。
     *
     * @param array<string, mixed> $cfg `ConfigService::get('pay')` 的完整返回值
     */
    public function isOpenForPayment(string $payment, array $cfg): bool
    {
        return PaymentDriverRegistry::isImplemented($payment) && !empty($cfg[$payment . '_app_id']);
    }

    /**
     * v10 `payMethodsForConfig()`：全部渠道按键升序，`enabled` 表示是否配齐；codepay / zhapay /
     * jeepay 另附 `paytypes`（子渠道值与中英文标签）。
     *
     * 标签取值顺序：允许列表里 `编号=名称` 的名称（中英文都用它，站长填的就是要显示的字）→
     * 内置的 v10 对照表 {@see self::PAY_TYPE_LABELS} → 编号本身。
     *
     * ：写成 `编号=语言包key` 时另给 `label_key`，前台按当前语言查语言包显示；这时 `label`/`label_en` 走上面顺序的
     * 后两级（内置名称或编号），作为 key 查不到时的回落文案，永远不空、也不是 key 本身。
     *
     * @param array<string, mixed> $cfg
     *
     * @return array<int, array<string, mixed>>
     */
    public function methods(array $cfg): array
    {
        $keys = array_keys(self::NAMES);
        sort($keys);

        $methods = [];
        foreach ($keys as $key) {
            $row = ['key' => $key, 'name' => self::NAMES[$key], 'enabled' => $this->isReady($key, $cfg) ? 1 : 0];

            if (isset(self::PAY_TYPE_KEYS[$key])) {
                $pts = [];
                foreach (PayTypeSelector::entries((string) ($cfg[self::PAY_TYPE_KEYS[$key]] ?? '')) as $entry) {
                    $value = $entry['code'];
                    $label = $entry['label'] !== ''
                        ? [$entry['label'], $entry['label']]
                        : (self::PAY_TYPE_LABELS[$key][$value] ?? [$value, $value]);
                    $pts[] = ['value' => $value, 'label' => $label[0], 'label_en' => $label[1], 'label_key' => $entry['label_key']];
                }
                $row['paytypes'] = $pts;
            }

            $methods[] = $row;
        }

        return $methods;
    }
}
