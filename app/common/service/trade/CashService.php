<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use app\common\service\user\AdminUserDisplay;
use think\facade\Db;

/**
 * 提现（阶段 11「会员变现」计划任务包 11E「积分商城 + 提现」）。控制器
 * `app\api\controller\Cash`（申请/自查）与
 * `app\admin\controller\Cash`（审核）只做入参校验与出参，业务规则全部
 * 在本类。**不接支付出款网关**（v11 取舍 9），打款线下完成，本类只管
 * 状态机与积分冻结/解冻/结算。
 *
 * **审核链路是状态机**，`cash.status`：0=待审核 1=已打款 2=已驳回
 * 3=已撤销（阶段 19「运维支撑与合规收尾」计划任务包 19U 新增——会员
 * 自行撤销待审核申请，见 {@see self::cancel()}）。
 * `approve()`/`reject()`/`cancel()` 都以 `WHERE ... AND status=0` 条件
 * 更新打头，受影响 0 行视为"已经被审核过/已撤销"，422 `cash_not_pending`
 * ——同一笔提现不可能被处理两次：并发下任意两个请求（审核通过/驳回/
 * 会员自行撤销的任意组合）只有一个能把 0 行改成受影响 1 行，另一个必然
 * 拿到 `cash_not_pending`，也就不会重复调用
 * `PointsLedgerService::settleFrozen()`/`unfreeze()`，不可能重复出账。
 *
 * **冻结/解冻/结算全部走 `PointsLedgerService` 的对应方法**（11A 审核
 * 裁定 + 11E 落地）：`apply()` 用 `freeze()`，`reject()` 用
 * `unfreeze()`，`approve()` 用 `settleFrozen()`——本类自己不直接改
 * `user.points`/`user.points_froze` 任何一列。
 *
 * **`cash.audited_by`**（独立审核 P2-1 返工新增）：审核管理员 id，与
 * `status`/`audited_at` 写在同一条条件更新里（不拆成两条 SQL，否则会
 * 在中间开出新的竞态窗口）。资金出口必须留经手人记录，属于真实审计
 * 需求；只在后台侧响应暴露，不下发给会员本人。
 */
