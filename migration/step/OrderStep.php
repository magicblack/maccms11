<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\Convert;
use think\facade\Db;

/**
 * `mac_order` → `payment_order`。保留 `order_id`（`coupon_user.order_id` 指它）。
 *
 * - `order_remarks`：空串 → NULL（JSON 列）；`biz=member_upgrade` 的 remarks 补 `duration` = v10 的 `long`（保留 `long`）——
 *   v11 支付回调读 `remarks.duration`（`OrderService::applyMemberUpgradeIfNeeded()`），迁入的未支付升级订单之后支付才能正常升级。
 * - `payment_order.code` 有唯一索引、v10 `order_code` 没有：源库有重复 `order_code` 时 error、整步不写。
 * - 状态 0/1 原样（v10 只有这两种，`common.php:1913-1920`）。
 */
final class OrderStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'order';
    }

    protected function sourceTable(): string
    {
        return 'order';
    }

    protected function sourceIdColumn(): string
    {
        return 'order_id';
    }

    protected function targetTable(): string
    {
        return 'payment_order';
    }

    protected function sourceCheck(Report $report): bool
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        /** @var array<int, array{order_code: string, n: int|string}> $dups */
        $dups = $query->name('order')->field('order_code, COUNT(*) AS n')->group('order_code')->having('COUNT(*) > 1')->select()->toArray();
        foreach ($dups as $dup) {
            $report->error($this->name(), ReportCode::ORDER_CODE_DUPLICATE, 'mac_order', (string) $dup['order_code'], "order_code 在源库出现 {$dup['n']} 次，v11 payment_order.code 唯一，本步骤不写入任何行，请先在源库处理重复订单号");
        }

        return $dups === [];
    }

    protected function transform(array $row, Report $report): array
    {
        $id                  = (int) $row['order_id'];
        [$remarks, $wrapped] = self::legacyJson((string) $row['order_remarks']);
        if ($wrapped) {
            $report->warn($this->name(), ReportCode::TRADE_JSON_INVALID, 'mac_order', $id, 'order_remarks 不是合法 JSON，已原文存成 JSON 字符串');
        } elseif ($remarks !== null) {
            $decoded = json_decode($remarks, true);
            if (is_array($decoded) && ($decoded['biz'] ?? '') === 'member_upgrade' && !isset($decoded['duration']) && isset($decoded['long'])) {
                $decoded['duration'] = (string) $decoded['long'];
                $remarks             = (string) json_encode($decoded, JSON_UNESCAPED_UNICODE);
            }
        }

        return [
            'id'         => $id,
            'user_id'    => (int) $row['user_id'],
            'status'     => (int) $row['order_status'],
            'code'       => (string) $row['order_code'],
            'price'      => number_format((float) $row['order_price'], 2, '.', ''),
            'points'     => (int) $row['order_points'],
            'pay_type'   => mb_substr((string) $row['order_pay_type'], 0, 20),
            'paid_at'    => Convert::unixToDatetime((int) $row['order_pay_time']),
            'remarks'    => $remarks,
            'created_at' => Convert::unixToDatetime((int) $row['order_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'status'     => (int) $row['status'],
            'code'       => (string) $row['code'],
            'price'      => number_format((float) $row['price'], 2, '.', ''),
            'points'     => (int) $row['points'],
            'pay_type'   => (string) $row['pay_type'],
            'paid_at'    => $row['paid_at'] === null ? null : (string) $row['paid_at'],
            'remarks'    => self::normalizeJson($row['remarks']),
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
