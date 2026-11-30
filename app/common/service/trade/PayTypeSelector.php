<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

/**
 * 子渠道（`pay_type`）选择的公共逻辑（阶段 19「支付驱动对齐 v10」计划
 * 任务包 19B 验收返工）。
 *
 * v10 Codepay/Epay/Zhapay/Jeepay 的下单请求都能带一个 `paytype` 参数，
 * 由会员从支付宝/微信/QQ 等子渠道里选一个；19B 首版遗漏了这条"请求可选
 * 子渠道"的行为，固定取 `config.pay.{driver}_pay_type`/`jeepay_way_codes`
 * 逗号分隔"允许列表"的第一项。本次返工把这四个配置键的语义明确为
 * 「允许的子渠道列表」：请求传了 `pay_type` 就必须在这个列表内（否则
 * 422 `validation_failed`），不传时保持 19B 首版的既有行为——取列表
 * 第一项。
 *
 * **与 v10 的一处刻意不同（协调者返工指令明确要求，不是照抄 v10）**：
 * v10 四个驱动对"传了但不在允许范围内的 `paytype`"的处理并不一致，
 * 且都不是 422——Codepay/Zhapay 用 `intval()` 接受任意数字、不做任何
 * 合法性校验；Epay 用固定映射表 `[1=>'alipay',2=>'qqpay',3=>'wxpay']`，
 * 不在映射表内时静默退回"不指定子渠道，跳转到网关自带收银台"；Jeepay
 * 用 `in_array()` 校验，不在列表内时静默退回默认值，同样不报错。v11
 * 统一改为"不在允许列表内一律 422"，由协调者在返工指令里明确指定，
 * 优先于"v10 行为照搬"的一般判断准则。
 *
 * 四个驱动各自的允许列表来自不同配置键，但"解析逗号列表 → 校验/默认取
 * 第一项"的逻辑完全同形，因此抽成本类，避免四份重复代码（`CodepayDriver::
 * firstPayType()`/`JeepayDriver::firstWayCode()` 这两个私有方法随本次
 * 返工一并删除，改调这里）。
 */
final class PayTypeSelector
{
    /**
     * 「右边是语言包键」的判定：小写字母开头、至少一个下划线分段，与主题语言包键的写法一致
     * （`string_pay_alipay`、`string_weixin`）。`支付宝`、`USDT`、`Alipay`、`alipay`（无下划线）都不是键，按 #1628 的字面名称处理。
     */
    private const LANG_KEY_PATTERN = '/^[a-z][a-z0-9]*(?:_[a-z0-9]+)+$/';

    private function __construct()
    {
    }

    /**
     * 允许列表逐项解析：每项可写成 `编号`、`编号=名称`或 `编号=语言包key`
     * 。`=` 左边是传给网关的子渠道编号；右边形如语言包键时放进 `label_key`
     * （前台按当前语言查语言包），否则放进 `label`（字面名称）。两侧去空白，编号为空的项丢弃，同一编号只留第一项。
     * 名称与 key 只用于展示（{@see PayChannelCatalog::methods()}），**不会**进下单请求或签名。
     *
     * @return array<int, array{code: string, label: string, label_key: string}> 配置为空串时返回空数组；没写的那一项为空串
     */
    public static function entries(string $configured): array
    {
        $entries = [];
        foreach (explode(',', $configured) as $item) {
            [$code, $right] = array_pad(explode('=', $item, 2), 2, '');
            $code           = trim($code);
            $right          = trim($right);
            if ($code === '' || isset($entries[$code])) {
                continue;
            }
            $isKey          = preg_match(self::LANG_KEY_PATTERN, $right) === 1;
            $entries[$code] = ['code' => $code, 'label' => $isKey ? '' : $right, 'label_key' => $isKey ? $right : ''];
        }

        return array_values($entries);
    }

    /**
     * @return array<int, string> 允许列表的编号（`编号=名称` 只取编号，见 {@see self::entries()}），
     *                            配置为空串时返回空数组
     */
    public static function allowedValues(string $configured): array
    {
        return array_column(self::entries($configured), 'code');
    }

    /**
     * @param string      $configured 该驱动 `config.pay.*` 里的逗号分隔允许列表原始值
     * @param string|null $requested  请求方传入的 `pay_type`（未传为 null）
     *
     * @return string|null 未传时返回允许列表第一项（列表为空则返回 null，由调用方
     *                      决定兜底默认值）；传了且合法时原样返回该值
     *
     * @throws ApiException validation_failed：$requested 非 null 且不在允许列表内
     *                       （含允许列表为空、$requested 是任意非空值的情况）
     */
    public static function resolve(string $configured, ?string $requested): ?string
    {
        $allowed = self::allowedValues($configured);

        if ($requested === null) {
            return $allowed[0] ?? null;
        }

        if (!in_array($requested, $allowed, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $requested;
    }
}
