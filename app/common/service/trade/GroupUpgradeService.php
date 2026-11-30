<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\coupon\CouponService;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use app\common\util\CacheKey;
use DateTimeImmutable;
use Exception;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 会员组升级（阶段 11「会员变现」计划任务包 11C）。落地
 * `app\common\service\UserGroupService` 类文档里点名"计费语义归阶段 11
 * 实现"的 `points_day/week/month/year`/`points_free`/`activity_*` 四组
 * 促销字段——花积分购买付费组（`id>2`）一段时长的会员资格，写入
 * `user_group_map`（组映射）与 `user.vip_end_at`（全站共用同一个到期
 * 时间戳，`UserAccessService` 既有的"多组并集"判定口径，v11 取舍 1）。
 *
 * 已有有效期未过时**顺延**（从 `max(now, 当前 vip_end_at)` 起再加一段），
 * 不是"覆盖重置"。
 *
 * 阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-1：`upgrade()` 里"扣分
 * 之后"的授予逻辑（顺延 `vip_end_at` + 补 `user_group_map` 映射行）抽成
 * 私有方法 `applyGrant()`，新增 `grantFree()` 复用它但不经过
 * `PointsLedgerService`——供邀请人数里程碑"临时提权"调用（不产生积分
 * 流水），见 `app\common\service\InviteMilestoneService`。时长档位（`day`/
 * `week`/`month`/`year`）到天数的换算统一走公开静态方法 `durationDays()`，
 * 这是全仓唯一一份映射，`InviteMilestoneService` 不再自建重复常量。
 *
 * 19I-2：`upgrade()` 扣分成功（非幂等重放）后追加三级消费分佣
 * （`InviteCommissionService::distributeIfEnabled()`），对应 v10
 * `User.php::upgrade()`/`upgradeByPaidOrder()` 调用 `reward($point)`
 * 时不传 `$strict`（默认 `false`）——**分佣失败不影响本次升级，只记
 * 日志**，`catch (\Throwable)` 吞掉后放行，主交易照常提交。与
 * `ContentUnlockService::unlock()`（`$strict=true`，失败整单回滚）是
 * 两种不同的容错级别，照抄 v10 两条链路本就不一致的行为，不做统一
 * （详见 `InviteCommissionService` 类文档）。
 *
 * 阶段 19W「后台运营补齐（二）」计划返工第 2 项：`upgrade()` 新增可选
 * 参数 `$couponId`，接入 `scene=vip` 优惠券——对应 v10
 * `User.php::upgrade()`/`upgradeByPaidOrder()`
 * 一族里 `upgrade_order_create()` 的用券下单流程（v10 源码只读参考，
 * 路径不写入仓库）。价格解析顺序照抄 v10：`resolvePrice()`
 * （促销价优先于原价）算出的基准价，再交给
 * `CouponService::computeVipDiscount()` 在这个基准价上叠加折扣——不是
 * 反过来先打折再判断促销价窗口。优惠券的适用性校验+折扣计算
 * （只读）与实际核销（写入 `coupon_user.status`/`coupon.used`）分两步，
 * 但都在 `upgrade()` 同一个 `Db::transaction()` 内完成，同
 * `OrderService::insertOrderRow()` 的既定分工。
 *
 * 幂等重放不重新校验/核销优惠券：调用 `computeVipDiscount()` 前先用
 * `PointsLedgerService::isReplay()` 判断本次 `idempotencyKey` 是否已经
 * 有过一次成功的 `record()`——如果是，说明优惠券在原始那次调用里已经
 * 核销过了，重放请求直接沿用"扣分之后"分支里既有的重放短路（返回既有
 * `vip_end_at`，不触碰优惠券），否则重放请求会因为"券已使用"报错，
 * 打破幂等语义（见 `PointsLedgerService::isReplay()` 类文档）。
 */
final class GroupUpgradeService
{
    /** 时长档位 -> 天数。 */
    private const DURATIONS = [
        'day'   => 1,
        'week'  => 7,
        'month' => 30,
        'year'  => 365,
    ];

    /** 付费组下限（`id<=2` 是游客/默认会员，不可购买，见 `UserAccessService`）。 */
    private const MIN_PAID_GROUP_ID = 3;

