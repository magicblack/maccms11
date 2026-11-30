<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\UserAccessService;
use app\common\util\Clock;
use think\db\PDOConnection;
use think\facade\Db;

/**
 * 会员 AI 用量：按会员组的每日额度，供会员侧 AI 能力（智能找片、文生图、片单生成…）共用。
 * 与站点级 `AiBudgetGuard` 叠加，任一触发即拒；本类不碰站点级计数。
 *
 * **配置**（scope `ai`）：`member_quota_enabled`（出厂 false）、`member_quota_daily`（每组缺省额度）、
 * `member_quota_groups`（`<组 id>:<额度>` 按组覆盖）。会员的额度取其全部有效组（`UserAccessService::effectiveGroupIds()`，
 * 含 VIP 到期判定）里最大的那个。**关闭时**：`assertCanSpend()` 永远放行，`charge()` 不写任何数据、返回 0，`summary()`
 * 报 `enabled=false`——等于 v10（没有这项能力：不限、不扣）。
 *
 * **游客**（`userId <= 0`）不计会员额度：`assertCanSpend()` 放行、`charge()` 返回 0，游客的频率由
 * `aichat\AiChatLimiter` 的匿名窗口管；`summary(0)` 报 `login_required=true`。
 *
 * **存储**：纯 MySQL（见迁移 `20261015117701`）。扣减是 `ai_member_quota_usage` 上的单条条件更新
 * （`used + n <= 额度`），与流水插入在同一事务里；并发下 InnoDB 行锁让条件更新串行，不会超扣（当日行在事务外先建好，见 `charge()`）。
 * 日界按站点进程时区（Asia/Shanghai），`Clock` 可注入。退还是流水上的条件更新（`status=1 → 2`），重复退还不再加回。
 */
