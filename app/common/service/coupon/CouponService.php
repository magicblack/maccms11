<?php

declare(strict_types=1);

namespace app\common\service\coupon;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\exception\CouponPricingException;
use app\common\service\trade\PaymentDriverRegistry;
use Exception;
use think\db\exception\DuplicateException;
use think\facade\Db;
use think\facade\Log;

/**
 * 优惠券（阶段 11「会员变现」计划任务包 11D「优惠券 + 秒杀」）。后台
 * CRUD（`coupon.read`/`coupon.create`/`coupon.update`/`coupon.delete`）
 * 与前台领取/查看在本类，控制器只做「校验形状 → 调用 Service → 出参」。
 *
 * **发放/领取**：`total=0` 表示不限量，否则领取时条件更新
 * `UPDATE coupon SET received=received+1 WHERE id=? AND (total=0 OR
 * received<total)`，影响 0 行即"已发完"。`per_user` 限领——真正的并发
 * 兜底是 `coupon_user.uk_coupon_user(coupon_id,user_id,seq)` 三列唯一键
 * （`20260918000301_add_seq_to_coupon_seckill_user.php` 把原来两列的
 * `(coupon_id,user_id)` 唯一键放宽成三列）：`claim()` 不先 `SELECT
 * COUNT` 算出 `seq` 再插（那是 TOCTOU——两个并发请求可能读到同一个
 * count），而是从 `seq=1` 开始逐个尝试插入，撞唯一键（说明这个 `seq`
 * 槽位已被占）就换下一个 `seq` 重试，直到成功或试满 `per_user` 个槽位
 * 全部失败——`per_user` 个槽位全部失败时的"已达上限"结论是由数据库
 * 唯一键的真实冲突结果得出的，不是应用层猜的。应用层另有一次基于
 * `COUNT` 的预检（见 `claim()` 开头），只是为了绝大多数"确定超限"场景
 * 快速失败、少走一次事务，不是真正的并发防线，即使预检读到了过期的
 * 计数，最终还是靠上面的重试插入兜底。
 *
 * **使用（储值订单）**：核销发生在 `OrderService::createOrder()` 下单
 * 时（`target` 在 `scene=recharge` 下解释为允许使用的 `pay_type` 列表，
 * 为空/未设置表示不限）——不是另起一套订单逻辑，见
 * `computeRechargeDiscount()`/`markConsumed()` 两个方法，均由
 * `OrderService` 在同一个数据库事务内调用。
 *
 * **使用（会员组购买，`scene=vip`，阶段 19W「后台运营补齐（二）」计划
 * 返工第 2 项）**：核销发生在
 * `GroupUpgradeService::upgrade()` 花积分升级会员组时，同样是"接入
 * 既有流程"而不是另起一套——见 `computeVipDiscount()`（只读，算折后
 * 积分价）与 `markConsumed()`（写入核销，与储值场景共用同一个方法，
 * 传入的 `orderId`/`orderCode` 分别是本次升级的 `points_log.id` 与
 * `idempotency_key`，两者由 `GroupUpgradeService` 在同一个数据库事务
 * 内调用），两者都由调用方判断是否幂等重放——重放请求不应该重新校验/
 * 核销一遍已经在原始请求里核销过的券，见
 * `PointsLedgerService::isReplay()`。`target` 在 `scene=vip` 下解释为
 * `{"groups": [...], "longs": [...]}`（分别限定可用的付费组 id 与
 * 时长档位，均可省略/为空数组表示不限），照抄 v10
 * `Coupon::calculateOrderPrice()` 的目标匹配语义（v10 源码只读参考，
 * 路径不写入仓库）。**价格单位是积分，不是人民币元**——v11 会员组
 * 购买没有 v10 那条"先按 `pay.scale` 折算成人民币下单"的订单链路，
 * `coupon.value`/`coupon.min_price` 两列在 `scene=vip` 下就地复用、
 * 单位改记积分，折扣计算复用 `applyDiscount()`。**促销价优先于优惠券**
 * （叠加顺序照抄 v10 `upgrade_order_create()`）：`GroupUpgradeService::
 * resolvePrice()` 先算出促销价/原价二选一的基准价，`computeVipDiscount()`
 * 只在这个基准价上叠加折扣，不重新判断促销价窗口，也不会"先打折再套
 * 促销价"。
 */
final class CouponService
{
    /** `scene=vip` 的 `target.groups` 只能限定 VIP 组（v10 `Coupon::info()` 只列 `group_id>=3`）。 */
    private const MIN_TARGET_GROUP_ID = 3;

    /** 订单未支付时券的预占保留时长（秒），超过即视为放弃（v10 `CouponUser::RESERVATION_TTL`）。 */
    public const RESERVATION_TTL = 1800;

    /**
     * `GET /admin/coupons`（阶段 18R「列表筛选参数与批量操作」计划新增
     * `status`/`scene`/`type`/`wd` 筛选，阶段 19W「后台运营补齐（二）」
     * 计划补 `validity`，写法照抄
     * `PaymentAdminService::adminListOrders()`）。
     *
     * @param array<string, mixed> $filters 已经过 `CouponListValidate` 校验
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminList(array $filters, int $page, int $perPage): array
    {
        /** @var \think\db\Query $builder */
        $builder = Db::name('coupon');

