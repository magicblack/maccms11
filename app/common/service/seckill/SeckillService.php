<?php

declare(strict_types=1);

namespace app\common\service\seckill;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use app\common\service\trade\GroupUpgradeService;
use app\common\service\trade\OrderCodeGenerator;
use DateTimeImmutable;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 秒杀（阶段 11「会员变现」计划任务包 11D「优惠券 + 秒杀」）。后台
 * CRUD（`seckill.read`/`seckill.create`/`seckill.update`/
 * `seckill.delete`）与前台购买在本类，控制器只做「校验形状 → 调用
 * Service → 出参」。
 *
 * **本任务包最高风险验收项——防超卖两层防线**（v11 取舍 8）：
 * 1. **条件更新扣库存**：`UPDATE seckill SET sold=sold+1 WHERE id=? AND
 *    sold<total`，受影响 0 行即售罄，不先查后扣（并发下会卖成负库存）。
 * 2. **唯一索引兜底 `per_user`**：`seckill_user.uk_seckill_user
 *    (seckill_id,user_id,seq)` 三列唯一键（`per_user` 个槽位，同
 *    `CouponService::insertCouponUserWithSeq()` 一样从 `seq=1` 开始逐个
 *    尝试插入，撞键换下一个 `seq` 重试，不靠先查后插的 `COUNT` 判定，
 *    见 `insertSeckillUserWithSeq()`）保证同一用户同一场秒杀最多成功
 *    参与 `per_user` 次。
 *
 * 两步 + 后续的积分扣减、VIP 延期全部包在同一个数据库事务里：任何一步
 * 失败（唯一索引冲突、积分余额不足）都会整体回滚，`sold` 的乐观递增
 * 会跟着撤销，不会出现"扣了库存却没扣分/没发货"的中间状态。
 *
 * `target_type` 当前只实现 `vip_group`（购买后延长会员组有效期，逻辑
 * 与 `GroupUpgradeService::upgrade()` 的"顺延"口径一致：已有有效期未
 * 过时从 `max(now, 当前 vip_end_at)` 起再加一段）；其它标的类型留给
 * 后续任务包扩展，创建/更新活动时 `SeckillWriteValidate` 只接受
 * `vip_group`，不接受未实现的值。
 */
final class SeckillService
{
    /** 时长档位 -> 天数，同 `GroupUpgradeService::DURATIONS`。 */
    private const DURATIONS = [
        'day'   => 1,
        'week'  => 7,
        'month' => 30,
        'year'  => 365,
    ];

    public function __construct(private readonly PointsLedgerService $pointsLedgerService)
    {
    }

    /**
     * `GET /admin/seckills`（阶段 18R「列表筛选参数与批量操作」计划新增
     * `status`/`wd` 筛选，写法照抄
     * `PaymentAdminService::adminListOrders()`）。
     *
     * @param array<string, mixed> $filters 已经过 `SeckillListValidate` 校验
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminList(array $filters, int $page, int $perPage): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('seckill');

        if (array_key_exists('status', $filters)) {
            $builder->where('status', (int) $filters['status']);
        }
        if (array_key_exists('wd', $filters) && (string) $filters['wd'] !== '') {
            $builder->whereLike('name', '%' . self::escapeLike((string) $filters['wd']) . '%');
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::format(...), $rows), 'total' => $total];
    }

    /**
     * `LIKE` 通配符转义（`\`/`%`/`_`），配合 MySQL 默认转义字符 `\`（不需要
     * 显式 `ESCAPE` 子句），同 `AdminUserService::escapeLike()`。
     */
    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /**
     * `POST /admin/seckills`。
     *
     * @param array<string, mixed> $data 已经过 `SeckillWriteValidate` 校验
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed
     */
    public function create(array $data): array
    {
        $row = self::normalize($data);
        self::assertBusinessRules($row);

        $row['sold']       = 0;
        $row['created_at'] = date('Y-m-d H:i:s');

        $id = (int) Db::name('seckill')->insertGetId($row);

        /** @var array<string, mixed> $saved */
        $saved = Db::name('seckill')->where('id', $id)->find();

        return self::format($saved);
    }