final class AiMemberQuotaService
{
    public const STATUS_CHARGED  = 1;
    public const STATUS_REFUNDED = 2;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly UserAccessService $userAccess,
        private readonly Clock $clock,
    ) {
    }

    public function enabled(): bool
    {
        return (bool) ($this->configService->get('ai')['member_quota_enabled'] ?? false);
    }

    /** 会员当日额度（按有效组取最大值）。 */
    public function dailyLimit(int $userId): int
    {
        $cfg       = $this->configService->get('ai');
        $default   = max(0, (int) ($cfg['member_quota_daily'] ?? 0));
        $overrides = [];
        foreach ((array) ($cfg['member_quota_groups'] ?? []) as $item) {
            if (is_string($item) && preg_match('/^([0-9]{1,10}):([0-9]{1,7})$/', $item, $m) === 1) {
                $overrides[(int) $m[1]] = (int) $m[2];
            }
        }

        $limit = 0;
        foreach ($this->userAccess->effectiveGroupIds($userId) as $groupId) {
            $limit = max($limit, $overrides[$groupId] ?? $default);
        }

        return $limit;
    }

    /**
     * `GET /api/users/me/quota` 的数据。关闭或游客时 `total`/`left`/`used_today` 为 null。
     *
     * `ai_login_required`：游客且 `ai_search.require_login` 开启时为 true——额度关闭时卡片原本报「不限」，
     * 而游客此时根本用不了 AI 搜索，前台据此改报「登录后可用」。
     *
     * @return array{enabled: bool, logged_in: bool, login_required: bool, ai_login_required: bool, total: int|null, left: int|null, used_today: int|null, resets_at: string}
     */
    public function summary(int $userId): array
    {
        $enabled  = $this->enabled();
        $resetsAt = date(DATE_ATOM, strtotime('tomorrow', (int) $this->clock->now()));
        if ($userId <= 0) {
            $aiLogin = (bool) ($this->configService->get('ai_search')['require_login'] ?? false);

            return ['enabled' => $enabled, 'logged_in' => false, 'login_required' => $enabled, 'ai_login_required' => $aiLogin, 'total' => null, 'left' => null, 'used_today' => null, 'resets_at' => $resetsAt];
        }
        if (!$enabled) {
            return ['enabled' => false, 'logged_in' => true, 'login_required' => false, 'ai_login_required' => false, 'total' => null, 'left' => null, 'used_today' => null, 'resets_at' => $resetsAt];
        }

        $total = $this->dailyLimit($userId);
        $used  = $this->usedOn($userId, $this->today());

        return ['enabled' => true, 'logged_in' => true, 'login_required' => false, 'ai_login_required' => false, 'total' => $total, 'left' => max(0, $total - $used), 'used_today' => $used, 'resets_at' => $resetsAt];
    }

    /**
     * 调用 AI 前的预检（只读）：当日余量不足 `$amount` 时 429 `ai_member_quota_exceeded`。真正的扣减以 `charge()` 为准
     * （预检与扣减之间可能被并发请求用掉余量，`charge()` 的条件更新兜底）。
     *
     * @throws ApiException
     */
    public function assertCanSpend(int $userId, int $amount = 1): void
    {
        if ($userId <= 0 || !$this->enabled()) {
            return;
        }
        if ($this->usedOn($userId, $this->today()) + max(1, $amount) > $this->dailyLimit($userId)) {
            throw new ApiException(ErrorCode::AiMemberQuotaExceeded);
        }
    }

    /**
     * 扣减当日用量并写流水，返回流水 id；关闭或游客返回 0（不写数据）。余量不足 429 `ai_member_quota_exceeded`，不写流水。
     * 调用方在自己的事务里调用时，扣减与业务写入一起提交或回滚（嵌套事务由 ThinkORM 计数）。
     *
     * @throws ApiException
     */
    public function charge(int $userId, string $purpose, int $amount = 1, ?string $refType = null, ?string $refId = null): int
    {
        if ($userId <= 0 || !$this->enabled()) {
            return 0;
        }
        $amount = max(1, $amount);
        $limit  = $this->dailyLimit($userId);
        $day    = $this->today();
        $now    = date('Y-m-d H:i:s', (int) $this->clock->now());

        // 当日行先在事务外建好：多个事务并发 `INSERT IGNORE` 同一新主键会互相死锁（1213，并发用例实测 10 个进程里 5 个死锁）。
        // 行存在后，事务里只剩对这一行的条件更新（排他行锁，并发请求在此排队）与流水插入，不再有插入意向锁的环。
        self::connection()->execute('INSERT IGNORE INTO `ai_member_quota_usage` (`user_id`, `day`, `used`, `updated_at`) VALUES (?, ?, 0, ?)', [$userId, $day, $now]);

        return (int) Db::transaction(function () use ($userId, $purpose, $amount, $refType, $refId, $limit, $day, $now): int {
            $affected = self::connection()->execute(
                'UPDATE `ai_member_quota_usage` SET `used` = `used` + ?, `updated_at` = ? WHERE `user_id` = ? AND `day` = ? AND `used` + ? <= ?',
                [$amount, $now, $userId, $day, $amount, $limit],
            );
            if ($affected !== 1) {
                throw new ApiException(ErrorCode::AiMemberQuotaExceeded);
            }

            return (int) Db::name('ai_member_quota_ledger')->insertGetId([
                'user_id'    => $userId,
                'day'        => $day,
                'purpose'    => mb_substr($purpose, 0, 32),
                'amount'     => $amount,
                'ref_type'   => $refType === null ? null : mb_substr($refType, 0, 32),
                'ref_id'     => $refId   === null ? null : mb_substr($refId, 0, 64),
                'status'     => self::STATUS_CHARGED,
                'created_at' => $now,
            ]);
        });
    }

    /**
     * 退还一条流水（失败任务用）：加回扣减所属那一天的用量，流水标记已退。返回本次是否真的退还；流水不存在、已退过、
     * 或 `$ledgerId <= 0`（关闭/游客时 `charge()` 返回的 0）都返回 false，不改任何数据。
     */
    public function refund(int $ledgerId): bool
    {
        if ($ledgerId <= 0) {
            return false;
        }
        $now = date('Y-m-d H:i:s', (int) $this->clock->now());

        return (bool) Db::transaction(function () use ($ledgerId, $now): bool {
            $row = Db::name('ai_member_quota_ledger')->where('id', $ledgerId)->field('user_id, day, amount')->find();
            if ($row === null) {
                return false;
            }
            $affected = Db::name('ai_member_quota_ledger')
                ->where('id', $ledgerId)
                ->where('status', self::STATUS_CHARGED)
                ->update(['status' => self::STATUS_REFUNDED, 'refunded_at' => $now]);
            if ($affected !== 1) {
                return false;
            }
            self::connection()->execute(
                'UPDATE `ai_member_quota_usage` SET `used` = IF(`used` >= ?, `used` - ?, 0), `updated_at` = ? WHERE `user_id` = ? AND `day` = ?',
                [(int) $row['amount'], (int) $row['amount'], $now, (int) $row['user_id'], (int) $row['day']],
            );

            return true;
        });
    }

    /** 原生 SQL 走连接对象（`Db` 门面不声明 `execute()`，同 `ContentVoteService` 的写法）。 */
    private static function connection(): PDOConnection
    {
        /** @var PDOConnection $connection */
        $connection = Db::connect();

        return $connection;
    }

    private function usedOn(int $userId, int $day): int
    {
        return (int) Db::name('ai_member_quota_usage')->where('user_id', $userId)->where('day', $day)->value('used');
    }

    /** 站点进程时区（Asia/Shanghai）下 `Clock::now()` 的日历日，`Ymd` 整数。 */
    private function today(): int
    {
        return (int) date('Ymd', (int) $this->clock->now());
    }
}
