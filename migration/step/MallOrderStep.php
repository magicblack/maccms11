<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\trade\CardSecretCipher;
use migration\Report;
use migration\ReportCode;
use migration\support\Convert;
use think\facade\Db;

/**
 * `mac_mall_order` → `mall_order`。保留 `mall_order_id`；状态 0/1/2 原样（v10 `MallOrder.php:126,160,189`）；
 * `snapshot`/`delivery` 空串 → NULL（待发放订单 v10 `delivery` 是空串，`MallOrder.php:128`）。排在 `mall_goods` 之后。
 *
 * ：卡密订单 `delivery.card_pwd` v10 存明文（`MallOrder.php:279-288`），迁移时加密（{@see CardSecretCipher}），会员与后台读取时解密；
 * 重跑时目标行已有的密文解出来仍是这个口令就沿用，行不变；预检不加密（加密第一次会生成并写入密钥，预检不写库）。
 */
final class MallOrderStep extends IdKeyedCopyStep
{
    private bool $dryRun = false;

    /** @var array<int, string|null> 当前分块目标行已有的 `delivery`（按 id） */
    private array $existing = [];

    public function __construct(private readonly CardSecretCipher $cipher)
    {
    }

    protected function prepare(): void
    {
        $this->dryRun = false;
    }

    protected function preparePrecheck(): void
    {
        $this->dryRun = true;
    }

    protected function beforeChunk(array $rows): void
    {
        /** @var array<int, string|null> $existing */
        $existing       = $this->dryRun ? [] : Db::name('mall_order')->whereIn('id', array_map(static fn (array $row): int => (int) $row['mall_order_id'], $rows))->column('delivery', 'id');
        $this->existing = $existing;
    }

    public function name(): string
    {
        return 'mall_order';
    }

    protected function sourceTable(): string
    {
        return 'mall_order';
    }

    protected function sourceIdColumn(): string
    {
        return 'mall_order_id';
    }

    protected function targetTable(): string
    {
        return 'mall_order';
    }

    protected function transform(array $row, Report $report): array
    {
        $id   = (int) $row['mall_order_id'];
        $json = [];
        foreach (['snapshot' => 'mall_order_snapshot', 'delivery' => 'mall_order_delivery'] as $target => $source) {
            [$json[$target], $wrapped] = self::legacyJson((string) $row[$source]);
            if ($wrapped) {
                $report->warn($this->name(), ReportCode::TRADE_JSON_INVALID, 'mac_mall_order', $id, "{$source} 不是合法 JSON，已原文存成 JSON 字符串");
            }
        }
        $delivery = $json['delivery'] === null ? null : json_decode($json['delivery'], true);
        if (!$this->dryRun && is_array($delivery) && is_string($delivery['card_pwd'] ?? null) && $delivery['card_pwd'] !== '') {
            $previous             = json_decode((string) ($this->existing[$id] ?? ''), true);
            $delivery['card_pwd'] = $this->cipher->encryptReusing($delivery['card_pwd'], is_array($previous) && is_string($previous['card_pwd'] ?? null) ? $previous['card_pwd'] : null);
            $json['delivery']     = (string) json_encode($delivery, JSON_UNESCAPED_UNICODE);
        }

        return [
            'id'           => $id,
            'user_id'      => (int) $row['user_id'],
            'goods_id'     => (int) $row['mall_goods_id'],
            'goods_name'   => mb_substr((string) $row['mall_goods_name'], 0, 100),
            'goods_type'   => (string) $row['mall_goods_type'],
            'points'       => (int) $row['mall_order_points'],
            'quantity'     => (int) $row['mall_order_quantity'],
            'status'       => (int) $row['mall_order_status'],
            'snapshot'     => $json['snapshot'],
            'delivery'     => $json['delivery'],
            'remarks'      => mb_substr((string) $row['mall_order_remarks'], 0, 255),
            'completed_at' => Convert::unixToDatetime((int) $row['mall_order_complete_time']),
            'created_at'   => Convert::unixToDatetime((int) $row['mall_order_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'user_id'      => (int) $row['user_id'],
            'goods_id'     => (int) $row['goods_id'],
            'goods_name'   => (string) $row['goods_name'],
            'goods_type'   => (string) $row['goods_type'],
            'points'       => (int) $row['points'],
            'quantity'     => (int) $row['quantity'],
            'status'       => (int) $row['status'],
            'snapshot'     => self::normalizeJson($row['snapshot']),
            'delivery'     => self::normalizeJson($row['delivery']),
            'remarks'      => (string) $row['remarks'],
            'completed_at' => $row['completed_at'] === null ? null : (string) $row['completed_at'],
            'created_at'   => $row['created_at']   === null ? null : (string) $row['created_at'],
        ];
    }
}
