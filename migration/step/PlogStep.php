<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\points\PointsBizTypeRegistry;
use migration\Report;
use migration\support\Convert;

/**
 * `mac_plog` → `points_log`。保留 `plog_id` 为 `id`，覆盖保护见 {@see IdKeyedCopyStep}。
 *
 * 列映射：`user_id`、`user_id_1`→`peer_uid`（v10 是有符号列，负值落 0）、`plog_type`→`type`（原值）、
 * `plog_remarks`→`remarks`、`plog_time`→`created_at`（0 → NULL）。
 *
 * - **正负号**：v10 `plog_points` 是无符号数，收支靠类型区分——后台列表 `admin/view_new/plog/index.html:55`
 *   `in_array($vo.plog_type,[1,2,3,4,5,6,10,11])` 显示 `+`，其余显示 `-`；会员中心「收入/支出」筛选
 *   `api/controller/User.php:755-757` 同一分组。v11 `points` 是有符号数，按同一分组取正负。
 *   类型 8 被 v10 `User.php:1717-1729` 的邀请人数里程碑奖励复用（实际是加分），v10 一样显示为 `-`，照迁不修。
 * - **`biz_type`**：按 `LegacyUserService::plogTypeCode()` 那张对照表反查（一码多型时取表里第一个：1→`recharge`、
 *   4/5/6→`invite_commission`、8→`content_unlock`、11→`sign_in`），v10 范围外的码（0、14 以上）落空串。
 *   v11 读 `points_log` 的地方都按 `biz_type` 归类（会员流水、邀请统计），所以必须填。
 * - **`biz_id`** 记 `v10:plog:<plog_id>`，标明这一行来自 v10；旧接口 `get_plog` 遇到这种行直接用 `type` 列（即原 `plog_type`）
 *   作为 `plog_type` 输出，否则 2/3 级分销会因为备注不带「N级」前缀被显示成 1 级。
 * - `idempotency_key` 留 NULL（唯一索引允许多个 NULL），`balance_after` 落 0：v10 不记变动后余额，无从还原。
 * - 会员已不存在的流水照迁：v10 后台列表（`common/model/Plog.php::listData()`）不过滤这种行。
 */
final class PlogStep extends IdKeyedCopyStep
{
    /** v10 后台列表显示为 `+` 的类型（`admin/view_new/plog/index.html:55`）。 */
    private const INCOME_TYPES = [1, 2, 3, 4, 5, 6, 10, 11];

    private const BIZ_TYPES = [
        1  => PointsBizTypeRegistry::RECHARGE,
        2  => PointsBizTypeRegistry::INVITE_REGISTER,
        3  => PointsBizTypeRegistry::INVITE_VISIT,
        4  => PointsBizTypeRegistry::INVITE_COMMISSION,
        5  => PointsBizTypeRegistry::INVITE_COMMISSION,
        6  => PointsBizTypeRegistry::INVITE_COMMISSION,
        7  => PointsBizTypeRegistry::GROUP_UPGRADE,
        8  => PointsBizTypeRegistry::CONTENT_UNLOCK,
        9  => PointsBizTypeRegistry::CASH_WITHDRAW,
        10 => PointsBizTypeRegistry::SIGN_MILESTONE,
        11 => PointsBizTypeRegistry::SIGN_IN,
        12 => PointsBizTypeRegistry::MALL_REDEEM,
        13 => PointsBizTypeRegistry::SECKILL_PURCHASE,
    ];

    public function name(): string
    {
        return 'plog';
    }

    protected function sourceTable(): string
    {
        return 'plog';
    }

    protected function sourceIdColumn(): string
    {
        return 'plog_id';
    }

    protected function targetTable(): string
    {
        return 'points_log';
    }

    protected function transform(array $row, Report $report): array
    {
        $id     = (int) $row['plog_id'];
        $type   = (int) $row['plog_type'];
        $points = (int) $row['plog_points'];

        return [
            'id'              => $id,
            'user_id'         => (int) $row['user_id'],
            'peer_uid'        => max(0, (int) $row['user_id_1']),
            'type'            => $type,
            'points'          => in_array($type, self::INCOME_TYPES, true) ? $points : -$points,
            'biz_type'        => self::BIZ_TYPES[$type] ?? '',
            'biz_id'          => PointsBizTypeRegistry::V10_PLOG_BIZ_ID_PREFIX . $id,
            'idempotency_key' => null,
            'remarks'         => mb_substr((string) $row['plog_remarks'], 0, 100),
            'balance_after'   => 0,
            'created_at'      => Convert::unixToDatetime((int) $row['plog_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'              => (int) $row['id'],
            'user_id'         => (int) $row['user_id'],
            'peer_uid'        => (int) $row['peer_uid'],
            'type'            => (int) $row['type'],
            'points'          => (int) $row['points'],
            'biz_type'        => (string) $row['biz_type'],
            'biz_id'          => (string) $row['biz_id'],
            'idempotency_key' => $row['idempotency_key'] === null ? null : (string) $row['idempotency_key'],
            'remarks'         => (string) $row['remarks'],
            'balance_after'   => (int) $row['balance_after'],
            'created_at'      => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }
}
