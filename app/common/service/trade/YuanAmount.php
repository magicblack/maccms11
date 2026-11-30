<?php

declare(strict_types=1);

namespace app\common\service\trade;

/**
 * 「元，最多两位小数」金额的解析与换算（阶段 19L 批次七 G3 起取代阶段 19B 的 `WholeYuanAmountParser`）。
 *
 * v10 的订单金额是 `decimal(12,2)`，`Order::create` 接受 `10.5` 这样的 float，各网关回调金额可带小数
 * （支付宝 `total_amount=10.50`、微信 `total_fee` 单位分等）。原先 v11 只支持整元订单，是应用层校验而不是
 * 列类型限制（`payment_order.price` 一直是 `decimal(12,2)`），按「平滑迁移 v10」口径改为与 v10 一致：
 * 金额按**分**比较，避免浮点误差；整元金额仍返回 `int`（`10`），带小数返回 `float`（`10.5`），保持既有
 * 调用方和测试对整元金额的 `int` 期望不变。
 */
final class YuanAmount
{
    private function __construct()
    {
    }

    /**
     * 解析回调报文里「元」为单位的金额串：整数或最多两位小数（`10`/`10.5`/`10.50`）；其它形态（负数、
     * 科学计数法、三位以上小数、空串）一律 `null`。
     */
    public static function parse(string $raw): int|float|null
    {
        if (preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $raw, $matches) !== 1) {
            return null;
        }

        return self::fromCents((int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '0', 2, '0'));
    }

    /**
     * 分 -> 元（整元返回 `int`，否则 `float`）。
     */
    public static function fromCents(int $cents): int|float
    {
        return $cents % 100 === 0 ? intdiv($cents, 100) : $cents / 100;
    }

    /**
     * 元（`int`/`float`/`decimal` 字符串）-> 分，四舍五入到分。
     */
    public static function toCents(int|float|string $yuan): int
    {
        return (int) round((float) $yuan * 100);
    }

    /**
     * 库里读出的 `decimal` 金额 -> 整元 `int` 或带小数的 `float`。
     */
    public static function normalize(int|float|string $yuan): int|float
    {
        return self::fromCents(self::toCents($yuan));
    }
}
