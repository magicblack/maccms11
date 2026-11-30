<?php

declare(strict_types=1);

namespace app\common\service\points;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\social\SocialRateLimiter;
use app\common\service\trade\InviteCommissionService;
use app\common\service\user\AdminUserDisplay;
use app\common\util\BatchDeleteTarget;
use DateTimeImmutable;
use Exception;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 积分变动的唯一入口（阶段 11「会员变现」计划任务包 11A「积分体系与流水
 * 台账」，11A 全篇取舍第 1 条）。**任何**积分增减都必须经 `record()`（或
 * 经它的 `adminAdjust()` 封装）——同一事务内写 `points_log` 台账 + 改
 * `user.points`，禁止在其它任何地方裸 `setInc`/`inc`/`update` 改
 * `user.points`（审核用 `grep -rn "'points'" app/common/service` 逐处核对，
 * 见交付报告的「既有直改点清单」）。
 *
 * **不走异步缓冲**：`user_record`/计数类数据可容错、允许 Valkey 缓冲延迟
 * 落库，但积分是钱，必须请求内同步事务落库，不得"顺手优化"成异步（11A
 * 全篇取舍第 3 条）。
 *
 * **条件更新防超扣**：扣减一律
 * `UPDATE user SET points = points - ? WHERE id = ? AND points >= ?`，
 * 受影响行数为 0 即视为余额不足，不先查后扣（并发下会扣成负数）。
 *
 * **幂等**：调用方必须传 `idempotencyKey`（如"签到 2026-09-17 uid=5"），
 * 本类拼接成 `{bizType}:{uid}:{idempotencyKey}` 写入 `points_log.idempotency_key`
 * 唯一索引；重复调用（无论是调用方重试，还是并发竞态）命中唯一索引冲突时
 * 正常返回既有那笔的结果，不报错（同 9C `ShareService::store()` 按天去重
 * 的幂等范式，但这里的写入还牵连 `user.points`，所以不是
 * `ON DUPLICATE KEY UPDATE id=id` 的单表技巧，而是整个事务失败即回滚——
 * 见 `record()` 内的 `DuplicateException` 处理注释）。
 *
 * **业务类型白名单**：`PointsBizTypeRegistry` 未登记的 `bizType` 直接拒绝
 * 写入（422 `points_biz_type_invalid`），不写台账、不动余额。
 *
 * **范围边界——冻结/解冻延后到 11E**：计划任务拆分原文把「冻结/解冻」
 * （`user.points_froze`）点名归在 11A，但本次交付未实现，全文搜
 * `冻结|freeze|froze` 在 11A 范围内零命中。协调方裁定：该功能延后到
 * 阶段 11E 随提现流程一并实现。**11E 实现时必须把冻结/解冻做成本类的
 * 方法**（例如 `freeze()`/`unfreeze()`，同样走同一事务、同样受「唯一
 * 入口」约束），不得在别处新开一套逻辑直改 `user.points_froze`，否则
 * 会破坏本类作为积分余额变更唯一入口的硬约束。
 *
 * **冻结/解冻已在 11E「积分商城 + 提现」落地**，见 `freeze()`/
 * `unfreeze()`/`settleFrozen()` 三个方法：
 *
 * - `freeze()`（提现申请提交时调用）：`user.points -= amount`、
 *   `user.points_froze += amount`，两者之和不变——积分只是从"可用"
 *   转入"托管"，并没有真的被花掉，**本操作不写 `points_log`**。
 * - `unfreeze()`（提现被驳回时调用）：`freeze()` 的反向操作，同样
 *   **不写 `points_log`**（钱原样退回，什么也没发生）。
 * - `settleFrozen()`（提现审核通过时调用）：`user.points_froze -=
 *   amount`，这才是真正的"花掉"，此时才写一行 `points_log`（`delta`
 *   为负）。
 *
 * 这个设计意味着 `record()` 类文档强调的
 * `期初余额 + SUM(points_log.points) == user.points` 这条全局对账
 * 恒等式，在"存在未审核完的提现申请"这段时间窗口内会暂时性地不成立
 * （差额恰好等于当前处于冻结中、尚未审核完的总金额）——`freeze()`
 * 改了 `points` 但没记账，`settleFrozen()` 记账时改的却是
 * `points_froze` 而非 `points`（那笔 `points` 的减少早在 `freeze()`
 * 时就已经发生）。窗口关闭后（无论审核通过用 `settleFrozen()` 补记
 * 台账，还是驳回用 `unfreeze()` 把 `points` 加回来）恒等式重新成立。
 * 这是审慎的取舍，不是 bug：`points_log` 记录的是"确认发生的经济
 * 事件"，冻结/解冻只是同一用户账户内部两个列之间的托管转移，没有
 * 经济事件发生，本就不该有台账行。
 */