    public function __construct(
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly CacheKey $cacheKey,
        private readonly InviteCommissionService $inviteCommissionService,
        private readonly CouponService $couponService,
    ) {
    }

    /**
     * 报价（阶段 19L「v10 旧入口兼容」计划批次四返工新增，供
     * `app\common\service\trade\OrderService::createUpgradeOrder()` 与
     * `app\common\service\user\LegacyUserService::upgradeOrderCreate()`
     * 共用）：校验 `group_id`/`duration` 合法性并按当前价（含活动价窗口）
     * 算出应付积分，不做任何写入。与 `upgrade()` 内部第一段完全同一份
     * 判断——**有意保持两份独立代码**而不是让 `upgrade()` 反过来调用本
     * 方法：`upgrade()` 是已有测试覆盖、事务边界经过审计的扣费权威路径，
     * 这里只读，不想为了 DRY 给一条已验证过的路径引入新的间接层。改
     * 定价规则时两处都要同步（`resolvePrice()` 是唯一权威实现，两个入口
     * 都调用它，不会出现两套价格结果）。
     *
     * @return array{group: array<string, mixed>, points: int}
     *
     * @throws ApiException group_upgrade_invalid
     */
    public function quotePrice(int $groupId, string $duration): array
    {
        $days = self::durationDays($duration);
        if ($days === 0 || $groupId < self::MIN_PAID_GROUP_ID) {
            throw new ApiException(ErrorCode::GroupUpgradeInvalid);
        }

        /** @var array<string, mixed>|null $group */
        $group = Db::name('user_group')->where('id', $groupId)->where('status', 1)->find();
        if ($group === null) {
            throw new ApiException(ErrorCode::GroupUpgradeInvalid);
        }

        $price = $this->resolvePrice($group, $duration);
        if ($price < 1) {
            // v10 `upgrade_order_create()`（现金下单）对要价 < 1 的会员组拒绝（`$point < 1`）。
            throw new ApiException(ErrorCode::GroupUpgradeInvalid);
        }

        return ['group' => $group, 'points' => $price];
    }

    /**
     * v10 `User::upgradeByPaidOrder()` 兼容用途新增（阶段 19L 批次四
     * 返工）：现金订单支付成功后授予会员组，调用方（`OrderService::
     * processNotify()`）负责保证已经在同一个数据库事务内、且 `$points`
     * 就是这笔订单创建时锁定的快照（**不重新调用 `resolvePrice()`
     * 现算**——现价可能已随活动窗口结束/开始而变化，必须用下单那一刻
     * 锁定的那份，逐字节对齐 v10 `upgradeByPaidOrder()` 用
     * `order_remarks` 快照里的 `upgrade_effective_points` 而不是重新
     * 调用 `vipPlanPrice()`）。失败（`GroupUpgradeInvalid`/
     * `PointsInsufficientBalance`）向上抛出，让调用方连同刚才的积分入账
     * 与订单状态翻转一并回滚——逐字节对齐 v10 `Order::notify()`：
     * `upgrade_res['code']>1` 时 `Db::rollback()`（与 v11 自己对"优惠券
     * 核销失败"的既定容错级别——绝不回滚已收到的钱——不同，这里是
     * 刻意照抄 v10 的实际选择，不是延续 v11 自己的一贯原则，已在交付
     * 说明里写明这一处偏离的取舍）。
     *
     * @throws ApiException group_upgrade_invalid / points_insufficient_balance
     */
    public function applyPaidUpgrade(int $userId, int $groupId, string $duration, int $points, string $idempotencyKey): string
    {
        $days = self::durationDays($duration);
        if ($days === 0 || $groupId < self::MIN_PAID_GROUP_ID) {
            throw new ApiException(ErrorCode::GroupUpgradeInvalid);
        }

        $exists = Db::name('user_group')->where('id', $groupId)->where('status', 1)->find();
        if ($exists === null) {
            throw new ApiException(ErrorCode::GroupUpgradeInvalid);
        }

        if ($points > 0) {
            $ledger = $this->pointsLedgerService->record(
                $userId,
                PointsBizTypeRegistry::GROUP_UPGRADE,
                $idempotencyKey,
                -$points,
                (string) $groupId,
                self::ledgerRemark($duration, true),
            );

            if ($ledger['idempotent_replay']) {
                /** @var string $existingVipEndAt */
                $existingVipEndAt = Db::name('user')->where('id', $userId)->value('vip_end_at');

                return $existingVipEndAt;
            }

            try {
                $this->inviteCommissionService->distributeIfEnabled($userId, $ledger['id'], $points);
            } catch (Throwable $e) {
                Log::warning('InviteCommissionService::distributeIfEnabled() 现金订单会员组升级分佣失败，不影响本次升级：' . $e->getMessage());
            }
        }

        $vipEndAt = $this->applyGrant($userId, $groupId, $days);
        $this->cacheKey->bumpDomain('user_group');

        return $vipEndAt;
    }

