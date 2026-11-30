<?php

declare(strict_types=1);

namespace app\common\service\trade;

/**
 * 订单号生成，**格式照 v10**（任务包 PS D79，作者 2026-09-30 裁定；此前是 28 位十六进制
 * 随机串，「订单号用不可猜的随机串」的 v11 取舍 6 作废）：
 *
 * v10 `mac_get_uniqid_code($prefix)`（`common.php:1653-1659`）：
 * `strtoupper($prefix) . date('YmdHis') . rand(100000, 999999)`，即前缀 + 14 位时间 + 6 位随机数；
 * 调用点 `api\Order::create`:100 前缀 `PAY`（储值）、`api\User::upgrade_order_create`:1127 前缀 `UPG`
 * （会员升级）、`Seckill`:167 前缀 `SK`（秒杀）。前缀 3 位时总长 23，`payment_order.code` 列宽
 * 30 够用。撞号（同一秒同一 6 位随机数，概率约 1/900000）由调用方的唯一索引 + 重试兜底
 * （`uk_code`，同此前的撞号处理）。
 *
 * 订单号因此**可推导**（时间 + 6 位随机）。所有读订单的端点都按 `user_id` 归属校验，不靠订单号
 * 保密；这是迁移兼容的代价（旧客户端/对账脚本按 v10 格式识别订单号）。
 */
final class OrderCodeGenerator
{
    public const PREFIX_RECHARGE = 'PAY';

    public const PREFIX_UPGRADE = 'UPG';

    public const PREFIX_SECKILL = 'SK';

    private function __construct()
    {
    }

    public static function generate(string $prefix = self::PREFIX_RECHARGE): string
    {
        return strtoupper($prefix) . date('YmdHis') . random_int(100000, 999999);
    }
}
