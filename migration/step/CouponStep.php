<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ConfigService;
use migration\Report;
use migration\ReportCode;
use migration\support\Convert;

/**
 * `mac_coupon` → `coupon`。保留 `coupon_id`。
 *
 * - `type=discount` 的 `value`：v10 是抵扣百分比 0-100（`Coupon.php:251-253`），v11 是应付比例 0-1（`CouponService::applyDiscount()`），
 *   写 `round(1 - v/100, 2)`；百分比本身超过两位小数精度的记 info（列是 decimal(10,2)）。
 * - `scene=vip`：v10 按元（积分 ÷ `pay.scale` 下单，`api/controller/User.php:1091-1097`），v11 按积分（`CouponService` 类文档），
 *   `type=amount` 的 `value` 与 `min_price` 乘以目标库 `pay.scale`。`scene=all` 按元原值迁（计划偏离 #3）。
 * - `target`：空串 → NULL；时间 0 → NULL（v11 NULL = 不限）。
 */
final class CouponStep extends IdKeyedCopyStep
{
    private int $scale = 1;

    public function __construct(private readonly ConfigService $configService)
    {
    }

    public function name(): string
    {
        return 'coupon';
    }

    protected function sourceTable(): string
    {
        return 'coupon';
    }

    protected function sourceIdColumn(): string
    {
        return 'coupon_id';
    }

    protected function targetTable(): string
    {
        return 'coupon';
    }

    protected function prepare(): void
    {
        $this->scale = max(1, (int) $this->configService->get('pay')['scale']);
    }

    protected function transform(array $row, Report $report): array
    {
        $id       = (int) $row['coupon_id'];
        $type     = (string) $row['coupon_type'];
        $scene    = (string) $row['coupon_scene'];
        $value    = (float) $row['coupon_value'];
        $minPrice = (float) $row['coupon_min_price'];

        if ($type === 'discount') {
            $ratio = round(1 - min(100, max(0, $value)) / 100, 2);
            if (abs((1 - $value / 100) - $ratio) > 1e-9) {
                $report->info($this->name(), ReportCode::COUPON_DISCOUNT_ROUNDED, 'mac_coupon', $id, "折扣 {$value}% 换算成应付比例 {$ratio}（两位小数）");
            }
            $value = $ratio;
        } elseif ($scene === 'vip') {
            $value *= $this->scale;
        }
        if ($scene === 'vip') {
            $minPrice *= $this->scale;
        }
        [$target, $wrapped] = self::legacyJson((string) $row['coupon_target']);
        if ($wrapped) {
            $report->warn($this->name(), ReportCode::TRADE_JSON_INVALID, 'mac_coupon', $id, 'coupon_target 不是合法 JSON，已原文存成 JSON 字符串');
        }

        return [
            'id'         => $id,
            'name'       => mb_substr((string) $row['coupon_name'], 0, 100),
            'type'       => $type,
            'value'      => number_format($value, 2, '.', ''),
            'min_price'  => number_format($minPrice, 2, '.', ''),
            'scene'      => $scene,
            'target'     => $target,
            'total'      => (int) $row['coupon_total'],
            'received'   => (int) $row['coupon_received'],
            'used'       => (int) $row['coupon_used'],
            'per_user'   => (int) $row['coupon_per_user'],
            'start_at'   => Convert::unixToDatetime((int) $row['coupon_start_time']),
            'end_at'     => Convert::unixToDatetime((int) $row['coupon_end_time']),
            'status'     => (int) $row['coupon_status'],
            'created_at' => Convert::unixToDatetime((int) $row['coupon_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'type'       => (string) $row['type'],
            'value'      => number_format((float) $row['value'], 2, '.', ''),
            'min_price'  => number_format((float) $row['min_price'], 2, '.', ''),
            'scene'      => (string) $row['scene'],
            'target'     => self::normalizeJson($row['target']),
            'total'      => (int) $row['total'],
            'received'   => (int) $row['received'],
            'used'       => (int) $row['used'],
            'per_user'   => (int) $row['per_user'],
            'start_at'   => $row['start_at'] === null ? null : (string) $row['start_at'],
            'end_at'     => $row['end_at']   === null ? null : (string) $row['end_at'],
            'status'     => (int) $row['status'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