    /**
     * v10 兼容入口（`api.php/payment/get_groups`）专用：可购买会员组（`id>=3` 且启用）的原始行，
     * 按 id 升序，只取展示要价所需的列（**原价**四档，不含促销价）。
     *
     * @return array<int, array{id: int, name: string, status: int, points_day: int, points_week: int, points_month: int, points_year: int}>
     */
    public function legacyPurchasableGroups(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('user_group')->where('id', '>=', self::MIN_PAID_GROUP_ID)->where('status', 1)
            ->field(['id', 'name', 'status', 'points_day', 'points_week', 'points_month', 'points_year'])
            ->order('id', 'asc')->select()->toArray();

        return array_map(static fn (array $r): array => [
            'id'           => (int) $r['id'],
            'name'         => (string) $r['name'],
            'status'       => (int) $r['status'],
            'points_day'   => (int) $r['points_day'],
            'points_week'  => (int) $r['points_week'],
            'points_month' => (int) $r['points_month'],
            'points_year'  => (int) $r['points_year'],
        ], $rows);
    }

    /**
     * v10 兼容入口（`upgrade`）专用：会员组状态，不存在 `null`，否则 `status` 列（0 停用 / 1 启用）。
     * v10 对「不存在」与「已关闭」分别给 `1003`/`1004`，`upgrade()` 的 `group_upgrade_invalid` 把两者
     * 与「没有要价」合并，兼容入口据此还原。
     */
    public function groupStatus(int $groupId): ?int
    {
        $status = Db::name('user_group')->where('id', $groupId)->value('status');

        return $status === null ? null : (int) $status;
    }

    /**
     * 展示用（阶段 19L 批次四返工新增，供 `LegacyUserService::
     * ajaxUpgradeData()` 复用）：为每个 `group_id>2` 且启用的会员组，
     * 逐时长档位返回当前生效积分价（`is_activity`/`activity_countdown`
     * 供 UI 提示），与真正扣费时 `resolvePrice()` 走同一份权威定价规则，
     * 不另起一份可能与实付价不一致的展示专用判断。
     *
     * @return array<int, array{group_id: int, group_name: string, prices: array<string, array{points: int, is_activity: bool, activity_countdown: int}>}>
     */
    public function listPurchasableGroupPricing(): array
    {
        /** @var array<int, array<string, mixed>> $groups */
        $groups = Db::name('user_group')
            ->where('id', '>', self::MIN_PAID_GROUP_ID - 1)
            ->where('status', 1)
            ->field(['id', 'name', 'points_free', 'points_day', 'points_week', 'points_month', 'points_year', 'activity_points', 'activity_start_at', 'activity_end_at'])
            ->select()->toArray();

        $out = [];
        foreach ($groups as $group) {
            $prices = [];
            foreach (array_keys(self::DURATIONS) as $duration) {
                $prices[$duration] = $this->priceDetail($group, $duration);
            }
            $out[] = ['group_id' => (int) $group['id'], 'group_name' => (string) $group['name'], 'prices' => $prices];
        }

        return $out;
    }