        if (array_key_exists('status', $filters)) {
            $builder->where('status', (int) $filters['status']);
        }
        if (array_key_exists('scene', $filters)) {
            $builder->where('scene', (string) $filters['scene']);
        }
        if (array_key_exists('type', $filters)) {
            $builder->where('type', (string) $filters['type']);
        }
        if (array_key_exists('validity', $filters)) {
            // 语义照抄 v10 `Coupon::index()`：只按 `end_at` 判定，不参照
            // `start_at`（v10 从未把"未到生效时间"算作 active 之外的另一档）。
            $now = date('Y-m-d H:i:s');
            if ($filters['validity'] === 'active') {
                $builder->where(function ($query) use ($now): void {
                    $query->whereNull('end_at')->whereOr('end_at', '>=', $now);
                });
            } else {
                $builder->whereNotNull('end_at')->where('end_at', '<', $now);
            }
        }
        if (array_key_exists('wd', $filters) && (string) $filters['wd'] !== '') {
            $builder->whereLike('name', '%' . self::escapeLike((string) $filters['wd']) . '%');
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::format(...), $rows), 'total' => $total];
    }

    /**
     * `DELETE /admin/coupons`（阶段 19W「后台运营补齐（二）」计划）：
     * 批量物理删除，不存在的 id 忽略，只返回实际影响的行数。写法照抄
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
        $existingIds = array_map('intval', Db::name('coupon')->whereIn('id', $uniqueIds)->column('id'));
        if ($existingIds === []) {
            return 0;
        }

        Db::name('coupon')->whereIn('id', $existingIds)->delete();

        return count($existingIds);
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
     * `POST /admin/coupons`。
     *
     * @param array<string, mixed> $data 已经过 `CouponWriteValidate` 校验
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed
     */
    public function create(array $data): array
    {
        $row = self::normalize($data);
        self::assertBusinessRules($row);

        $now               = date('Y-m-d H:i:s');
        $row['received']   = 0;
        $row['used']       = 0;
        $row['created_at'] = $now;

        $id = (int) Db::name('coupon')->insertGetId($row);

        /** @var array<string, mixed> $saved */
        $saved = Db::name('coupon')->where('id', $id)->find();

        return self::format($saved);
    }

    /**
     * `PUT /admin/coupons/:id`：整体替换（`received`/`used` 不受请求体
     * 影响，仍是系统维护的运行时计数）。
     *
     * @param array<string, mixed> $data 已经过 `CouponWriteValidate` 校验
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

        Db::name('coupon')->where('id', $id)->update($row);

        /** @var array<string, mixed> $saved */
        $saved = Db::name('coupon')->where('id', $id)->find();

        return self::format($saved);
    }

    /**
     * `DELETE /admin/coupons/:id`。
     *
     * @throws ApiException not_found
     */
    public function delete(int $id): void
    {
        $this->findOrFail($id);

        Db::name('coupon')->where('id', $id)->delete();
    }

    /**
     * `GET /api/coupons`：当前可领取的优惠券列表（`status=1` 且在有效期
     * 窗口内），附带当前会员是否已领取过（`claimed`）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listClaimable(int $userId, int $page, int $perPage): array
    {
        $now = date('Y-m-d H:i:s');

        /** @var \think\db\Query $builder */
        $builder = Db::name('coupon')->where('status', 1)
            ->where(function ($query) use ($now): void {
                $query->whereNull('start_at')->whereOr('start_at', '<=', $now);
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('end_at')->whereOr('end_at', '>=', $now);
            });

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        $couponIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $claimed   = $couponIds === [] ? [] : Db::name('coupon_user')
            ->where('user_id', $userId)->where('coupon_id', 'in', $couponIds)
            ->column('coupon_id');

        $items = array_map(static function (array $row) use ($claimed): array {
            $formatted            = self::format($row);
            $formatted['claimed'] = in_array((int) $row['id'], $claimed, true);

            return $formatted;
        }, $rows);

        return ['items' => $items, 'total' => $total];
    }

    /**
     * v10 兼容入口（`api.php/coupon/get_list`）专用：当前有效（`status=1` 且在
     * 有效期窗口内）的优惠券**原始行**，按创建时间倒序，每条附本会员的领取行
     * （`holding`，没领过为 `null`；同一张券领了多张时取最后一张，同 v10 按
     * `coupon_id` 建索引后者覆盖的写法）。原生 `listClaimable()`/`myCoupons()`
     * 是分页的固定出参形状，且 `myCoupons()` 不带有效期窗口，v10 的「我的」
     * 分组恰恰是有效券里已领的那部分，因此另开一个只读方法（v10 无分页，全部返回）。
     *
     * @return array<int, array{coupon: array<string, mixed>, holding: array<string, mixed>|null}>
     */
    public function activeWithHolding(int $userId): array
    {
        $now = date('Y-m-d H:i:s');

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('coupon')->where('status', 1)
            ->where(function ($query) use ($now): void {
                $query->whereNull('start_at')->whereOr('start_at', '<=', $now);
            })
            ->where(function ($query) use ($now): void {
                $query->whereNull('end_at')->whereOr('end_at', '>=', $now);
            })
            ->order('created_at', 'desc')->order('id', 'desc')->select()->toArray();

        $couponIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        /** @var array<int, array<string, mixed>> $held */
        $held = $couponIds === [] ? [] : Db::name('coupon_user')
            ->where('user_id', $userId)->where('coupon_id', 'in', $couponIds)
            ->order('id', 'asc')->select()->toArray();

        $byCoupon = [];
        foreach ($held as $cu) {
            $byCoupon[(int) $cu['coupon_id']] = $cu;
        }

        return array_map(static fn (array $row): array => [
            'coupon'  => $row,
            'holding' => $byCoupon[(int) $row['id']] ?? null,
        ], $rows);
    }

    /**
     * `claim()` 抛 `coupon_not_available` 时的具体原因（v10 `Coupon::receive()`
     * 对下架/未开始/已过期/已领完分别给 1003/1004/1005/1007，原生异常把这四种
     * 合并成一个错误码，兼容入口据此还原）。顺序同 v10：下架 → 未开始 → 已过期
     * → 其余视为已领完。
     *
     * @return 'offline'|'not_started'|'expired'|'out_of_stock'
     */
    public function unavailableReason(int $couponId): string
    {
        /** @var array<string, mixed>|null $coupon */
        $coupon = Db::name('coupon')->where('id', $couponId)->find();
        if ($coupon === null || (int) $coupon['status'] !== 1) {
            return 'offline';
        }

        $now = date('Y-m-d H:i:s');
        if ($coupon['start_at'] !== null && (string) $coupon['start_at'] > $now) {
            return 'not_started';
        }
        if ($coupon['end_at'] !== null && (string) $coupon['end_at'] < $now) {
            return 'expired';
        }

        return 'out_of_stock';
    }

    /**
     * `GET /api/coupons/mine`：当前会员已领取的优惠券。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function myCoupons(int $userId, int $page, int $perPage): array
    {
        // `Db::name()` 的返回类型标注同 `FollowService::listFollowers()`
        // 的既定写法：先标注类型，`join()` 是 `Query` 专属方法，
        // `BaseQuery` 上没有，否则 PHPStan 顺着 `->alias()` 推导会退化。
        /** @var \think\db\Query $builder */
        $builder = Db::name('coupon_user');
        $builder->alias('cu')
            ->join('coupon c', 'c.id = cu.coupon_id')
            ->where('cu.user_id', $userId);

        $total = (clone $builder)->count();
        $rows  = $builder->field(['cu.id', 'cu.coupon_id', 'cu.status', 'cu.order_code', 'cu.used_at', 'cu.created_at',
            'c.name', 'c.type', 'c.value', 'c.min_price', 'c.scene'])
            ->order('cu.id', 'desc')->page($page, $perPage)->select()->toArray();

        return [
            'items' => array_map(static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'coupon_id'  => (int) $row['coupon_id'],
                'name'       => (string) $row['name'],
                'type'       => (string) $row['type'],
                'value'      => (string) $row['value'],
                'min_price'  => (string) $row['min_price'],
                'scene'      => (string) $row['scene'],
                'status'     => (int) $row['status'],
                'order_code' => (string) $row['order_code'],
                'used_at'    => $row['used_at'],
                'created_at' => (string) $row['created_at'],
            ], $rows),
            'total' => $total,
        ];
    }

    /**
     * `POST /api/coupons/:id/claim`：领取优惠券。
     *
     * @return array{id: int, coupon_id: int, status: int, created_at: string}
     *
     * @throws ApiException coupon_not_found / coupon_not_available / coupon_limit_exceeded
     */
    public function claim(int $userId, int $couponId): array
    {
        /** @var array<string, mixed>|null $coupon */
        $coupon = Db::name('coupon')->where('id', $couponId)->find();
        if ($coupon === null) {
            // 前台一律用 `coupon_not_found`（而不是后台 CRUD 用的通用
            // `not_found`），跟下单核销路径的错误码保持一致，见
            // `computeRechargeDiscount()`。
            throw new ApiException(ErrorCode::CouponNotFound);
        }

        if ((int) $coupon['status'] !== 1 || !self::withinWindow($coupon)) {
            throw new ApiException(ErrorCode::CouponNotAvailable);
        }

        // per_user 快速失败预检：只是省一次事务，不是并发防线（见类
        // 文档），即使这里读到过期计数也不影响正确性——真正的兜底在
        // `insertCouponUserWithSeq()` 的重试插入里。
        $perUser  = (int) $coupon['per_user'];
        $existing = Db::name('coupon_user')->where('coupon_id', $couponId)->where('user_id', $userId)->count();
        if ($existing >= $perUser) {
            throw new ApiException(ErrorCode::CouponLimitExceeded);
        }

        $now = date('Y-m-d H:i:s');

        $id = Db::transaction(function () use ($couponId, $userId, $now, $perUser): int {
            $affected = Db::name('coupon')->where('id', $couponId)
                ->where(function ($query): void {
                    $query->where('total', 0)->whereOr('received', '<', Db::raw('total'));
                })
                ->update(['received' => Db::raw('received + 1')]);

            if ($affected === 0) {
                throw new ApiException(ErrorCode::CouponNotAvailable);
            }

            return self::insertCouponUserWithSeq($couponId, $userId, $now, $perUser);
        });

        return ['id' => $id, 'coupon_id' => $couponId, 'status' => 0, 'created_at' => $now];
    }

    /**
     * 从「该用户在这张券下已占用的最大 `seq` + 1」开始逐个尝试插入
     * `coupon_user`，撞三列唯一键 `(coupon_id,user_id,seq)` 就换下一个
     * `seq` 重试，试满 `$perUser` 个槽位仍全部冲突即视为已达上限（见
     * 类文档「发放/领取」一节）。
     *
     * 起点不固定从 1 开始（独立审核第一轮 P1 返工）：固定从 1 开始意味着
     * 已经成功领取过 N 张的用户，第 N+1 次领取必须先重放 N 次必然失败
     * 的插入才能落到空槽，单次 O(n)、累计 O(n²)，而且这些重试全发生在
     * 调用方 `claim()` 的 `Db::transaction()` 内部，会线性拉长
     * `coupon` 那一行的写锁持有时间。用 `MAX(seq)` 起跳后只保留"撞键
     * 即重试下一个"这一层兜底语义，用来应对真实并发竞态留下的空洞
     * （例如某个 `seq` 被别的并发请求抢先占用），不会去重放已确定属于
     * 自己的历史 `seq`。
     *
     * 这个起点读数本身不会有并发脏读风险：调用方 `claim()` 在进入本方法
     * 之前已经对 `coupon` 那一行做了 `received=received+1` 的条件更新
     * （见 `claim()`），InnoDB 会对这一行加排他锁直到整个事务提交/回滚
     * 为止——也就是说同一张券上所有并发 `claim()` 调用天然被这一步串行
     * 化，轮到本方法读 `MAX(seq)` 时，此前所有并发的同券请求要么已经
     * 完整提交、要么已经完整回滚，读到的是确定的快照，不存在"读到一半"
     * 的情形。
     *
     * @throws ApiException coupon_limit_exceeded
     */
    private static function insertCouponUserWithSeq(int $couponId, int $userId, string $now, int $perUser): int
    {
        $startSeq = (int) Db::name('coupon_user')->where('coupon_id', $couponId)->where('user_id', $userId)->max('seq') + 1;

        for ($seq = $startSeq; $seq <= $perUser; $seq++) {
            try {
                return (int) Db::name('coupon_user')->insertGetId([
                    'coupon_id'  => $couponId,
                    'user_id'    => $userId,
                    'seq'        => $seq,
                    'status'     => 0,
                    'order_id'   => 0,
                    'order_code' => '',
                    'created_at' => $now,
                ]);
            } catch (DuplicateException) {
                continue;
            }
        }

        throw new ApiException(ErrorCode::CouponLimitExceeded);
    }

    /**
     * 储值订单服务端定价（v10 `Coupon::calculateOrderPrice('recharge', ...)` 逐步照抄）。
     *
     * **券只减现金，不减积分**：调用方用 `original` 算到账积分、`pay` 记应付金额。`$couponUserId <= 0`
     * 表示不用券（原价）。校验顺序同 v10：券记录属于本人 -> 券存在 -> 未使用 -> 未被其它订单预占（过期预占
     * 顺带释放，见 {@see self::releaseExpiredReservation()}）-> 未开始 -> 已过期 -> 已下架 -> 场景 ->
     * 满减门槛 -> 零元订单。v11 另有一条 v10 没有的适用范围：`scene=recharge` 且券配了支付方式白名单
     * （`target`，v11 后台新增能力，v10 储值券不配）时，当前支付驱动必须在白名单内。
     *
     * 折扣券的 `value` 沿用 v11 后台的口径（0~1 的支付比例，如 0.9 = 付 9 折）；v10 是「百分比 0-100 =
     * 抵扣的比例」，两边不同；旧入口输出层按 v10 口径换算（任务包 PS），见设计文档 §18 D99（作者 2026-10-08 裁定）。
     *
     * @return array{original: float, discount: float, pay: float, snapshot: array<string, mixed>|null}
     *
     * @throws CouponPricingException
     */
    public function priceRechargeOrder(int $userId, float $price, int $couponUserId, string $payType): array
    {
        if ($couponUserId < 1 || $userId < 1) {
            return ['original' => round($price, 2), 'discount' => 0.0, 'pay' => round($price, 2), 'snapshot' => null];
        }

        [$cu, $coupon] = $this->loadUsableHolding($userId, $couponUserId);

        $scene = (string) $coupon['scene'];
        if ($scene !== 'all' && $scene !== 'recharge') {
            throw new CouponPricingException(1013, '优惠券场景不匹配', 'scene_mismatch');
        }
        if ($scene === 'recharge') {
            $target = self::decodeTargetList($coupon['target'] ?? null);
            if ($target !== [] && !in_array($payType, $target, true)) {
                throw new CouponPricingException(1014, '优惠券适用目标不匹配', 'target_mismatch');
            }
        }

        if ($price < (float) $coupon['min_price']) {
            throw new CouponPricingException(1012, '订单金额未达满减门槛', 'min_price');
        }

        $original = round($price, 2);
        $discount = (string) $coupon['type'] === 'amount'
            ? round((float) $coupon['value'], 2)
            : round($original * (1 - min(1.0, max(0.0, (float) $coupon['value']))), 2);
        $pay = round($original - $discount, 2);
        if ($pay <= 0) {
            throw new CouponPricingException(1015, '全额抵扣券不能创建零元订单', 'zero');
        }

        $snapshot = [
            'biz'              => 'coupon',
            'coupon_user_id'   => $couponUserId,
            'coupon_id'        => (int) $cu['coupon_id'],
            'coupon_type'      => (string) $coupon['type'],
            'coupon_value'     => (string) $coupon['value'],
            'coupon_min_price' => (string) $coupon['min_price'],
            'coupon_scene'     => $scene,
            'coupon_target'    => $coupon['target'] === null ? '' : (string) $coupon['target'],
            'original_price'   => number_format($original, 2, '.', ''),
            'coupon_discount'  => number_format($discount, 2, '.', ''),
            'pay_price'        => number_format($pay, 2, '.', ''),
        ];

        return ['original' => $original, 'discount' => $discount, 'pay' => $pay, 'snapshot' => $snapshot];
    }

    /**
     * 会员升级现金订单服务端定价：与储值订单同一套
     * 「券只减现金、权益按原价、预占后支付成功才核销」——`$points` 是促销价优先的基准价（积分），
     * `final_points` 是券后积分价；调用方用 `final_points / scale` 得应付现金，`order.points` 仍记原价
     * （升级授予按原价积分，{@see GroupUpgradeService::applyPaidUpgrade()}）。
     *
     * `scene=vip` 的 `coupon.value`/`coupon.min_price` 单位是积分（见类文档），折扣与门槛都在积分价上算，与
     * {@see self::computeVipDiscount()} 同口径；`scene` 只接受 `all`/`vip`，`target` 的 `groups`/`longs`
     * 任一维度非空且不命中即不适用。券后积分价 < 1 视为零元升级，拒绝。
     *
     * @return array{coupon_user_id: int, coupon_id: int, final_points: int, snapshot: array<string, mixed>}
     *
     * @throws CouponPricingException
     */
    public function priceUpgradeOrder(int $userId, int $couponUserId, int $groupId, string $duration, int $points): array
    {
        [$cu, $coupon] = $this->loadUsableHolding($userId, $couponUserId);

        $scene = (string) $coupon['scene'];
        if ($scene !== 'all' && $scene !== 'vip') {
            throw new CouponPricingException(1013, '优惠券场景不匹配', 'scene_mismatch');
        }
        if ($scene === 'vip') {
            $target = self::decodeVipTarget($coupon['target'] ?? null);
            if (($target['groups'] !== [] && !in_array($groupId, $target['groups'], true))
                || ($target['longs'] !== [] && !in_array($duration, $target['longs'], true))) {
                throw new CouponPricingException(1014, '优惠券适用目标不匹配', 'target_mismatch');
            }
        }

        if ($points < (int) round((float) $coupon['min_price'])) {
            throw new CouponPricingException(1012, '订单金额未达满减门槛', 'min_price');
        }

        $finalPoints = self::applyDiscount((string) $coupon['type'], (string) $coupon['value'], $points);
        if ($finalPoints < 1) {
            throw new CouponPricingException(1015, '全额抵扣券不能创建零元订单', 'zero');
        }

        return [
            'coupon_user_id' => $couponUserId,
            'coupon_id'      => (int) $cu['coupon_id'],
            'final_points'   => $finalPoints,
            'snapshot'       => [
                'coupon_user_id'   => $couponUserId,
                'coupon_id'        => (int) $cu['coupon_id'],
                'coupon_type'      => (string) $coupon['type'],
                'coupon_value'     => (string) $coupon['value'],
                'coupon_min_price' => (string) $coupon['min_price'],
                'coupon_scene'     => $scene,
                'coupon_target'    => $coupon['target'] === null ? '' : (string) $coupon['target'],
            ],
        ];
    }

    /**
     * 用券下单（储值与会员升级共用）的领取记录校验，顺序同 v10 `Coupon::calculateOrderPrice()`：记录属于本人 ->
     * 券存在 -> 未使用 -> 未被其它订单预占（过期预占顺带释放）-> 未开始 -> 已过期 -> 已下架。
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} [coupon_user 行, coupon 行]
     *
     * @throws CouponPricingException
     */
    private function loadUsableHolding(int $userId, int $couponUserId): array
    {
        /** @var array<string, mixed>|null $cu */
        $cu = Db::name('coupon_user')->where('id', $couponUserId)->find();
        if ($cu === null || (int) $cu['user_id'] !== $userId) {
            throw new CouponPricingException(1010, '优惠券不属于当前用户', 'not_yours');
        }
        /** @var array<string, mixed>|null $coupon */
        $coupon = Db::name('coupon')->where('id', $cu['coupon_id'])->find();
        if ($coupon === null) {
            throw new CouponPricingException(1010, '优惠券不属于当前用户', 'not_yours');
        }

        if ((int) $cu['status'] === 1) {
            throw new CouponPricingException(1010, '优惠券已使用', 'used');
        }

        if ((string) $cu['order_code'] !== '') {
            if (!$this->releaseExpiredReservation($couponUserId)) {
                throw new CouponPricingException(1011, '优惠券已被其他订单占用', 'reserved');
            }
        }

        $now = date('Y-m-d H:i:s');
        if ($coupon['start_at'] !== null && (string) $coupon['start_at'] > $now) {
            throw new CouponPricingException(1004, '优惠券尚未开始', 'not_started');
        }
        if ($coupon['end_at'] !== null && (string) $coupon['end_at'] < $now) {
            throw new CouponPricingException(1005, '优惠券已过期', 'expired');
        }
        if ((int) $coupon['status'] !== 1) {
            throw new CouponPricingException(1003, '优惠券已下架', 'offline');
        }

        return [$cu, $coupon];
    }

    /**
     * 为待支付订单预占券（v10 `CouponUser::reserveForOrder()`）：条件更新仅当券未使用且未被其它订单绑定时
     * 绑定到本订单；已绑定本订单幂等成功。券状态保持未使用（`status=0`），支付成功回调才核销
     * （{@see self::writeOffFromOrder()}）。
     *
     * @throws CouponPricingException
     */
    public function reserveForOrder(int $couponUserId, int $userId, int $orderId, string $orderCode): void
    {
        /** @var array<string, mixed>|null $cu */
        $cu = Db::name('coupon_user')->where('id', $couponUserId)->find();
        if ($cu === null || (int) $cu['user_id'] !== $userId) {
            throw new CouponPricingException(1002, '优惠券不属于当前用户', 'not_yours');
        }
        if ((int) $cu['status'] !== 0) {
            throw new CouponPricingException(1003, '优惠券已使用', 'used');
        }
        if ((string) $cu['order_code'] === $orderCode) {
            return;
        }
        if ((string) $cu['order_code'] !== '') {
            throw new CouponPricingException(1004, '优惠券已被其他订单占用', 'reserved');
        }

        $affected = Db::name('coupon_user')->where('id', $couponUserId)->where('status', 0)->where('order_code', '')
            ->update(['order_id' => $orderId, 'order_code' => $orderCode]);
        if ($affected < 1) {
            throw new CouponPricingException(1004, '优惠券已被其他订单占用', 'reserved');
        }
    }

    /**
     * 释放过期预占（v10 `CouponUser::releaseExpiredReservation()`）：绑定订单已不存在，或仍未支付且创建时间
     * 超过 {@see self::RESERVATION_TTL}，才释放；释放时**作废**那张未支付订单（它的网关支付链接可能仍有效，
     * 不作废的话券释放给新订单后旧订单一旦被支付，同一张券的折扣会被两个已付订单重复享用）。
     *
     * @return bool 已释放（或本来就没有预占）返回 true，仍被有效预占返回 false
     */
    public function releaseExpiredReservation(int $couponUserId): bool
    {
        /** @var array<string, mixed>|null $cu */
        $cu = Db::name('coupon_user')->where('id', $couponUserId)->find();
        if ($cu === null) {
            return false;
        }
        if ((int) $cu['status'] !== 0 || (string) $cu['order_code'] === '') {
            return true;
        }

        /** @var array<string, mixed>|null $bound */
        $bound   = Db::name('payment_order')->where('code', $cu['order_code'])->find();
        $expired = $bound === null
            || ((int) $bound['status'] === 0 && strtotime((string) $bound['created_at']) < time() - self::RESERVATION_TTL);
        if (!$expired) {
            return false;
        }

        if ($bound !== null) {
            Db::name('payment_order')->where('code', $cu['order_code'])->where('status', 0)->delete();
        }

        // 仅当券仍未使用时释放，避免并发核销后把已用券的绑定误清空。
        return Db::name('coupon_user')->where('id', $couponUserId)->where('status', 0)->update(['order_id' => 0, 'order_code' => '']) > 0;
    }

    /**
     * 支付成功后核销订单关联的优惠券（v10 `Order::writeOffFromOrder()`）：订单 `remarks` 快照里的
     * `coupon_user_id`（扁平或嵌套 `coupon.coupon_user_id`）指向的券，原子 `0 -> 1` 并绑定本订单；
     * 已核销且绑定本订单幂等成功。**任何异常都只记日志、绝不回滚订单**（钱已经收到，券的账目异常最多少收
     * 一张券的折扣，v10 同款容错）。
     *
     * @param array<string, mixed> $order `payment_order` 行
     */
    public function writeOffFromOrder(array $order): void
    {
        $remarks = json_decode((string) ($order['remarks'] ?? ''), true);
        if (!is_array($remarks)) {
            return;
        }

        $cuId = 0;
        if (!empty($remarks['coupon']['coupon_user_id'])) {
            $cuId = (int) $remarks['coupon']['coupon_user_id'];
        } elseif (!empty($remarks['coupon_user_id'])) {
            $cuId = (int) $remarks['coupon_user_id'];
        }
        if ($cuId < 1) {
            return;
        }

        $code = (string) $order['code'];

        /** @var array<string, mixed>|null $cu */
        $cu = Db::name('coupon_user')->where('id', $cuId)->find();
        if ($cu === null) {
            Log::error('COUPON ANOMALY order_code=' . $code . ' coupon_user_id=' . $cuId . ' 券记录不存在');

            return;
        }
        if ((int) $cu['status'] === 1) {
            if ((string) $cu['order_code'] !== '' && (string) $cu['order_code'] !== $code) {
                Log::error('COUPON ANOMALY order_code=' . $code . ' coupon_user_id=' . $cuId . ' 已被其它订单核销');
            }

            return;
        }

        $affected = Db::name('coupon_user')->where('id', $cuId)->where('status', 0)
            ->update(['status' => 1, 'used_at' => date('Y-m-d H:i:s'), 'order_code' => $code, 'order_id' => (int) $order['id']]);
        if ($affected < 1) {
            Log::error('COUPON ANOMALY order_code=' . $code . ' coupon_user_id=' . $cuId . ' 并发核销失败');

            return;
        }
        Db::name('coupon')->where('id', $cu['coupon_id'])->update(['used' => Db::raw('used + 1')]);
    }

    /**
     * 原生 `POST /api/trade/orders` 传的是券 id：挑该会员这张券下**一张**可用于下单的领取记录（按 `seq`
     * 升序，优先没被预占的，其次预占已过期的；都不行时返回第一张未使用的，交给 {@see self::priceRechargeOrder()}
     * 报「已被占用」）。没领过 `not_yours`，领过但都已使用 `used`。
     *
     * @throws CouponPricingException
     */
    public function pickHoldingForRecharge(int $userId, int $couponId): int
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('coupon_user')->where('coupon_id', $couponId)->where('user_id', $userId)
            ->where('status', 0)->order('seq', 'asc')->select()->toArray();

        if ($rows === []) {
            $everClaimed = Db::name('coupon_user')->where('coupon_id', $couponId)->where('user_id', $userId)->count() > 0;
            throw $everClaimed
                ? new CouponPricingException(1010, '优惠券已使用', 'used')
                : new CouponPricingException(1010, '优惠券不属于当前用户', 'not_yours');
        }

        foreach ($rows as $row) {
            if ((string) $row['order_code'] === '') {
                return (int) $row['id'];
            }
        }
        foreach ($rows as $row) {
            if ($this->releaseExpiredReservation((int) $row['id'])) {
                return (int) $row['id'];
            }
        }

        return (int) $rows[0]['id'];
    }

    /**
     * `GroupUpgradeService::upgrade()` 专用（阶段 19W「后台运营补齐
     * （二）」计划返工第 2 项）：校验优惠券对本次会员组购买是否适用
     * 并计算折后**积分**价，**只读**，不做任何写入（写入在
     * `markConsumed()`，两者由调用方包在同一个数据库事务里，同
     * `computeRechargeDiscount()`/储值下单的既定分工）。
     *
     * `$priceInPoints` 必须是调用方 `GroupUpgradeService::resolvePrice()`
     * 算出的价格（促销价优先，见该方法类文档）——本方法不重新判断
     * 促销价窗口，只在传入的价格上叠加折扣，叠加顺序（先促销价、后
     * 优惠券）照抄 v10 `upgrade_order_create()`。
     *
     * 校验顺序照抄 `computeRechargeDiscount()`：未使用的 `coupon_user`
     * 行（按 `seq` 升序取第一张，FIFO 口径）→ 券本身状态/有效期 →
     * `scene` 必须是 `all`/`vip` → `scene=vip` 下的 `target` 目标匹配
     * （`groups`/`longs` 两个维度，任一维度非空且不命中即不适用）→
     * 满减门槛 → 折扣计算（复用 `applyDiscount()`）→ 折后价 `<1` 视为
     * 不适用（同 v10 "零元升级"禁止的口径）。
     *
     * @return array{coupon_user_id: int, final_points: int}
     *
     * @throws ApiException coupon_not_found / coupon_already_used / coupon_not_applicable
     */
    public function computeVipDiscount(int $userId, int $couponId, int $groupId, string $duration, int $priceInPoints): array
    {
        /** @var array<string, mixed>|null $couponUser */
        $couponUser = Db::name('coupon_user')->where('coupon_id', $couponId)->where('user_id', $userId)
            ->where('status', 0)->order('seq', 'asc')->find();
        if ($couponUser === null) {
            $everClaimed = Db::name('coupon_user')->where('coupon_id', $couponId)->where('user_id', $userId)->count() > 0;
            throw new ApiException($everClaimed ? ErrorCode::CouponAlreadyUsed : ErrorCode::CouponNotFound);
        }

        /** @var array<string, mixed>|null $coupon */
        $coupon = Db::name('coupon')->where('id', $couponId)->find();
        if ($coupon === null || (int) $coupon['status'] !== 1 || !self::withinWindow($coupon)) {
            throw new ApiException(ErrorCode::CouponNotApplicable);
        }

        $scene = (string) $coupon['scene'];
        if ($scene !== 'all' && $scene !== 'vip') {
            // 当前只有会员组购买这一条链路接了 vip 场景的券；其它 scene
            // 不适用（同 computeRechargeDiscount() 的对称口径）。
            throw new ApiException(ErrorCode::CouponNotApplicable);
        }
        if ($scene === 'vip') {
            $target = self::decodeVipTarget($coupon['target'] ?? null);
            if ($target['groups'] !== [] && !in_array($groupId, $target['groups'], true)) {
                throw new ApiException(ErrorCode::CouponNotApplicable);
            }
            if ($target['longs'] !== [] && !in_array($duration, $target['longs'], true)) {
                throw new ApiException(ErrorCode::CouponNotApplicable);
            }
        }

        $minPoints = (int) round((float) $coupon['min_price']);
        if ($priceInPoints < $minPoints) {
            throw new ApiException(ErrorCode::CouponNotApplicable);
        }

        $finalPoints = self::applyDiscount((string) $coupon['type'], (string) $coupon['value'], $priceInPoints);
        if ($finalPoints < 1) {
            throw new ApiException(ErrorCode::CouponNotApplicable);
        }

        return ['coupon_user_id' => (int) $couponUser['id'], 'final_points' => $finalPoints];
    }

    /**
     * `OrderService::createOrder()`/`GroupUpgradeService::upgrade()` 共用：
     * 核销优惠券，条件更新 `WHERE id=? AND status=0` 防止并发下同一张券
     * 被核销两次。会员组购买场景（`scene=vip`）没有真正的"订单"，
     * `orderId`/`orderCode` 分别传 `points_log.id`（`PointsLedgerService::
     * record()` 返回的台账行 id）与本次升级的 `idempotency_key`，
     * 复用同一组列存字段而不新开列，见类文档「使用（会员组购买）」
     * 一节。
     *
     * @throws ApiException coupon_already_used
     */
    public function markConsumed(int $couponUserId, int $couponId, int $orderId, string $orderCode): void
    {
        $affected = Db::name('coupon_user')->where('id', $couponUserId)->where('status', 0)
            ->update([
                'status'     => 1,
                'order_id'   => $orderId,
                'order_code' => $orderCode,
                'used_at'    => date('Y-m-d H:i:s'),
            ]);

        if ($affected === 0) {
            throw new ApiException(ErrorCode::CouponAlreadyUsed);
        }

        Db::name('coupon')->where('id', $couponId)->update(['used' => Db::raw('used + 1')]);
    }

    /**
     * 后台 CRUD 专用（`update()`/`delete()`）：id 不存在返回通用
     * `not_found`，同其它资源的后台 CRUD 既定口径（同
     * `SignMilestoneService`）——前台 `claim()` 单独查询并抛
     * `coupon_not_found`，两者错误码不同不复用本方法。
     *
     * @throws ApiException not_found
     *
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('coupon')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $coupon
     */
    private static function withinWindow(array $coupon): bool
    {
        $now = date('Y-m-d H:i:s');
        if ($coupon['start_at'] !== null && (string) $coupon['start_at'] > $now) {
            return false;
        }
        if ($coupon['end_at'] !== null && (string) $coupon['end_at'] < $now) {
            return false;
        }

        return true;
    }

    private static function applyDiscount(string $type, string $value, int $amountYuan): int
    {
        if ($type === 'amount') {
            return max(0, $amountYuan - (int) round((float) $value));
        }

        // discount：value 是 0~1 的支付比例（如 0.9 = 付 9 折）。
        return (int) floor($amountYuan * (float) $value);
    }

    /**
     * @return array<int, string>
     */
    private static function decodeTargetList(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }

        try {
            $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        } catch (Exception) {
            return [];
        }

        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
    }

    /**
     * `scene=vip` 下 `coupon.target` 的解码（阶段 19W 返工第 2 项），
     * 形状是 `{"groups": [...], "longs": [...]}`，两个键都可省略/为空
     * 数组，返回值统一补齐两个键，方便调用方（`computeVipDiscount()`）
     * 不用逐个 `isset()`。解码失败/形状不对一律当"不限"处理（同
     * `decodeTargetList()` 既定容错口径——写入时已经在
     * `assertBusinessRules()`/`assertValidVipTarget()` 校验过形状，
     * 这里出现异常形状只可能是历史脏数据，不应该让读路径直接报错）。
     *
     * @return array{groups: array<int, int>, longs: array<int, string>}
     */
    private static function decodeVipTarget(mixed $value): array
    {
        $empty = ['groups' => [], 'longs' => []];
        if (!is_string($value) || $value === '') {
            return $empty;
        }

        try {
            $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        } catch (Exception) {
            return $empty;
        }
        if (!is_array($decoded)) {
            return $empty;
        }

        return [
            'groups' => isset($decoded['groups']) && is_array($decoded['groups']) ? array_values(array_map('intval', $decoded['groups'])) : [],
            'longs'  => isset($decoded['longs'])  && is_array($decoded['longs']) ? array_values(array_map('strval', $decoded['longs'])) : [],
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function normalize(array $data): array
    {
        $target = null;
        if (array_key_exists('target', $data) && $data['target'] !== null) {
            // `scene=recharge` 的 target 是纯列表（pay_type 字符串，
            // `array_is_list()` 为真时天然已经是 0 起始连续键，
            // `json_encode()` 编码成 JSON 数组不需要额外处理）；
            // `scene=vip` 的 target 是 `{"groups": [...], "longs": [...]}`
            // 关联数组（`array_is_list()` 为假，因为键是字符串），必须
            // 原样保留键名（阶段 19W 返工第 2 项修复：这里如果不分支，
            // 无条件 `array_values()` 会把键名连同丢掉，
            // `decodeVipTarget()` 读到的就是一个丢了键名的普通列表，
            // 永远匹配不到 `groups`/`longs`）。
            $rawTarget = (array) $data['target'];
            $target    = json_encode($rawTarget, JSON_THROW_ON_ERROR);
        }

        return [
            'name'      => (string) $data['name'],
            'type'      => (string) $data['type'],
            'value'     => (string) $data['value'],
            'min_price' => array_key_exists('min_price', $data) ? (string) $data['min_price'] : '0.00',
            'scene'     => array_key_exists('scene', $data) ? (string) $data['scene'] : 'all',
            'target'    => $target,
            'total'     => array_key_exists('total', $data) ? (int) $data['total'] : 0,
            // ：v10 `Coupon::save()` 强制每人限领 1 张，请求里的值不采用。
            'per_user' => 1,
            'start_at' => array_key_exists('start_at', $data) && $data['start_at'] !== null ? (string) $data['start_at'] : null,
            'end_at'   => array_key_exists('end_at', $data)   && $data['end_at']   !== null ? (string) $data['end_at'] : null,
            'status'   => array_key_exists('status', $data) ? (int) $data['status'] : 1,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws ApiException validation_failed
     */
    private static function assertBusinessRules(array $row): void
    {
        if (!in_array($row['type'], ['amount', 'discount'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $value = (float) $row['value'];
        if ($row['type'] === 'amount' && $value <= 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($row['type'] === 'discount' && ($value <= 0 || $value >= 1)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!in_array($row['scene'], ['all', 'recharge', 'vip'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($row['per_user'] < 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($row['start_at'] !== null && $row['end_at'] !== null && $row['start_at'] >= $row['end_at']) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($row['scene'] === 'recharge' && $row['target'] !== null) {
            /** @var array<int, string> $target */
            $target = json_decode((string) $row['target'], true, flags: JSON_THROW_ON_ERROR);
            foreach ($target as $driver) {
                if (!PaymentDriverRegistry::isImplemented((string) $driver)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
        }
        if ($row['scene'] === 'vip' && $row['target'] !== null) {
            self::assertValidVipTarget((string) $row['target']);
        }
    }

    /**
     * `scene=vip` 下 `target` 的形状校验（阶段 19W 返工第 2 项）：只能是
     * `{"groups": [...], "longs": [...]}`，两个键都可省略，但出现的键
     * 只能是这两个；`groups` 必须是 id ≥3 且在写入时存在的会员组（：
     * v10 后台只列 `group_id>=3` 的组供勾选；组之后被删除不影响已存的券，
     * 使用时 `computeVipDiscount()`/`GroupUpgradeService::upgrade()` 照旧判断）；
     * `longs` 必须是 `day`/`week`/`month`/`year` 之一的字符串列表。
     *
     * @throws ApiException validation_failed
     */
    private static function assertValidVipTarget(string $json): void
    {
        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (Exception) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!is_array($decoded) || array_diff_key($decoded, ['groups' => true, 'longs' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (isset($decoded['groups'])) {
            if (!is_array($decoded['groups'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach ($decoded['groups'] as $groupId) {
                // ：v10 后台只列 `group_id>=3` 的组供勾选（`Coupon::info()`），服务端同样只认存在的 VIP 组。
                if (!is_int($groupId) || $groupId < self::MIN_TARGET_GROUP_ID) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
            $groups = array_values(array_unique($decoded['groups']));
            if ($groups !== [] && Db::name('user_group')->whereIn('id', $groups)->count() !== count($groups)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        if (isset($decoded['longs'])) {
            if (!is_array($decoded['longs'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach ($decoded['longs'] as $duration) {
                if (!in_array($duration, ['day', 'week', 'month', 'year'], true)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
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
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'type'       => (string) $row['type'],
            'value'      => (string) $row['value'],
            'min_price'  => (string) $row['min_price'],
            'scene'      => (string) $row['scene'],
            'target'     => $row['target'] !== null ? json_decode((string) $row['target'], true) : null,
            'total'      => (int) $row['total'],
            'received'   => (int) $row['received'],
            'used'       => (int) $row['used'],
            'per_user'   => (int) $row['per_user'],
            'start_at'   => $row['start_at'],
            'end_at'     => $row['end_at'],
            'status'     => (int) $row['status'],
            'created_at' => (string) $row['created_at'],
        ];
    }
}