final class PointsLedgerService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
    ) {
    }

    /**
     * 记一笔积分变动。`$delta` 有符号：正数为增加，负数为扣减
     * （扣减时内部按绝对值做条件更新）。
     *
     * @return array{id: int, user_id: int, delta: int, balance_after: int, biz_type: string, biz_id: string, remark: string, created_at: string, idempotent_replay: bool}
     *
     * @throws ApiException points_biz_type_invalid / validation_failed / not_found / points_insufficient_balance
     */
    public function record(int $uid, string $bizType, string $idempotencyKey, int $delta, string $bizId = '', string $remark = ''): array
    {
        if (!PointsBizTypeRegistry::isKnown($bizType)) {
            throw new ApiException(ErrorCode::PointsBizTypeInvalid);
        }

        if ($delta === 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $fullKey = self::buildIdempotencyKey($bizType, $uid, $idempotencyKey);

        $existing = $this->findByIdempotencyKey($fullKey);
        if ($existing !== null) {
            return $this->format($existing, true);
        }

        try {
            $row = Db::transaction(function () use ($uid, $bizType, $bizId, $remark, $delta, $fullKey): array {
                if ($delta < 0) {
                    $amount   = -$delta;
                    $affected = Db::name('user')->where('id', $uid)->where('points', '>=', $amount)
                        ->update(['points' => Db::raw('points - ' . $amount)]);

                    if ($affected === 0) {
                        $userExists = Db::name('user')->where('id', $uid)->count() > 0;

                        throw new ApiException($userExists ? ErrorCode::PointsInsufficientBalance : ErrorCode::NotFound);
                    }
                } else {
                    $affected = Db::name('user')->where('id', $uid)
                        ->update(['points' => Db::raw('points + ' . $delta)]);

                    if ($affected === 0) {
                        throw new ApiException(ErrorCode::NotFound);
                    }
                }

                /** @var int|string|null $balance */
                $balance      = Db::name('user')->where('id', $uid)->value('points');
                $balanceAfter = (int) $balance;
                $now          = date('Y-m-d H:i:s');

                $id = Db::name('points_log')->insertGetId([
                    'user_id'         => $uid,
                    'peer_uid'        => 0,
                    'points'          => $delta,
                    'remarks'         => $remark,
                    'biz_type'        => $bizType,
                    'biz_id'          => $bizId,
                    'idempotency_key' => $fullKey,
                    'balance_after'   => $balanceAfter,
                    'created_at'      => $now,
                ]);

                return [
                    'id'            => (int) $id,
                    'user_id'       => $uid,
                    'points'        => $delta,
                    'balance_after' => $balanceAfter,
                    'biz_type'      => $bizType,
                    'biz_id'        => $bizId,
                    'remarks'       => $remark,
                    'created_at'    => $now,
                ];
            });
        } catch (DuplicateException) {
            // 并发竞态：另一个持有同一幂等键的请求在本次事务提交前后完成了
            // 整个流程（先到者拿到 user 行锁并提交、后到者的 UPDATE 排队等待，
            // 等到锁释放后继续跑到这里才撞上 uk_idempotency_key）。本次事务
            // 已经被 Db::transaction() 整体回滚（含刚刚试探性做的 points
            // 加减），真实生效的是先到者那一行，直接读出来当作本次调用的
            // 结果返回，语义与"提前查到已存在"完全一致。
            //
            // 阶段 19N 真并发验收实测发现（`ContentUnlockService::unlock()`
            // 把本方法嵌在自己的外层事务里调用时才会触发）：这里**必须**
            // 用锁定读（`FOR UPDATE`），不能用普通 `find()`。当调用方把
            // `record()` 嵌进自己更外层的事务时，本方法这次重查与刚才失败
            // 的写入共享同一个 REPEATABLE READ 一致性快照（嵌套事务走
            // SAVEPOINT，不开新事务，快照不刷新）——先赢的那一方在本次
            // 快照建立**之后**才提交，普通 `find()` 因为快照隔离看不见它，
            // 于是这里会读到 `null`，被误判成"竟然没有既有记录"而抛
            // `InternalError`。`FOR UPDATE` 在 InnoDB 下永远读最新一次
            // 提交的版本、不受本事务快照约束，才能正确看到先赢者已提交的行。
            $existing = $this->findByIdempotencyKey($fullKey, forUpdate: true);
            if ($existing !== null) {
                return $this->format($existing, true);
            }

            throw new ApiException(ErrorCode::InternalError);
        }

        return $this->format($row, false);
    }

    /**
     * 记一行**不动余额**的 0 积分流水：只为在会员的金币记录里留一条说明，`user.points` 不变，
     * `balance_after` 取当前余额。用于照 v10 `common/model/User.php:1714-1720`「邀请人数里程碑送 VIP」那行
     * `plog_points=0` 的记录，以及  秒杀到账说明行。`record()` 拒绝 `delta=0` 不变（真实变动必须非零），
     * 说明行只走这里。
     *
     * `$bizId` 与 `record()` 同义：存该说明行关联的业务对象 id；不传时保持旧的空串行为。
     * 幂等键语义同 `record()`：同一 (bizType, uid, idempotencyKey) 只写一行，重复调用原样返回那一行。
     *
     * @return array{id: int, user_id: int, delta: int, balance_after: int, biz_type: string, biz_id: string, remark: string, created_at: string, idempotent_replay: bool}
     *
     * @throws ApiException points_biz_type_invalid / not_found
     */
    public function recordNote(int $uid, string $bizType, string $idempotencyKey, string $remark, string $bizId = ''): array
    {
        if (!PointsBizTypeRegistry::isKnown($bizType)) {
            throw new ApiException(ErrorCode::PointsBizTypeInvalid);
        }

        $fullKey  = self::buildIdempotencyKey($bizType, $uid, $idempotencyKey);
        $existing = $this->findByIdempotencyKey($fullKey);
        if ($existing !== null) {
            return $this->format($existing, true);
        }

        /** @var int|string|null $balance */
        $balance = Db::name('user')->where('id', $uid)->value('points');
        if ($balance === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $row = [
            'user_id'         => $uid,
            'peer_uid'        => 0,
            'points'          => 0,
            'remarks'         => $remark,
            'biz_type'        => $bizType,
            'biz_id'          => $bizId,
            'idempotency_key' => $fullKey,
            'balance_after'   => (int) $balance,
            'created_at'      => date('Y-m-d H:i:s'),
        ];
        try {
            $row['id'] = (int) Db::name('points_log')->insertGetId($row);
        } catch (DuplicateException) {
            // 并发撞上同一幂等键：读出先到者那一行（锁定读的理由同 record()）。
            $existing = $this->findByIdempotencyKey($fullKey, forUpdate: true);
            if ($existing !== null) {
                return $this->format($existing, true);
            }

            throw new ApiException(ErrorCode::InternalError);
        }

        return $this->format($row, false);
    }

    /**
     * 冻结积分（阶段 11「会员变现」计划任务包 11E「积分商城 + 提现」，
     * `CashService::apply()` 提现申请提交时调用）：`user.points -=
     * amount`，`user.points_froze += amount`，同一事务内此消彼长，
     * **不写 `points_log`**（尚未真正花费，只是转入托管——见类文档
     * 「冻结/解冻」小节）。
     *
     * 条件更新防超扣：`WHERE id=? AND points>=amount`，受影响 0 行且
     * 账号存在时视为余额不足。
     *
     * @throws ApiException validation_failed / points_insufficient_balance / not_found
     */
    public function freeze(int $uid, int $amount): void
    {
        if ($amount <= 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        Db::transaction(function () use ($uid, $amount): void {
            $affected = Db::name('user')->where('id', $uid)->where('points', '>=', $amount)
                ->update([
                    'points'       => Db::raw('points - ' . $amount),
                    'points_froze' => Db::raw('points_froze + ' . $amount),
                ]);

            if ($affected === 0) {
                $userExists = Db::name('user')->where('id', $uid)->count() > 0;

                throw new ApiException($userExists ? ErrorCode::PointsInsufficientBalance : ErrorCode::NotFound);
            }
        });
    }

    /**
     * 解冻积分（11E，`CashService::reject()` 提现被驳回时调用）：
     * `freeze()` 的反向操作，`user.points_froze -= amount`、
     * `user.points += amount`，**不写 `points_log`**（钱原样退回，
     * 没有发生经济事件）。
     *
     * 条件更新防超扣：`WHERE id=? AND points_froze>=amount`。调用方
     * 负责保证 `amount` 不超过当初冻结的值——`CashService` 用
     * `cash.points` 列本身作为这个上限，不需要在这里重复校验。
     *
     * @throws ApiException validation_failed / internal_error
     */
    public function unfreeze(int $uid, int $amount): void
    {
        if ($amount <= 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        Db::transaction(function () use ($uid, $amount): void {
            $affected = Db::name('user')->where('id', $uid)->where('points_froze', '>=', $amount)
                ->update([
                    'points_froze' => Db::raw('points_froze - ' . $amount),
                    'points'       => Db::raw('points + ' . $amount),
                ]);

            if ($affected === 0) {
                // 调用方（`CashService`）已经用 `cash.status` 的条件更新
                // 保证同一笔提现只会被驳回一次，理论上不会跑到这里；
                // 真的发生只可能是数据不一致，按内部错误处理。
                throw new ApiException(ErrorCode::InternalError);
            }
        });
    }

    /**
     * 结算冻结积分（11E，`CashService::approve()` 提现审核通过时调用）：
     * `user.points_froze -= amount`，这才是真正的"花掉"——同一事务内
     * 写一行 `points_log`（`delta` 为负，`balance_after` 是结算后的
     * `user.points` 快照，本操作不改 `points` 列，快照值等于结算前）。
     *
     * 幂等：同 `record()`，`idempotencyKey` 拼 `{bizType}:{uid}:{...}`
     * 写唯一索引，重复调用直接返回既有那笔的结果。
     *
     * 条件更新防超扣：`WHERE id=? AND points_froze>=amount`。
     *
     * @return array{id: int, user_id: int, delta: int, balance_after: int, biz_type: string, biz_id: string, remark: string, created_at: string, idempotent_replay: bool}
     *
     * @throws ApiException points_biz_type_invalid / validation_failed / internal_error
     */
    public function settleFrozen(int $uid, string $bizType, string $idempotencyKey, int $amount, string $bizId = '', string $remark = ''): array
    {
        if (!PointsBizTypeRegistry::isKnown($bizType)) {
            throw new ApiException(ErrorCode::PointsBizTypeInvalid);
        }

        if ($amount <= 0) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $fullKey = self::buildIdempotencyKey($bizType, $uid, $idempotencyKey);

        $existing = $this->findByIdempotencyKey($fullKey);
        if ($existing !== null) {
            return $this->format($existing, true);
        }

        try {
            $row = Db::transaction(function () use ($uid, $bizType, $bizId, $remark, $amount, $fullKey): array {
                $affected = Db::name('user')->where('id', $uid)->where('points_froze', '>=', $amount)
                    ->update(['points_froze' => Db::raw('points_froze - ' . $amount)]);

                if ($affected === 0) {
                    // 调用方（`CashService`）已经用 `cash.status` 的条件
                    // 更新保证同一笔提现只会被通过一次，且冻结时已经校验
                    // 过余额充足，理论上不会跑到这里；真的发生只可能是
                    // 数据不一致，按内部错误处理。
                    throw new ApiException(ErrorCode::InternalError);
                }

                /** @var int|string|null $balance */
                $balance      = Db::name('user')->where('id', $uid)->value('points');
                $balanceAfter = (int) $balance;
                $now          = date('Y-m-d H:i:s');

                $id = Db::name('points_log')->insertGetId([
                    'user_id'         => $uid,
                    'peer_uid'        => 0,
                    'points'          => -$amount,
                    'remarks'         => $remark,
                    'biz_type'        => $bizType,
                    'biz_id'          => $bizId,
                    'idempotency_key' => $fullKey,
                    'balance_after'   => $balanceAfter,
                    'created_at'      => $now,
                ]);

                return [
                    'id'            => (int) $id,
                    'user_id'       => $uid,
                    'points'        => -$amount,
                    'balance_after' => $balanceAfter,
                    'biz_type'      => $bizType,
                    'biz_id'        => $bizId,
                    'remarks'       => $remark,
                    'created_at'    => $now,
                ];
            });
        } catch (DuplicateException) {
            // 并发竞态，语义同 record() 的同名分支：本次事务已整体回滚，
            // 真实生效的是先到者那一行，直接读出来当结果返回。必须用锁定读
            // （`FOR UPDATE`），理由同 record() 该分支的注释——调用方若把
            // 本方法嵌在自己的外层事务里，普通 find() 会被同一份 REPEATABLE
            // READ 快照挡住，看不到先赢者刚提交的行。
            $existing = $this->findByIdempotencyKey($fullKey, forUpdate: true);
            if ($existing !== null) {
                return $this->format($existing, true);
            }

            throw new ApiException(ErrorCode::InternalError);
        }

        return $this->format($row, false);
    }

    /**
     * `POST /admin/users/:id/points/adjust`：后台人工调账，限频 + 单次上限，
     * 落台账、`biz_id` 记操作管理员 id。
     *
     * @return array{id: int, user_id: int, delta: int, balance_after: int, biz_type: string, biz_id: string, remark: string, created_at: string, idempotent_replay: bool}
     *
     * @throws ApiException too_many_requests / validation_failed / not_found / points_insufficient_balance
     */
    public function adminAdjust(int $adminId, int $targetUserId, int $delta, string $remark, string $idempotencyKey): array
    {
        $cfg = $this->configService->get('points');

        $this->rateLimiter->assert(
            'points_admin_adjust',
            'admin:' . $adminId,
            (int) $cfg['admin_adjust_rate_max'],
            (int) $cfg['admin_adjust_rate_window'],
        );

        if ($delta === 0 || abs($delta) > (int) $cfg['admin_adjust_max']) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $this->record($targetUserId, PointsBizTypeRegistry::ADMIN_ADJUST, $idempotencyKey, $delta, (string) $adminId, $remark);
    }

    /**
     * `GET /api/user/points` 当前余额。
     *
     * @throws ApiException not_found
     */
    public function balance(int $uid): int
    {
        /** @var int|string|null $points */
        $points = Db::name('user')->where('id', $uid)->value('points');
        if ($points === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return (int) $points;
    }

    /**
     * @param array<string, mixed> $filters 可含 biz_type / start_date / end_date
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function myLedger(int $uid, array $filters, int $page, int $perPage): array
    {
        return $this->queryLedger(array_merge($filters, ['user_id' => $uid]), $page, $perPage);
    }

    /**
     * `DELETE /admin/points/ledger`：
     * 按 `ids` 或全部（`null`）物理删除任意会员的积分流水。**只删流水行，不改任何会员余额**（v10 同样
     * 直接 `delete`，不回滚积分）。不存在的 id 忽略，返回实际删除行数。
     *
     * @param array<int, int>|null $ids
     */
    public function adminDeleteLedger(?array $ids): int
    {
        return BatchDeleteTarget::delete('points_log', $ids);
    }

    /**
     * `DELETE /api/user/points/ledger`：
     * 会员删除自己的积分流水。`where` 恒带 `user_id=本人`，他人的 id 不会被删（v10 同样静默忽略，
     * 不报错，`deleted` 不计入）；`ids` 为 null 即清空本人全部流水。只删流水行，不改余额。
     *
     * @param array<int, int>|null $ids
     */
    public function deleteOwnLedger(int $userId, ?array $ids): int
    {
        return BatchDeleteTarget::delete('points_log', $ids, ['user_id' => $userId]);
    }

    /**
     * `GET /admin/points/ledger`（全站）与 `GET /admin/users/:id/points/ledger`
     * （单个会员，`$filters['user_id']` 由控制器传入）共用。
     *
     * @param array<string, mixed> $filters 可含 user_id / biz_type / start_date / end_date
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function adminLedger(array $filters, int $page, int $perPage): array
    {
        return $this->queryLedger($filters, $page, $perPage, true);
    }

    /**
     * @param array<string, mixed> $filters `biz_type` 可以是单个字符串（既有用法，
     *                                       管理端筛选一个业务类型），也可以是一个
     *                                       字符串数组（阶段 19L「v10 旧入口兼容」
     *                                       计划批次四返工新增，供 `LegacyUserService::
     *                                       getPlog()` 的 `filter=income|expense` 用——
     *                                       v10 该筛选是"落在一组 `plog_type` 数字码
     *                                       上"，对应到 v11 是一组 `biz_type`，不是
     *                                       单个值，向下兼容：原有传字符串的调用方
     *                                       不受影响）
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    private function queryLedger(array $filters, int $page, int $perPage, bool $admin = false): array
    {
        $this->assertDateRange($filters);

        /** @var \think\db\Query $builder */
        $builder = Db::name('points_log');

        if (array_key_exists('user_id', $filters)) {
            $builder->where('user_id', (int) $filters['user_id']);
        }
        if (array_key_exists('biz_type', $filters) && $filters['biz_type'] !== '') {
            if (is_array($filters['biz_type'])) {
                $builder->whereIn('biz_type', array_map('strval', $filters['biz_type']));
            } else {
                $builder->where('biz_type', (string) $filters['biz_type']);
            }
        }
        if (array_key_exists('start_date', $filters)) {
            $builder->where('created_at', '>=', $filters['start_date'] . ' 00:00:00');
        }
        if (array_key_exists('end_date', $filters)) {
            $builder->where('created_at', '<=', $filters['end_date'] . ' 23:59:59');
        }
        // ：分销层级（v10 `plog_type` 4/5/6 = 一/二/三级），v11 合成了 `invite_commission`，按层级拆回
        if (array_key_exists('commission_level', $filters)) {
            InviteCommissionService::whereCommissionLevel($builder, (int) $filters['commission_level']);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        $items = array_map(self::formatRow(...), $rows);
        if ($admin) {
            // ：后台列表带会员名（v10 `common/model/Plog.php::listData()`）与分销层级
            foreach ($rows as $i => $row) {
                $items[$i]['commission_level'] = InviteCommissionService::commissionLevelOf($row);
            }
            $items = AdminUserDisplay::attach($items, 'user_id', 'user_name');
        }

        return [
            'items'    => $items,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `start_date`/`end_date` 必须同时出现或同时缺省；同时出现时区间不得
     * 倒置、跨度不得超过 `config.points.query_range_max_days`——防止一次
     * 查询扫描过大的时间跨度（`points_log` 只有 `(user_id, created_at)`/
     * `(biz_type, created_at)` 两个复合索引，无上限的时间范围等于全表扫）。
     *
     * @param array<string, mixed> $filters
     *
     * @throws ApiException validation_failed
     */
    private function assertDateRange(array $filters): void
    {
        $hasStart = array_key_exists('start_date', $filters);
        $hasEnd   = array_key_exists('end_date', $filters);

        if ($hasStart !== $hasEnd) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!$hasStart) {
            return;
        }

        try {
            $start = new DateTimeImmutable((string) $filters['start_date'] . ' 00:00:00');
            $end   = new DateTimeImmutable((string) $filters['end_date'] . ' 23:59:59');
        } catch (Exception) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($end < $start) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $maxDays  = (int) $this->configService->get('points')['query_range_max_days'];
        $spanDays = (int) floor(($end->getTimestamp() - $start->getTimestamp()) / 86400) + 1;

        if ($spanDays > $maxDays) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    /**
     * 幂等预检（阶段 19W「后台运营补齐（二）」计划返工第 2 项新增，供
     * `GroupUpgradeService::upgrade()` 用券路径调用）：只读判断某个
     * `bizType`+`idempotencyKey` 是否已经有过一次成功的 `record()`——
     * 调用方据此决定要不要在 `record()` 之前先跑一遍"有副作用"的前置
     * 校验（例如核销优惠券）：如果本次调用注定会被 `record()` 判定为
     * 重放（`idempotent_replay=true`，届时传给 `record()` 的 `$delta`
     * 会被直接忽略，见类文档「幂等」一节），就不该再校验一遍优惠券
     * 适用性——优惠券在原始那次调用里已经核销过了，重放请求不该因为
     * "券已使用"报错，否则就打破了幂等语义（客户端重试一个已经成功
     * 过的请求，不应该变成失败）。
     *
     * 只做只读 `find()`，不加锁——即使存在极小的竞态窗口（两个真正
     * 并发、而非重放的请求都读到"尚未存在"），写入阶段仍有兜底：
     * `record()` 内部的唯一索引与 `CouponService::markConsumed()` 的
     * 条件更新会让其中一个失败，不会出现"同一张券被扣两次积分"的
     * 结果。
     */
    public function isReplay(string $bizType, int $uid, string $idempotencyKey): bool
    {
        $fullKey = self::buildIdempotencyKey($bizType, $uid, $idempotencyKey);

        return $this->findByIdempotencyKey($fullKey) !== null;
    }

    private static function buildIdempotencyKey(string $bizType, int $uid, string $idempotencyKey): string
    {
        return $bizType . ':' . $uid . ':' . $idempotencyKey;
    }

    /**
     * @param bool $forUpdate 阶段 19N：锁定读（`SELECT ... FOR UPDATE`）。
     *                        `record()`/`settleFrozen()` 的 `DuplicateException`
     *                        catch 分支重查既有记录时必须传 `true`——本方法
     *                        被嵌在调用方自己的外层事务里调用时，普通 `find()`
     *                        与刚才失败的写入共享同一个 REPEATABLE READ 快照，
     *                        看不到并发赢家在本次快照建立之后才提交的行（`FOR
     *                        UPDATE` 在 InnoDB 下永远读最新一次提交的版本，
     *                        不受本事务快照约束）；两处方法调用前**没有**同一个
     *                        外层事务包裹时的早退检查仍用普通读（`false`，
     *                        默认值），没必要为一次乐观的提前查询加锁。
     *
     * @return array<string, mixed>|null
     */
    private function findByIdempotencyKey(string $fullKey, bool $forUpdate = false): ?array
    {
        $query = Db::name('points_log')->where('idempotency_key', $fullKey);
        if ($forUpdate) {
            $query = $query->lock(true);
        }

        /** @var array<string, mixed>|null $row */
        $row = $query->find();

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: int, user_id: int, delta: int, balance_after: int, biz_type: string, biz_id: string, remark: string, created_at: string, idempotent_replay: bool}
     */
    private function format(array $row, bool $idempotentReplay): array
    {
        return [
            'id'                => (int) $row['id'],
            'user_id'           => (int) $row['user_id'],
            'delta'             => (int) $row['points'],
            'balance_after'     => (int) $row['balance_after'],
            'biz_type'          => (string) $row['biz_type'],
            'biz_id'            => (string) $row['biz_id'],
            'remark'            => (string) $row['remarks'],
            'created_at'        => (string) $row['created_at'],
            'idempotent_replay' => $idempotentReplay,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatRow(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'user_id'       => (int) $row['user_id'],
            'delta'         => (int) $row['points'],
            'balance_after' => (int) $row['balance_after'],
            'biz_type'      => (string) $row['biz_type'],
            'biz_id'        => (string) $row['biz_id'],
            'remark'        => (string) $row['remarks'],
            'created_at'    => (string) $row['created_at'],
        ];
    }
}