    /**
     * `resolvePrice()` 的展示专用近亲：同一份判断，额外返回
     * `is_activity`/`activity_countdown`（秒）供 `listPurchasableGroupPricing()`
     * 使用。有意保持独立实现，不复用 `resolvePrice()`（已有测试覆盖的
     * 扣费路径）——改动定价规则时这两处与 `resolvePrice()` 需一并同步，
     * 已在 `resolvePrice()` 类文档互相点名。
     *
     * @param array<string, mixed> $group
     *
     * @return array{points: int, is_activity: bool, activity_countdown: int}
     */
    private function priceDetail(array $group, string $duration): array
    {
        if ((int) $group['points_free'] === 1) {
            return ['points' => 0, 'is_activity' => false, 'activity_countdown' => 0];
        }

        $base = (int) ($group['points_' . $duration] ?? 0);

        $activityPoints  = self::decodeJsonMap($group['activity_points'] ?? null);
        $activityStartAt = self::decodeJsonMap($group['activity_start_at'] ?? null);
        $activityEndAt   = self::decodeJsonMap($group['activity_end_at'] ?? null);

        $isActivity = false;
        $countdown  = 0;

        $act   = (int) ($activityPoints[$duration] ?? 0);
        $start = $activityStartAt[$duration] ?? null;
        $end   = $activityEndAt[$duration]   ?? null;
        if ($act > 0 && $start !== null && $end !== null) {
            $now = date('Y-m-d H:i:s');
            if ($start <= $now && $now <= $end) {
                $base       = $act;
                $isActivity = true;
                $countdown  = max(0, strtotime((string) $end) - time());
            }
        }

        return ['points' => $base, 'is_activity' => $isActivity, 'activity_countdown' => $countdown];
    }

    /**
     * 带券升级写进 `coupon_user.order_code` 的值：该列同 v10 是 `varchar(30)`，而 `idempotency_key` 契约允许 120。
     * 不超过 30 字节原样写入；更长的写 `UPGK` + `sha1()` 前 26 位（共 30 字符，同一个键结果恒定）。核销后的 `order_code` 只是快照，
     * 不再按它反查订单。
     */
    private static function couponOrderCode(string $idempotencyKey): string
    {
        return strlen($idempotencyKey) <= 30 ? $idempotencyKey : 'UPGK' . substr(sha1($idempotencyKey), 0, 26);
    }

