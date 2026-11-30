<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use think\db\BaseQuery;
use think\facade\Db;
use Throwable;

/**
 * 三级消费分佣（阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-2，设计
 * 文档第 4.4 节，对应 v10 `user.reward_status`/`reward_ratio*` +
 * `User.php::reward($fee_points, $strict)`）。
 *
 * **两条触发链路容错级别不同，照抄 v10、不统一收紧**（验收方决定第 3
 * 条，推翻设计文档正文 4.4 节"统一收紧成整单回滚"的建议）：
 *
 * - **会员组升级**（`GroupUpgradeService::upgrade()`）：对应 v10
 *   `User.php::upgrade()`（`User.php:1148`）与 `upgradeByPaidOrder()`
 *   （`User.php:1204`）调用 `$this->reward($point)`——**不传 `$strict`**，
 *   取默认值 `false`：分佣是尽力而为的附带奖励，内部失败自行吞掉、不
 *   阻断主流程。v11 对应：`GroupUpgradeService::upgrade()` 自己
 *   `catch (\Throwable)` 本类抛出的异常，记一条 `Log::warning` 后放行，
 *   不向上抛，主交易（扣分 + 延期 + 补映射行）照常提交。
 * - **内容购买**（`ContentUnlockService::unlock()`）：对应 v10
 *   `index/controller/User.php::ajax_buy_popedom()`（`User.php:289`）与
 *   `api/controller/Payment.php`（`:492`）调用 `reward($fee, true)`，
 *   `$strict=true`：分佣的记账写入失败会导致整单回滚，避免"上级已经
 *   加了分、却没有对应流水"的账目黑洞。v11 对应：
 *   `ContentUnlockService::unlock()` **不** catch 本类抛出的异常，任由
 *   它在既有的 `Db::transaction()` 闭包内向上冒泡，触发整单回滚。
 *
 * **两条链路共同的口径**（v10 源码注释原话："非交易故障，strict 下也
 * 不应连累买家的正常交易"，见 `User.php::reward()` 方法体注释）：
 * **"上级不存在"不算失败，只跳过该级**——不管是不是 strict 都一样。
 * v11 用 `PointsLedgerService::record()` 对正数 `delta` 抛出的
 * `ErrorCode::NotFound`（对应 v10 `setInc` 受影响 0 行）识别这种情况，
 * 本类内部统一 catch 掉，两条调用链路不需要各自重复处理；除此之外的
 * 任何异常（真正的写入/内部错误）一律原样向上抛，由两个调用方各自
 * 决定要不要接住——这正是上面两条分叉的落点。
 */