final class CashService
{
    public function __construct(
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * `POST /api/cash/apply`：提交提现申请，同一事务内冻结积分 + 落
     * `cash` 行（`status=0`，待审核）。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException cash_disabled / cash_amount_below_min / points_insufficient_balance
     */
    public function apply(int $userId, int $points, string $bankName, string $bankNo, string $payeeName, ?float $requestedMoney = null): array
    {
        $cfg = $this->configService->get('cash');

        if (!(bool) $cfg['cash_status']) {
            throw new ApiException(ErrorCode::CashDisabled);
        }

        $ratio    = (int) $cfg['cash_ratio'];
        $minRaw   = $cfg['cash_min'];
        $minCents = is_int($minRaw) || is_float($minRaw) || is_string($minRaw) ? YuanAmount::toCents($minRaw) : 0;
        if ($requestedMoney !== null) {
            $scaled = YuanAmount::toCents($requestedMoney) * $ratio;
            if ($minCents > 0 && $scaled < $minCents) {
                throw new ApiException(ErrorCode::CashAmountBelowMin);
            }
        } elseif ($minCents > 0 && YuanAmount::toCents($points) < $minCents) {
            throw new ApiException(ErrorCode::CashAmountBelowMin);
        }

        // 独立审核 P2-3 返工：向下取整到分，不用 round()。`cash_ratio`
        // 配成不能整除 `points` 的值时，四舍五入可能让站长线下打款的
        // 参考金额比该给的更多（平台吃亏）；向下取整保证平台不会多付，
        // 亚分级的零头由平台留存。用整数乘除算到"分"再换算，不用浮点
        // 运算，避免浮点表示误差影响 `intdiv()` 的取整方向。
        // `$requestedMoney`：v10 兼容入口按会员填写的金额落库（v10 `cash_money` 存填写值，`cash_points` 存
        // `intval(金额 * 比例)`，二者可差不足 1 积分的零头）；原生入口不传，按积分反算并向下取整到分。
        $money = $requestedMoney !== null
            ? round($requestedMoney, 2)
            : intdiv($points * 100, (int) $cfg['cash_ratio']) / 100;

        $row = Db::transaction(function () use ($userId, $points, $money, $bankName, $bankNo, $payeeName): array {
            $this->pointsLedgerService->freeze($userId, $points);

            $id = (int) Db::name('cash')->insertGetId([
                'user_id'    => $userId,
                'status'     => 0,
                'points'     => $points,
                'money'      => $money,
                'bank_name'  => $bankName,
                'bank_no'    => $bankNo,
                'payee_name' => $payeeName,
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            /** @var array<string, mixed> $saved */
            $saved = Db::name('cash')->where('id', $id)->find();

            return $saved;
        });

        return self::format($row);
    }

    /**
     * v10 兼容入口（`api.php/cash/create`）专用：v10 申请单位是**金额（元）**，积分数由
     * 服务端换算（`intval(money * cash_ratio)`，向零取整，同 v10 `Cash::saveData()`），
     * 换算后原样交给 {@see self::apply()}——开关、下限、余额判断、冻结与落库全部复用
     * `apply()`，本方法不另写任何金额规则。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException cash_disabled / cash_amount_below_min / points_insufficient_balance
     */
    public function applyByMoney(int $userId, float $money, string $bankName, string $bankNo, string $payeeName): array
    {
        $ratio  = (int) $this->configService->get('cash')['cash_ratio'];
        $scaled = $money * $ratio;
        $points = $scaled >= (float) PHP_INT_MAX ? PHP_INT_MAX : (int) $scaled;

        return $this->apply($userId, $points, $bankName, $bankNo, $payeeName, $money);
    }

    /**
     * v10 兼容入口（`api.php/cash/get_config`）专用：开关、最低提现积分数、兑换比例
     * （1 元 = `ratio` 积分）。只含这三项，收款账号等一律不涉及。
     *
     * @return array{status: bool, min_points: int|string, ratio: int}
     */
    public function legacyConfig(): array
    {
        $cfg = $this->configService->get('cash');
        $min = $cfg['cash_min'];

        return [
            'status'     => (bool) $cfg['cash_status'],
            'min_points' => is_int($min) || is_float($min) || is_string($min) ? $this->configService->decimalValue($min) : 0,
            'ratio'      => (int) $cfg['cash_ratio'],
        ];
    }

    /**
     * 默认主题 `/user/cash` 页：
     * 说明区的比例、最低额（`cash_min` 在 v11 是积分口径，另给折合金额 `min_money` 供页面照 v10 按「元」显示）、
     * 会员可用/冻结积分及折合金额，以及本人申请记录（`id desc`，分页）。
     *
     * @return array{ratio: int, min_points: int|string, min_money: string, points: int, points_froze: int,
     *     points_money: string, froze_money: string, list: array<int, array<string, mixed>>, page: int, limit: int,
     *     total: int, pagecount: int}
     */
    public function pageData(int $userId, int $page, int $limit): array
    {
        $cfg   = $this->legacyConfig();
        $ratio = max(1, $cfg['ratio']);
        /** @var array{points: int|string, points_froze: int|string}|null $user */
        $user   = Db::name('user')->where('id', $userId)->field(['points', 'points_froze'])->find();
        $points = (int) ($user['points'] ?? 0);
        $froze  = (int) ($user['points_froze'] ?? 0);
        $list   = $this->listOwn($userId, $page, $limit);

        return [
            'ratio'        => $ratio,
            'min_points'   => $cfg['min_points'],
            'min_money'    => self::moneyOf((float) $cfg['min_points'], $ratio),
            'points'       => $points,
            'points_froze' => $froze,
            'points_money' => self::moneyOf($points, $ratio),
            'froze_money'  => self::moneyOf($froze, $ratio),
            'list'         => $list['items'],
            'page'         => $page,
            'limit'        => $limit,
            'total'        => $list['total'],
            'pagecount'    => (int) ceil($list['total'] / $limit),
        ];
    }

    /** 积分折合金额（元），去掉末尾无意义的 0（v10 模板直接输出除法结果）。 */
    private static function moneyOf(float|int $points, int $ratio): string
    {
        return rtrim(rtrim(number_format($points / $ratio, 2, '.', ''), '0'), '.');
    }

    /**
     * v10 兼容入口（`get_list`）专用：本人提现**原始行**（附 `user_name`），按 id 倒序。
     * 已撤销（`status=3`，v10 `del` 对应的删除效果）不可见。
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function legacyListOwn(int $userId, ?int $status, int $page, int $limit): array
    {
        $builder = Db::name('cash')->where('user_id', $userId)->where('status', '<>', 3);
        if ($status !== null) {
            $builder->where('status', $status);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $limit)->select()->toArray();

        $userName = (string) Db::name('user')->where('id', $userId)->value('name');
        foreach ($rows as &$row) {
            $row['user_name'] = $userName;
        }
        unset($row);

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * v10 兼容入口（`get_detail`）专用：本人的一条提现**原始行**；不存在、不是本人的、
     * 已撤销的一律 `null`（v10 `where cash_id AND user_id` 同样不区分）。
     *
     * @return array<string, mixed>|null
     */
    public function legacyFindOwn(int $userId, int $id): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('cash')->where('id', $id)->where('user_id', $userId)->where('status', '<>', 3)->find();

        return $row;
    }

    /**
     * v10 兼容入口（`del`）专用，逐字照 v10 `Cash::delData()`：本人**任意状态**的记录物理删除（`ids` 为
     * null 表示全部），仅待审核（`status=0`）的记录同时把冻结积分退回可用。
     *
     * 每条记录一个事务：待审核分支用 `DELETE ... WHERE status=0` 的受影响行数决定要不要退款——与后台
     * 审核（`WHERE status=0` 条件更新）互斥，只有一方能拿到这条待审核记录，不会「审核结算了又退款」或
     * 「退款了又结算」；审核先赢时，第二条 `DELETE`（`status<>0`）只删记录、不动资金。v10 用「读用户积分再
     * 写回」退款，并发下可能丢更新，这里改为条件更新（非并发下结果相同）。
     *
     * @param array<int, int>|null $ids
     *
     * @return int 被删除的记录条数
     */
    public function legacyDelete(int $userId, ?array $ids): int
    {
        return $this->deleteRows($userId, $ids);
    }

    /**
     * 后台删除提现记录：任意会员、
     * 任意状态的记录物理删除（`ids` 为 null 表示全部），仅待审核（`status=0`）的记录同时把该会员的冻结积分
     * 退回可用。退款与并发语义同 {@see self::legacyDelete()}（共用 `deleteRows()`）。
     *
     * @param array<int, int>|null $ids
     *
     * @return int 被删除的记录条数
     */
    public function adminDelete(?array $ids): int
    {
        return $this->deleteRows(null, $ids);
    }

    /**
     * @param array<int, int>|null $ids
     */
    private function deleteRows(?int $onlyUserId, ?array $ids): int
    {
        $builder = Db::name('cash');
        if ($onlyUserId !== null) {
            $builder->where('user_id', $onlyUserId);
        }
        if ($ids !== null) {
            $builder->whereIn('id', $ids);
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows    = $builder->field(['id', 'user_id', 'points'])->order('id', 'asc')->select()->toArray();
        $deleted = 0;

        foreach ($rows as $row) {
            $id     = (int) $row['id'];
            $userId = (int) $row['user_id'];

            $deleted += Db::transaction(function () use ($userId, $id, $row): int {
                $pending = Db::name('cash')->where('id', $id)->where('user_id', $userId)->where('status', 0)->delete();
                if ($pending > 0) {
                    $this->pointsLedgerService->unfreeze($userId, (int) $row['points']);

                    return 1;
                }

                return (int) Db::name('cash')->where('id', $id)->where('user_id', $userId)->where('status', '<>', 0)->delete();
            });
        }

        return $deleted;
    }

    /**
     * `GET /api/cash`：本人提现申请列表。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listOwn(int $userId, int $page, int $perPage): array
    {
        $builder = Db::name('cash')->where('user_id', $userId);
        $total   = (clone $builder)->count();
        $rows    = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map(self::format(...), $rows), 'total' => $total];
    }

    /**
     * `GET /api/cash/{id}`：本人提现申请查询，越权访问一律 404。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function showOwn(int $userId, int $id): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('cash')->where('id', $id)->where('user_id', $userId)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return self::format($row);
    }

    /**
     * @param array<string, mixed> $filters 可含 status / user_id / keyword（银行账号模糊）
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function adminList(array $filters, int $page, int $perPage): array
    {
        $builder = Db::name('cash');
        if (array_key_exists('status', $filters)) {
            $builder->where('status', (int) $filters['status']);
        }
        if (array_key_exists('user_id', $filters)) {
            $builder->where('user_id', (int) $filters['user_id']);
        }
        if (array_key_exists('keyword', $filters) && (string) $filters['keyword'] !== '') {
            // ：v10 `admin/controller/Cash.php:24-27` 的 `cash_bank_no LIKE %wd%`
            $builder->whereLike('bank_no', '%' . addcslashes((string) $filters['keyword'], '%_\\') . '%');
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        // ：带会员名（v10 `common/model/Cash.php::listData()`）
        $items = array_map(static fn (array $row): array => self::format($row, forAdmin: true), $rows);

        return ['items' => AdminUserDisplay::attach($items, 'user_id', 'user_name'), 'total' => $total];
    }

    /**
     * `POST /admin/cash/approve`：逐条走
     * {@see self::approve()}——每条独立事务、条件更新 `status=0`，已处理 / 不存在的跳过计入 `skipped`，不影响其它条。
     * v10 `Cash::auditData()` 的更新语句用的是整批条件、不判是否待审核，重复审核会重复扣冻结积分；这里不照搬（偏离类 3）。
     *
     * @param array<int, int> $ids
     *
     * @return array{approved: array<int, int>, skipped: array<int, int>}
     */
    public function approveMany(array $ids, int $adminId): array
    {
        $approved = [];
        $skipped  = [];
        foreach (array_values(array_unique($ids)) as $id) {
            try {
                $this->approve($id, $adminId);
                $approved[] = $id;
            } catch (ApiException $e) {
                if (!in_array($e->code(), [ErrorCode::NotFound, ErrorCode::CashNotPending], true)) {
                    throw $e;
                }
                $skipped[] = $id;
            }
        }

        return ['approved' => $approved, 'skipped' => $skipped];
    }

    /**
     * `POST /admin/cash/{id}/approve`：审核通过，结算冻结积分并记台账。
     *
     * @param int $adminId 当前管理员 id（0=未知，理论不应发生，路由已挂
     *                      `AdminAuth` 中间件），落库到 `cash.audited_by`
     *
     * @throws ApiException not_found / cash_not_pending
     *
     * @return array<string, mixed>
     */
    public function approve(int $id, int $adminId): array
    {
        /** @var array<string, mixed>|null $cash */
        $cash = Db::name('cash')->where('id', $id)->find();
        if ($cash === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $saved = Db::transaction(function () use ($id, $cash, $adminId): array {
            // `audited_by` 必须和 `status`/`audited_at` 在同一条 UPDATE
            // 里一起写（不能拆成两条 SQL）：条件更新的原子性正是靠这一条
            // 语句同时判断 WHERE 和落地写入，拆成两条会在中间开出新的
            // 竞态窗口。
            $affected = Db::name('cash')->where('id', $id)->where('status', 0)
                ->update(['status' => 1, 'audited_at' => date('Y-m-d H:i:s'), 'audited_by' => $adminId]);

            if ($affected === 0) {
                throw new ApiException(ErrorCode::CashNotPending);
            }

            $this->pointsLedgerService->settleFrozen(
                (int) $cash['user_id'],
                PointsBizTypeRegistry::CASH_WITHDRAW,
                'cash:' . $id,
                (int) $cash['points'],
                (string) $id,
                '提现打款',
            );

            /** @var array<string, mixed> $row */
            $row = Db::name('cash')->where('id', $id)->find();

            return $row;
        });

        return self::format($saved, forAdmin: true);
    }

    /**
     * `POST /api/cash/{id}/cancel`：会员自行撤销待审核的提现申请（阶段 19
     * 「运维支撑与合规收尾」计划任务包 19U， P2-14「提现记录自行撤销」——v10 `User::cash_del()`
     * 是直接物理删除记录；本方法改为状态机流转（`status: 0 -> 3`）+ 解冻
     * 积分，不删行，理由：`cash` 是资金台账，删除会让"这笔积分冻结过又
     * 解冻了"这段历史凭空消失，与 `PointsLedgerService` 全程记流水、
     * `plog_del`/`ulog_del` 之类物理删除不下放到 v11 财务相关表的既定口径
     * 一致（本次总表评审新拍板，见交付报告「与 v10 差异」）。
     *
     * 只能撤销**自己的、仍处于待审核（status=0）** 的申请：越权访问一律
     * 404（不区分"存在但不是你的"与"不存在"，同 `showOwn()` 既定口径）；
     * 已经被审核/驳回/撤销过的 422 `cash_not_pending`。解冻走
     * `PointsLedgerService::unfreeze()`——同 `reject()`，原样退回、不留
     * 积分台账（这笔积分从未真正花出去，只是短暂冻结）。
     *
     * @throws ApiException not_found / cash_not_pending
     *
     * @return array<string, mixed>
     */
    public function cancel(int $userId, int $id): array
    {
        /** @var array<string, mixed>|null $cash */
        $cash = Db::name('cash')->where('id', $id)->where('user_id', $userId)->find();
        if ($cash === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $saved = Db::transaction(function () use ($id, $userId, $cash): array {
            $affected = Db::name('cash')->where('id', $id)->where('user_id', $userId)->where('status', 0)
                ->update(['status' => 3, 'audited_at' => date('Y-m-d H:i:s')]);

            if ($affected === 0) {
                throw new ApiException(ErrorCode::CashNotPending);
            }

            $this->pointsLedgerService->unfreeze($userId, (int) $cash['points']);

            /** @var array<string, mixed> $row */
            $row = Db::name('cash')->where('id', $id)->find();

            return $row;
        });

        return self::format($saved);
    }

    /**
     * `POST /admin/cash/{id}/reject`：驳回，解冻积分（原样退回，不留
     * 台账）。
     *
     * @param int $adminId 当前管理员 id，落库到 `cash.audited_by`
     *
     * @throws ApiException not_found / cash_not_pending
     *
     * @return array<string, mixed>
     */
    public function reject(int $id, int $adminId): array
    {
        /** @var array<string, mixed>|null $cash */
        $cash = Db::name('cash')->where('id', $id)->find();
        if ($cash === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $saved = Db::transaction(function () use ($id, $cash, $adminId): array {
            // 同上：`audited_by` 与 `status`/`audited_at` 必须是同一条
            // UPDATE。
            $affected = Db::name('cash')->where('id', $id)->where('status', 0)
                ->update(['status' => 2, 'audited_at' => date('Y-m-d H:i:s'), 'audited_by' => $adminId]);

            if ($affected === 0) {
                throw new ApiException(ErrorCode::CashNotPending);
            }

            $this->pointsLedgerService->unfreeze((int) $cash['user_id'], (int) $cash['points']);

            /** @var array<string, mixed> $row */
            $row = Db::name('cash')->where('id', $id)->find();

            return $row;
        });

        return self::format($saved, forAdmin: true);
    }

    /**
     * `audited_by`（审核管理员 id）只在后台侧（`adminList()`/`approve()`/
     * `reject()`）暴露，会员侧（`apply()`/`listOwn()`/`showOwn()`）不
     * 暴露——审核经手人是站内管理信息，与会员本人的提现进度无关。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function format(array $row, bool $forAdmin = false): array
    {
        $formatted = [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'status'     => (int) $row['status'],
            'points'     => (int) $row['points'],
            'money'      => (string) $row['money'],
            'bank_name'  => (string) $row['bank_name'],
            'bank_no'    => (string) $row['bank_no'],
            'payee_name' => (string) $row['payee_name'],
            'audited_at' => $row['audited_at'] ?? null,
            'created_at' => (string) $row['created_at'],
        ];

        if ($forAdmin) {
            $formatted['audited_by'] = (int) ($row['audited_by'] ?? 0);
        }

        return $formatted;
    }
}