    /**
     * `POST /api/trade/groups/upgrade`。`$couponId` 为可选的 `scene=vip`
     * 优惠券（阶段 19W 返工第 2 项），见类文档。
     *
     * @return array{group_id: int, duration: string, points: int, vip_end_at: string, coupon_id: ?int}
     *
     * @throws ApiException validation_failed / group_upgrade_invalid / points_insufficient_balance / coupon_not_found / coupon_already_used / coupon_not_applicable
     */
    public function upgrade(int $userId, int $groupId, string $duration, string $idempotencyKey, ?int $couponId = null): array
    {
        $days = self::durationDays($duration);
        if ($days === 0 || $groupId < self::MIN_PAID_GROUP_ID) {
            throw new ApiException(ErrorCode::GroupUpgradeInvalid);
        }

        /** @var array<string, mixed>|null $group */
        $group = Db::name('user_group')->where('id', $groupId)->where('status', 1)->find();
        if ($group === null) {
            throw new ApiException(ErrorCode::GroupUpgradeInvalid);
        }

        // v10 `User::upgrade()`（积分升级）对要价为 0 的会员组不设防：直接零积分授予。这是 v10 的安全缺口
        // （现金下单路径 `upgrade_order_create()` 有 `$point < 1` 的拒绝，积分路径漏了），按作者口径
        // 「安全问题先照 v10」保持 v10 结果（作者 2026-10-08 裁定照 v10），见设计文档 §18 D93。
        $price = $this->resolvePrice($group, $duration);

        /** @var array{vip_end_at: string, points_charged: int} $result */
        $result = Db::transaction(function () use ($userId, $groupId, $duration, $days, $price, $idempotencyKey, $couponId): array {
            $finalPrice = $price;
            /** @var array{coupon_user_id: int, coupon_id: int}|null $couponConsumption 两个字段一起赋值/一起判空，避免拆成两个独立可空变量时 PHPStan 无法关联它们必然同时非空（阶段 19W 返工第 2 项）。 */
            $couponConsumption = null;

            if ($couponId !== null && $price > 0) {
                // 幂等重放不重新校验/核销优惠券，见类文档「幂等重放」
                // 一节——`$finalPrice` 保持原价，反正 `record()` 命中
                // 重放时会直接忽略传入的 `$delta`。
                $isReplay = $this->pointsLedgerService->isReplay(PointsBizTypeRegistry::GROUP_UPGRADE, $userId, $idempotencyKey);
                if (!$isReplay) {
                    $discount          = $this->couponService->computeVipDiscount($userId, $couponId, $groupId, $duration, $price);
                    $finalPrice        = $discount['final_points'];
                    $couponConsumption = ['coupon_user_id' => $discount['coupon_user_id'], 'coupon_id' => $couponId];
                }
            }

            if ($finalPrice > 0) {
                $ledger = $this->pointsLedgerService->record(
                    $userId,
                    PointsBizTypeRegistry::GROUP_UPGRADE,
                    $idempotencyKey,
                    -$finalPrice,
                    (string) $groupId,
                    self::ledgerRemark($duration),
                );

                // 幂等重放：`record()` 命中已有台账、未真正扣分，本次调用
                // 也不应该再延长一次有效期——否则同一个 `idempotency_key`
                // 重试会出现"只扣一次分、却延长两次"的不对称结果。直接把
                // 当前库里的 `vip_end_at` 原样返回，不做任何写入（也不
                // 核销优惠券——原始那次调用已经核销过了）。`points_charged`
                // 原样回填 `$finalPrice`：重放请求本来就没有真正扣分，
                // 这里只是响应体里报个数，不影响任何写入。
                if ($ledger['idempotent_replay']) {
                    /** @var string $existingVipEndAt */
                    $existingVipEndAt = Db::name('user')->where('id', $userId)->value('vip_end_at');

                    return ['vip_end_at' => $existingVipEndAt, 'points_charged' => $finalPrice];
                }

                // 核销优惠券：条件更新防并发下同一张券核销两次，失败
                // （券已被别的并发请求抢先核销）会抛出异常回滚整个事务，
                // 含刚刚试探性做的积分扣减，见 CouponService::markConsumed()
                // 类文档。`orderId`/`orderCode` 复用 points_log.id/
                // idempotencyKey（没有真正的"订单"），见 couponOrderCode()。
                if ($couponConsumption !== null) {
                    $this->couponService->markConsumed($couponConsumption['coupon_user_id'], $couponConsumption['coupon_id'], $ledger['id'], self::couponOrderCode($idempotencyKey));
                }

                // 19I-2：三级消费分佣，对应 v10 reward($point)（不传
                // $strict，默认 false，见 User.php:1148/1204）——分佣失败
                // 不影响本次升级，只记日志，见 InviteCommissionService
                // 类文档「两条触发链路容错级别不同」一节。分佣按折后的
                // 实际扣分金额算，不是原价。
                try {
                    $this->inviteCommissionService->distributeIfEnabled($userId, $ledger['id'], $finalPrice);
                } catch (Throwable $e) {
                    Log::warning('InviteCommissionService::distributeIfEnabled() 会员组升级分佣失败，不影响本次升级（同 v10 reward() 默认 strict=false 语义）：' . $e->getMessage());
                }
            }

            return ['vip_end_at' => $this->applyGrant($userId, $groupId, $days), 'points_charged' => $finalPrice];
        });

        $this->cacheKey->bumpDomain('user_group');

        return [
            'group_id'   => $groupId,
            'duration'   => $duration,
            'points'     => $result['points_charged'],
            'vip_end_at' => $result['vip_end_at'],
            'coupon_id'  => $couponId,
        ];
    }

    /**
     * 白送一段付费组时长，不经 `PointsLedgerService`、不产生任何积分流水——
     * 与 `upgrade()` 的唯一区别（阶段 19「邀请奖励与多级分佣体系」计划
     * 任务包 19I-1，设计文档第 4.6 节，供 `InviteMilestoneService` 里程碑
     * 临时提权复用）。`$days` 由调用方按自己的时长单位换算好传入（本类
     * 内部只认"天数"，不认 `day/week/month/year` 这类档位字符串）。
     *
     * 不改 `UserExpireVipService`——它清理 `group_id>2` 映射行的逻辑不关心
     * 这行映射是"买的"还是"送的"，到期后会被现有命令原样清理。
     *
     * @throws ApiException group_upgrade_invalid
     */
    public function grantFree(int $userId, int $groupId, int $days): string
    {
        /** @var array<string, mixed>|null $group */
        $group = Db::name('user_group')->where('id', $groupId)->where('status', 1)->find();
        if ($group === null) {
            throw new ApiException(ErrorCode::GroupUpgradeInvalid);
        }

        $vipEndAt = Db::transaction(fn (): string => $this->applyGrant($userId, $groupId, $days));

        $this->cacheKey->bumpDomain('user_group');

        return $vipEndAt;
    }

