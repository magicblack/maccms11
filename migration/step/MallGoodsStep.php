<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\Convert;

/**
 * `mac_mall_goods` → `mall_goods`。保留 `mall_goods_id`。
 *
 * `type=vip` 的 `ext`：v10 存任意天数 `{group_id, days}`（`MallGoods.php:114-115`），原样保留——v11 后台保存
 * （`MallGoodsService::assertValidVipExt()`）与发货（`MallOrderService::deliverVip()`，按 `days × 数量`）都认任意天数。
 * `days` 恰为四档之一时另补 `duration`（保留 `days`）。 起不再把其它天数的商品下架：那是 #457 之前「只认四档」时的保护，
 * 已经过时，升级后在售商品不该无故消失。`ext` 空串 → NULL。
 */
final class MallGoodsStep extends IdKeyedCopyStep
{
    private const DURATION_BY_DAYS = [1 => 'day', 7 => 'week', 30 => 'month', 365 => 'year'];

    public function name(): string
    {
        return 'mall_goods';
    }

    protected function sourceTable(): string
    {
        return 'mall_goods';
    }

    protected function sourceIdColumn(): string
    {
        return 'mall_goods_id';
    }

    protected function targetTable(): string
    {
        return 'mall_goods';
    }

    protected function transform(array $row, Report $report): array
    {
        $id              = (int) $row['mall_goods_id'];
        $type            = (string) $row['mall_goods_type'];
        [$ext, $wrapped] = self::legacyJson((string) $row['mall_goods_ext']);
        if ($wrapped) {
            $report->warn($this->name(), ReportCode::TRADE_JSON_INVALID, 'mac_mall_goods', $id, 'mall_goods_ext 不是合法 JSON，已原文存成 JSON 字符串');
        }
        if ($type === 'vip') {
            $decoded = $ext === null ? [] : json_decode($ext, true);
            $decoded = is_array($decoded) ? $decoded : [];
            $days    = (int) ($decoded['days'] ?? 0);
            if (isset(self::DURATION_BY_DAYS[$days])) {
                $decoded['duration'] = self::DURATION_BY_DAYS[$days];
                $ext                 = (string) json_encode($decoded, JSON_UNESCAPED_UNICODE);
            }
        }

        return [
            'id'         => $id,
            'name'       => mb_substr((string) $row['mall_goods_name'], 0, 100),
            'type'       => $type,
            'points'     => (int) $row['mall_goods_points'],
            'stock'      => (int) $row['mall_goods_stock'],
            'status'     => (int) $row['mall_goods_status'],
            'sort'       => (int) $row['mall_goods_sort'],
            'ext'        => $ext,
            'created_at' => Convert::unixToDatetime((int) $row['mall_goods_time_add']),
            'updated_at' => Convert::unixToDatetime((int) $row['mall_goods_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'type'       => (string) $row['type'],
            'points'     => (int) $row['points'],
            'stock'      => (int) $row['stock'],
            'status'     => (int) $row['status'],
            'sort'       => (int) $row['sort'],
            'ext'        => self::normalizeJson($row['ext']),
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
            'updated_at' => $row['updated_at'] === null ? null : (string) $row['updated_at'],
        ];
    }
}