    /**
     * `PUT /admin/seckills/:id`：整体替换（`sold` 不受请求体影响）。
     *
     * @param array<string, mixed> $data 已经过 `SeckillWriteValidate` 校验
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found / validation_failed
     */
    public function update(int $id, array $data): array
    {
        $this->findOrFail($id);

        $row = self::normalize($data);
        self::assertBusinessRules($row);

        Db::name('seckill')->where('id', $id)->update($row);

        /** @var array<string, mixed> $saved */
        $saved = Db::name('seckill')->where('id', $id)->find();

        return self::format($saved);
    }

    /**
     * `DELETE /admin/seckills/:id`。
     *
     * @throws ApiException not_found
     */
    public function delete(int $id): void
    {
        $this->findOrFail($id);

        Db::name('seckill')->where('id', $id)->delete();
    }

    /**
     * `PATCH /admin/seckills/status`：批量上架/下架，只改 `status`，
     * 不走 `assertBusinessRules()`——迁移来的无起止时间、目标组已删的活动也要能单独下架。
     * 返回状态实际变化的行数（已是目标值、id 不存在都不计）。
     *
     * @param array<int, int> $ids
     */
    public function setStatus(array $ids, int $status): int
    {
        return (int) Db::name('seckill')->whereIn('id', array_values(array_unique($ids)))->update(['status' => $status]);
    }

    /**
     * `DELETE /admin/seckills`（阶段 19W「后台运营补齐（二）」计划，照抄
     * v10 `Seckill::del()` 的多 id 批量删除语义）：批量物理删除，不存在
     * 的 id 忽略，只返回实际影响的行数。写法照抄
     * `LinkService::deleteMany()`。
     *
     * @param array<int, int> $ids
     */
    public function deleteMany(array $ids): int
    {
        $uniqueIds = array_values(array_unique(array_map('intval', $ids)));
        if ($uniqueIds === []) {
            return 0;
        }

        /** @var array<int, int> $existingIds */
        $existingIds = array_map('intval', Db::name('seckill')->whereIn('id', $uniqueIds)->column('id'));
        if ($existingIds === []) {
            return 0;
        }

        Db::name('seckill')->whereIn('id', $existingIds)->delete();

        return count($existingIds);
    }

    /**
     * `GET /api/seckills`：当前进行中的秒杀活动（`status=1` 且在
     * `[start_at, end_at]` 窗口内）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listActive(int $page, int $perPage, int $userId): array
    {
        $now = date('Y-m-d H:i:s');

        // ：起止为 NULL（v10 `0` = 不限）的活动同样算进行中，与 `purchase()`/`legacyListActive()` 同一口径。
        /** @var \think\db\Query $builder */
        $builder = Db::name('seckill')->where('status', 1)
            ->where(function ($query) use ($now): void {
                $query->whereNull('start_at')->whereOr('start_at', '<=', $now);
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('end_at')->whereOr('end_at', '>=', $now);
            });

        $total  = (clone $builder)->count();
        $rows   = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();
        $counts = $this->purchaseCountsForUser($userId, array_map(static fn (array $row): int => (int) $row['id'], $rows));

        $items = [];
        foreach ($rows as $row) {
            $id    = (int) $row['id'];
            $count = $counts[$id] ?? 0;
            $item  = self::format($row);

            $item['purchased_count'] = $count;
            $item['limit_reached']   = $count >= max(1, (int) $row['per_user']);
            $items[]                 = $item;
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * 当前用户在一组秒杀活动下的成功购买次数。列表一次批量取回本页活动，
     * 避免逐活动 COUNT；命中索引 `uk_seckill_user(seckill_id,user_id,seq)`。
     *
     * @param array<int, int> $seckillIds
     *
     * @return array<int, int> seckill_id => purchased_count
     */
    public function purchaseCountsForUser(int $userId, array $seckillIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $seckillIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($userId < 1 || $ids === []) {
            return [];
        }

        /** @var \think\db\Query $query */
        $query = Db::name('seckill_user');
        $rows  = $query
            ->field('seckill_id, COUNT(*) AS purchased_count')
            ->where('user_id', $userId)
            ->whereIn('seckill_id', $ids)
            ->group('seckill_id')
            ->select()
            ->toArray();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['seckill_id']] = (int) $row['purchased_count'];
        }