    /**
     * 时长档位 -> 天数的唯一换算入口（阶段 19I-1 返工：`InviteMilestoneService`
     * 原先自建了一份重复映射，改为共用这份，`DURATIONS` 常量保持
     * `private` 不外泄）。未知档位返回 `0`——`DURATIONS` 里最小天数为 `1`，
     * `0` 天然是"无效档位"的哨兵值，`upgrade()`/调用方都据此判断。
     */
    public static function durationDays(string $duration): int
    {
        return self::DURATIONS[$duration] ?? 0;
    }

    /** 金币台账备注里的时长文案（day/week/month/year → 日卡/周卡/月卡/年卡）。 */
    public static function durationDisplayLabel(string $duration): string
    {
        switch ($duration) {
            case 'day':
                return '日卡';
            case 'week':
                return '周卡';
            case 'month':
                return '月卡';
            case 'year':
                return '年卡';
            default:
                return $duration;
        }
    }

    public static function ledgerRemark(string $duration, bool $afterPaidOrder = false): string
    {
        $label = self::durationDisplayLabel($duration);

        return ($afterPaidOrder ? '会员组升级（现金订单支付后）：' : '会员组升级：') . $label;
    }

    /**
     * `vip_end_at` 顺延 + `user_group_map` 补映射行，`upgrade()`/`grantFree()`
     * 共用的"授予"本体（阶段 19I-1 从 `upgrade()` 抽出，见类文档）。调用方
     * 负责保证已经在事务内。
     */
    private function applyGrant(int $userId, int $groupId, int $days): string
    {
        /** @var string|null $currentVipEndAt */
        $currentVipEndAt = Db::name('user')->where('id', $userId)->value('vip_end_at');
        $now             = new DateTimeImmutable();
        $base            = ($currentVipEndAt !== null && $currentVipEndAt > $now->format('Y-m-d H:i:s'))
            ? new DateTimeImmutable($currentVipEndAt)
            : $now;

        $newVipEndAt = $base->modify('+' . $days . ' days')->format('Y-m-d H:i:s');

        $affected = Db::name('user')->where('id', $userId)->update(['vip_end_at' => $newVipEndAt]);
        if ($affected === 0) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $exists = Db::name('user_group_map')->where('user_id', $userId)->where('group_id', $groupId)->find();
        if ($exists === null) {
            $nextSort = (int) Db::name('user_group_map')->where('user_id', $userId)->max('sort') + 1;
            Db::name('user_group_map')->insert(['user_id' => $userId, 'group_id' => $groupId, 'sort' => $nextSort]);
        }

        return $newVipEndAt;
    }

    /**
     * 促销价优先：`activity_points[duration]` 在 `[activity_start_at[duration],
     * activity_end_at[duration]]` 窗口内生效时取代 `points_<duration>`；
     * `points_free=1` 恒为 0（免费组，见 `user_group.points_free` 注释）。
     * 该档时长价格与促销价均为 0 视为"未定价/不支持该时长"，返回 null。
     *
     * @param array<string, mixed> $group
     */
    private function resolvePrice(array $group, string $duration): int
    {
        if ((int) $group['points_free'] === 1) {
            return 0;
        }

        $base = (int) ($group['points_' . $duration] ?? 0);

        $activityPoints  = self::decodeJsonMap($group['activity_points'] ?? null);
        $activityStartAt = self::decodeJsonMap($group['activity_start_at'] ?? null);
        $activityEndAt   = self::decodeJsonMap($group['activity_end_at'] ?? null);

        // v10 `Group::vipPlanPrice()`：促销价 > 0，且开始 / 结束时间都已设置（> 0）、当前时间在窗口内才生效；
        // 缺任何一端都视为没有促销（v10 用 0 表示未设置，迁移后是 null / 缺键）。
        $act   = (int) ($activityPoints[$duration] ?? 0);
        $start = $activityStartAt[$duration] ?? null;
        $end   = $activityEndAt[$duration]   ?? null;
        if ($act > 0 && $start !== null && $end !== null) {
            $now = date('Y-m-d H:i:s');
            if ($start <= $now && $now <= $end) {
                return $act;
            }
        }

        return $base;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJsonMap(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }

        try {
            $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        } catch (Exception) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