final class InviteCommissionService
{
    /**
     * 一/二/三级对应的比例配置键、`user` 表上级列、佣金记账时用于备注的
     * 层级序号。顺序即处理顺序（v10 `reward()` 同样按一二三级顺序处理）。
     *
     * @var array<int, array{ratioKey: string, pidColumn: string, level: int}>
     */
    private const LEVELS = [
        ['ratioKey' => 'reward_ratio',   'pidColumn' => 'pid',   'level' => 1],
        ['ratioKey' => 'reward_ratio_2', 'pidColumn' => 'pid_2', 'level' => 2],
        ['ratioKey' => 'reward_ratio_3', 'pidColumn' => 'pid_3', 'level' => 3],
    ];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly PointsLedgerService $pointsLedgerService,
    ) {
    }

    /**
     * 佣金流水备注里的级次前缀（`N级分销佣金：`）。v11 把 v10 的 `plog_type` 4/5/6 合成了一个 `biz_type`
     * （`invite_commission`），级次只留在 `points_log.remarks` 的这个前缀里；写入（本类）与按级次汇总
     * （`AdminInviteStatsService`）共用这一个函数，改文案时两端同步变化，不会出现统计端静默归零。
     */
    public static function remarkLevelPrefix(int $level): string
    {
        return $level . '级分销佣金：';
    }

    /**
     * 给 `points_log` 查询加「第 N 级分销佣金」条件（v10 `plog_type` = 3 + N）。两类行分开认级次：v11 原生写入的佣金行
     * `type` 列恒为默认值 1，级次只在备注前缀里；从 v10 迁来的行（`biz_id` 以 `v10:plog:` 开头，）备注是 v10 原文、
     * 不带前缀，但 `type` 列原样保留了 `plog_type`。邀请统计（`AdminInviteStatsService`）与后台积分流水的层级筛选共用。
     */
    public static function whereCommissionLevel(BaseQuery $query, int $level): BaseQuery
    {
        $migratedPrefix = PointsBizTypeRegistry::V10_PLOG_BIZ_ID_PREFIX . '%';
        $remarkPrefix   = self::remarkLevelPrefix($level) . '%';

        return $query->where('biz_type', PointsBizTypeRegistry::INVITE_COMMISSION)
            ->where(static function ($q) use ($level, $migratedPrefix, $remarkPrefix): void {
                $q->where(static function ($q) use ($level, $migratedPrefix): void {
                    $q->whereLike('biz_id', $migratedPrefix)->where('type', 3 + $level);
                })->whereOr(static function ($q) use ($migratedPrefix, $remarkPrefix): void {
                    $q->whereNotLike('biz_id', $migratedPrefix)->whereLike('remarks', $remarkPrefix);
                });
            });
    }

    /**
     * 一行 `points_log` 的分销层级（1/2/3），判据同 {@see self::whereCommissionLevel()}；不是分销佣金行或认不出层级为 null。
     *
     * @param array<string, mixed> $row
     */
    public static function commissionLevelOf(array $row): ?int
    {
        if ((string) ($row['biz_type'] ?? '') !== PointsBizTypeRegistry::INVITE_COMMISSION) {
            return null;
        }
        if (str_starts_with((string) ($row['biz_id'] ?? ''), PointsBizTypeRegistry::V10_PLOG_BIZ_ID_PREFIX)) {
            $level = (int) ($row['type'] ?? 0) - 3;

            return $level >= 1 && $level <= 3 ? $level : null;
        }
        foreach ([1, 2, 3] as $level) {
            if (str_starts_with((string) ($row['remarks'] ?? ''), self::remarkLevelPrefix($level))) {
                return $level;
            }
        }

        return null;
    }

    /**
     * 调用方须保证自己已经在事务内调用（`GroupUpgradeService::upgrade()`/
     * `ContentUnlockService::unlock()` 均已满足），且只在
     * `PointsLedgerService::record()` 返回 `idempotent_replay===false`
     * 时才调用——幂等重放意味着本次没有真的发生扣分，不应该再分一次佣金
     * （设计文档第 4.4 节）。
     *
     * 幂等：单笔佣金的幂等键为 `src:<sourceLedgerId>`（触发这笔佣金的那笔
     * 购买/升级流水在 `points_log` 里的自增 id，全局唯一），配合
     * `record()` 内部 `{bizType}:{uid}:{idempotencyKey}` 的最终拼接——
     * 同一个上级在同一个 `sourceLedgerId` 下只会入账一次；一/二/三级的
     * `uid` 各不相同，互不冲突。
     *
     * @throws Throwable 上级存在但记账真的失败时原样向上抛（"上级不存在"
     *         不算失败，见类文档，内部已跳过，不会传播出来）
     */
    public function distributeIfEnabled(int $buyerId, int $sourceLedgerId, int $feePoints): void
    {
        if ($feePoints <= 0) {
            return;
        }

        /** @var array{reward_status: bool, reward_ratio: int, reward_ratio_2: int, reward_ratio_3: int} $cfg */
        $cfg = $this->configService->get('invite');
        if (!(bool) $cfg['reward_status']) {
            return;
        }

        /** @var array{pid: int, pid_2: int, pid_3: int}|null $buyer */
        $buyer = Db::name('user')->where('id', $buyerId)->field(['pid', 'pid_2', 'pid_3'])->find();
        if ($buyer === null) {
            return;
        }

        foreach (self::LEVELS as $lv) {
            $ratio      = (int) $cfg[$lv['ratioKey']];
            $ancestorId = (int) $buyer[$lv['pidColumn']];
            if ($ratio <= 0 || $ancestorId <= 0) {
                continue;
            }

            $points = (int) floor($feePoints * $ratio / 100);
            if ($points <= 0) {
                continue;
            }

            try {
                $this->pointsLedgerService->record(
                    $ancestorId,
                    PointsBizTypeRegistry::INVITE_COMMISSION,
                    'src:' . $sourceLedgerId,
                    $points,
                    (string) $buyerId,
                    self::remarkLevelPrefix($lv['level']) . '来自会员#' . $buyerId . '消费' . $feePoints . '积分',
                );
            } catch (ApiException $e) {
                if ($e->code() !== ErrorCode::NotFound) {
                    throw $e;
                }

                // 上级账号不存在（理论上不应发生——pid 链由
                // UserInviteService 在注册时一次性写死，但不排除后续人工
                // 数据修复留下悬空引用）：非交易故障，两条调用链路都不应
                // 据此判定失败，仅跳过本级，继续判断下一级（同 v10 源码
                // 注释原文）。
            }
        }
    }

    /**
     * 佣金冲正骨架（阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-2，
     * 设计文档第 4.5 节）：v10 没有 VIP 升级/内容解锁的退款流程，因此
     * 没有先例可抄，本方法**不被任何现有代码路径调用**，只为将来的退款
     * 流程预先准备好能力。
     *
     * 按 `originalLedgerId` 读回原佣金流水（`biz_type=invite_commission`），
     * 对同一 `user_id` 记一笔等额负数流水冲正。若该上级已经把佣金花掉
     * （余额不足），`record()` 会抛 `points_insufficient_balance`——
     * 原样向上抛出，**不**做"扣成负数"或静默跳过，交由未来的退款流程
     * 决定后续是转人工核销还是记一笔"应收未收"的坏账台账。
     *
     * @throws ApiException not_found（原始流水不存在或不是佣金类型）/
     *         points_insufficient_balance
     */
    public function reverse(int $originalLedgerId): void
    {
        /** @var array{user_id: int, points: int, biz_id: string}|null $original */
        $original = Db::name('points_log')
            ->where('id', $originalLedgerId)
            ->where('biz_type', PointsBizTypeRegistry::INVITE_COMMISSION)
            ->find();

        if ($original === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $this->pointsLedgerService->record(
            (int) $original['user_id'],
            PointsBizTypeRegistry::INVITE_COMMISSION_REVERSAL,
            'reverse:' . $originalLedgerId,
            -(int) $original['points'],
            (string) $original['biz_id'],
            '佣金冲正',
        );
    }
}