        return $counts;
    }

    /**
     * v10 兼容入口（`api.php/seckill/get_list`）专用：进行中（`status=1`，且开始/结束
     * 时间缺省视为不限）活动的**原始行**，按创建时间倒序，最多 `$limit` 行，同时返回
     * 命中总数。原生 `listActive()` 是分页的固定出参形状。
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function legacyListActive(int $limit): array
    {
        $now = date('Y-m-d H:i:s');

        /** @var \think\db\Query $builder */
        $builder = Db::name('seckill')->where('status', 1)
            ->where(function ($query) use ($now): void {
                $query->whereNull('start_at')->whereOr('start_at', '<=', $now);
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('end_at')->whereOr('end_at', '>=', $now);
            });

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')->limit($limit)->select()->toArray();

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * v10 兼容入口（`api.php/seckill/get_detail`）专用：按 id 取活动**原始行**，不带
     * 状态/时间过滤（v10 `infoData()` 同样不过滤），不存在返回 `null`。
     *
     * @return array<string, mixed>|null
     */
    public function findRow(int $id): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('seckill')->where('id', $id)->find();

        return $row;
    }

    /**
     * `purchase()` 抛 `seckill_not_active` 时的具体原因（v10 `Seckill::buy()` 对
     * 下架/未开始/已结束分别给 1003/1004/1005，原生异常把它们合并）。顺序同 v10。
     *
     * @return 'offline'|'not_started'|'ended'
     */
    public function inactiveReason(int $id): string
    {
        $row = $this->findRow($id);
        if ($row === null || (int) $row['status'] !== 1) {
            return 'offline';
        }

        $now = date('Y-m-d H:i:s');

        return $row['start_at'] !== null && (string) $row['start_at'] > $now ? 'not_started' : 'ended';
    }

    /**
     * `POST /api/seckills/:id/purchase`：秒杀下单。
     *
     * @return array{id: int, seckill_id: int, order_code: string, price_points: int, vip_end_at: string|null}
     *
     * @throws ApiException seckill_not_found / seckill_not_active / seckill_sold_out /
     *                       seckill_limit_exceeded / points_insufficient_balance /
     *                       group_upgrade_invalid（目标会员组不存在或已停用）
     */
    public function purchase(int $userId, int $seckillId): array
    {
        /** @var array<string, mixed>|null $seckill */
        $seckill = Db::name('seckill')->where('id', $seckillId)->find();
        if ($seckill === null) {
            throw new ApiException(ErrorCode::SeckillNotFound);
        }

        if ((int) $seckill['status'] !== 1 || !self::withinWindow($seckill)) {
            throw new ApiException(ErrorCode::SeckillNotActive);
        }

        $orderCode  = OrderCodeGenerator::generate(OrderCodeGenerator::PREFIX_SECKILL);
        $pricePoint = (int) $seckill['price_points'];
        $perUser    = (int) $seckill['per_user'];

        // per_user 快速失败预检：只是省一次事务，不是并发防线（见类
        // 文档），即使这里读到过期计数也不影响正确性——真正的兜底在
        // `insertSeckillUserWithSeq()` 的重试插入里。
        $existing = Db::name('seckill_user')->where('seckill_id', $seckillId)->where('user_id', $userId)->count();
        if ($existing >= $perUser) {
            throw new ApiException(ErrorCode::SeckillLimitExceeded);
        }

        /** @var array{vip_end_at: string, group_name: string}|null $vip */
        $vip = Db::transaction(function () use ($seckillId, $userId, $orderCode, $pricePoint, $perUser, $seckill): ?array {
            $affected = Db::name('seckill')->where('id', $seckillId)->where('sold', '<', Db::raw('total'))
                ->update(['sold' => Db::raw('sold + 1')]);

            if ($affected === 0) {
                throw new ApiException(ErrorCode::SeckillSoldOut);
            }

            $seq = self::insertSeckillUserWithSeq($seckillId, $userId, $orderCode, $perUser);

            if ($pricePoint > 0) {
                // 幂等键必须带上 `seq`：`per_user > 1` 时同一用户对同一场
                // 秒杀可以有多笔合法扣分，只用 `seckill:{id}:{userId}`
                // 会让第二笔也命中第一笔的幂等键、被
                // `PointsLedgerService::record()` 当成重复请求直接跳过
                // 扣分（曾经的真实回归：4 并发抢 2 个名额，2 笔全部成功却
                // 只扣了 1 次分）。`seq` 在本方法内是原子分配的、同一次
                // 成功插入唯一对应一个 `seq`，用它区分「同一个用户对同一场
                // 秒杀的第几笔」足够，且各笔本身不会重试（`purchase()`
                // 每次调用都生成新的 `$orderCode`），不需要再额外防同一笔
                // 内部重放。
                $this->pointsLedgerService->record(
                    $userId,
                    PointsBizTypeRegistry::SECKILL_PURCHASE,
                    'seckill:' . $seckillId . ':' . $userId . ':' . $seq,
                    -$pricePoint,
                    (string) $seckillId,
                    '秒杀购买',
                );
            }

            if ((string) $seckill['target_type'] === 'vip_group') {
                $vip = $this->extendVip($userId, (int) $seckill['target_id'], (string) $seckill['target_long']);

                // ：照 v10 `Seckill::buy()` 在权益发放成功后写一条
                // `plog_type=16`、0 积分的到账说明。与扣分共用同一业务标识
                // `seckill:{id}:{uid}:{seq}`；`biz_type` 不同，幂等键不会互撞。
                $this->pointsLedgerService->recordNote(
                    $userId,
                    PointsBizTypeRegistry::SECKILL_REWARD,
                    'seckill:' . $seckillId . ':' . $userId . ':' . $seq,
                    '秒杀到账：' . $vip['group_name'] . '（' . GroupUpgradeService::durationDisplayLabel((string) $seckill['target_long']) . '）',
                    (string) $seckillId,
                );

                return $vip;
            }

            return null;
        });

        return [
            'id'           => $seckillId,
            'seckill_id'   => $seckillId,
            'order_code'   => $orderCode,
            'price_points' => $pricePoint,
            'vip_end_at'   => $vip['vip_end_at'] ?? null,
        ];
    }

    /**
     * 从「该用户在这场秒杀下已占用的最大 `seq` + 1」开始逐个尝试插入
     * `seckill_user`，撞三列唯一键 `(seckill_id,user_id,seq)` 就换下
     * 一个 `seq` 重试，试满 `$perUser` 个槽位仍全部冲突即视为已达上限
     * （见类文档「防超卖两层防线」）。
     *
     * 起点不固定从 1 开始（独立审核第一轮 P1 返工，理由与
     * `CouponService::insertCouponUserWithSeq()` 完全一致）：固定从 1
     * 开始会让已购买过 N 次的用户第 N+1 次购买重放 N 次必然失败的插入
     * （O(n²)），且这些重试全发生在 `purchase()` 的 `Db::transaction()`
     * 内部，线性拉长 `seckill` 那一行的写锁持有时间。用 `MAX(seq)` 起跳
     * 只保留"撞键即重试下一个"这一层兜底语义，应对真实并发竞态留下的
     * 空洞。这个起点读数同样不会有并发脏读风险：调用方 `purchase()` 在
     * 进入本方法之前已经对 `seckill` 那一行做了 `sold=sold+1` 的条件
     * 更新，InnoDB 排他锁把同一场秒杀的所有并发 `purchase()` 调用天然
     * 串行化，轮到这里读 `MAX(seq)` 时此前的同场并发请求都已完整提交或
     * 完整回滚。
     *
     * @return int 本次成功占用的 `seq`（调用方拿它拼幂等键，见 `purchase()`）
     *
     * @throws ApiException seckill_limit_exceeded
     */
    private static function insertSeckillUserWithSeq(int $seckillId, int $userId, string $orderCode, int $perUser): int
    {
        $now      = date('Y-m-d H:i:s');
        $startSeq = (int) Db::name('seckill_user')->where('seckill_id', $seckillId)->where('user_id', $userId)->max('seq') + 1;

        for ($seq = $startSeq; $seq <= $perUser; $seq++) {
            try {
                Db::name('seckill_user')->insert([
                    'seckill_id' => $seckillId,
                    'user_id'    => $userId,
                    'seq'        => $seq,
                    'order_code' => $orderCode,
                    'created_at' => $now,
                ]);

                return $seq;
            } catch (DuplicateException) {
                continue;
            }
        }

        throw new ApiException(ErrorCode::SeckillLimitExceeded);
    }

    /**
     * 延长会员组有效期，逻辑照抄
     * `GroupUpgradeService::upgrade()` 的顺延口径。
     *
     * @return array{vip_end_at: string, group_name: string}
     */
    private function extendVip(int $userId, int $groupId, string $duration): array
    {
        $days = self::DURATIONS[$duration] ?? 0;

        // v10 `User::grantVipDays()`：目标组不存在或已停用（`group_status !== 1`）返回
        // 1002，`Seckill::buy()` 整单回滚，不扣积分、不占库存。
        $groupActive = Db::name('user_group')->where('id', $groupId)->where('status', 1)->find();
        if ($groupActive === null) {
            throw new ApiException(ErrorCode::GroupUpgradeInvalid);
        }

        /** @var string|null $currentVipEndAt */
        $currentVipEndAt = Db::name('user')->where('id', $userId)->value('vip_end_at');
        $now             = new DateTimeImmutable();
        $base            = ($currentVipEndAt !== null && $currentVipEndAt > $now->format('Y-m-d H:i:s'))
            ? new DateTimeImmutable($currentVipEndAt)
            : $now;

        $newVipEndAt = $base->modify('+' . $days . ' days')->format('Y-m-d H:i:s');

        Db::name('user')->where('id', $userId)->update(['vip_end_at' => $newVipEndAt]);

        $exists = Db::name('user_group_map')->where('user_id', $userId)->where('group_id', $groupId)->find();
        if ($exists === null) {
            $nextSort = (int) Db::name('user_group_map')->where('user_id', $userId)->max('sort') + 1;
            Db::name('user_group_map')->insert(['user_id' => $userId, 'group_id' => $groupId, 'sort' => $nextSort]);
        }

        return [
            'vip_end_at' => $newVipEndAt,
            'group_name' => (string) $groupActive['name'],
        ];
    }

    /**
     * 后台 CRUD 专用（`update()`/`delete()`）：id 不存在返回通用
     * `not_found`，同其它资源的后台 CRUD 既定口径（同 `SignMilestoneService`）
     * ——前台 `purchase()` 单独查询并抛 `seckill_not_found`，两者错误码
     * 不同不复用本方法。
     *
     * @throws ApiException not_found
     *
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('seckill')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $seckill
     */
    private static function withinWindow(array $seckill): bool
    {
        $now = date('Y-m-d H:i:s');

        // v10 `Seckill::buy()`：`start_time`/`end_time` 为 0 表示不限；迁移后是 NULL，
        // 与 `legacyListActive()` 同一口径（列表里看得到的活动必须买得了）。
        $start = (string) ($seckill['start_at'] ?? '');
        $end   = (string) ($seckill['end_at'] ?? '');

        return ($start === '' || $start <= $now) && ($end === '' || $now <= $end);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function normalize(array $data): array
    {
        return [
            'name'        => (string) $data['name'],
            'target_type' => (string) $data['target_type'],
            'target_id'   => (int) $data['target_id'],
            // ：v10 `Seckill::save()`——时长不在白名单存 `month`、每人限购恒为 1、起止为空即不限。
            'target_long'   => array_key_exists((string) $data['target_long'], self::DURATIONS) ? (string) $data['target_long'] : 'month',
            'origin_points' => (int) $data['origin_points'],
            'price_points'  => (int) $data['price_points'],
            'total'         => (int) $data['total'],
            'per_user'      => 1,
            'start_at'      => self::nullableDatetime($data['start_at'] ?? null),
            'end_at'        => self::nullableDatetime($data['end_at'] ?? null),
            'status'        => array_key_exists('status', $data) ? (int) $data['status'] : 1,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws ApiException validation_failed
     */
    private static function assertBusinessRules(array $row): void
    {
        if ($row['target_type'] !== 'vip_group') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($row['total'] < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        // 目标组必须存在：v10 不查，但指向已删组的活动会员买了拿不到权益（偏离类别 3）。下架走 `setStatus()`，不受此限。
        if (Db::name('user_group')->where('id', $row['target_id'])->count() === 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function format(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'name'          => (string) $row['name'],
            'target_type'   => (string) $row['target_type'],
            'target_id'     => (int) $row['target_id'],
            'target_long'   => (string) $row['target_long'],
            'origin_points' => (int) $row['origin_points'],
            'price_points'  => (int) $row['price_points'],
            'total'         => (int) $row['total'],
            'sold'          => (int) $row['sold'],
            'per_user'      => (int) $row['per_user'],
            'start_at'      => $row['start_at'] === null ? null : (string) $row['start_at'],
            'end_at'        => $row['end_at']   === null ? null : (string) $row['end_at'],
            'status'        => (int) $row['status'],
            'created_at'    => (string) $row['created_at'],
        ];
    }

    private static function nullableDatetime(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
