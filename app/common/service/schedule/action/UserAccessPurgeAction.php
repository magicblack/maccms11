<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\security\UserAccessLogPruneService;
use app\common\validate\ConcernsStrictIntegers;

/**
 * `action_type=user_access_purge`（对应 v10 `timming.php` 的
 * `user_access_purge`：用户访问风控日志到期清理 + 匿名化，v10
 * `UserAccessLog::purge($retain, $anon, $max)`）。
 *
 * 执行委托 `UserAccessLogPruneService`，与默认 CLI 共用清理与匿名化逻辑。
 * Service 隔离删除、匿名化查询与每个匿名化批次的故障，并返回真实影响行数。
 *
 * **与 v10 的另一处差异**：`anonymize_days >= retain_days` 时，v10 静默
 * 把 `anonymize_days` 钳到 `retain_days - 1`；本类改为在 `assertParam()`
 * 直接拒绝这个组合（422），与本仓库"字段组合不合法一律显式拒绝，不做
 * 静默纠正"的既定校验风格一致（同 `ExtSyncJobService`/
 * `CustomScheduleTaskService` 对非法字段组合的处理方式）。
 *
 * **保留期与匿名化期限默认读配置**：v10 的 `user_access_purge`
 * 定时任务参数只有 `max`，保留期与匿名化期限从 `monitor` 配置（`retain_user_access_days`/
 * `user_access_anonymize_days`，`ConfigService::SCOPES['monitor']`）读，且读到后先各做一次正规化。所以
 * `assertParam()` **不再把省略的 `retain_days`/`anonymize_days` 补成常量写进任务参数**（补了就成了「显式值」，
 * 站长之后改配置不会生效）；任务参数里只保留显式给出的键，`execute()` 运行时现读配置。显式传参时校验与 422 行为
 * 不变，且与「另一个键的生效值」（显式值或当前配置）比较。读到的配置值在 `execute()` 里再做一次读取方正规化
 * （钳到合法范围；`anonymize >= retain` 且 `anonymize > 0` 钳成 `retain - 1`，`retain = 1` 时归 0），防配置库被绕过写坏
 * 或配置在任务保存之后被改。注意：本 issue 之前保存的任务，参数里已经带着被补全的 `90`/`30`，会继续按这两个值执行，
 * 不跟随配置——需要跟随配置的话，编辑任务时去掉这两个参数。
 */
final class UserAccessPurgeAction implements CustomScheduleActionInterface
{
    use ConcernsStrictIntegers;

    public const MIN_RETAIN_DAYS = 1;
    public const MAX_RETAIN_DAYS = 365;

    public const MIN_ANONYMIZE_DAYS = 0;
    public const MAX_ANONYMIZE_DAYS = 365;

    public const MIN_MAX_ROWS     = 1;
    public const MAX_MAX_ROWS     = 50000;
    public const DEFAULT_MAX_ROWS = 5000;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly ?UserAccessLogPruneService $pruneService = null,
    ) {
    }

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, ['retain_days', 'anonymize_days', 'max'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $param = [];

        if (array_key_exists('retain_days', $raw)) {
            if (!$this->strictPosInt($raw['retain_days']) || (int) $raw['retain_days'] < self::MIN_RETAIN_DAYS || (int) $raw['retain_days'] > self::MAX_RETAIN_DAYS) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $param['retain_days'] = (int) $raw['retain_days'];
        }

        if (array_key_exists('anonymize_days', $raw)) {
            if (!$this->strictUint($raw['anonymize_days']) || (int) $raw['anonymize_days'] < self::MIN_ANONYMIZE_DAYS || (int) $raw['anonymize_days'] > self::MAX_ANONYMIZE_DAYS) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $param['anonymize_days'] = (int) $raw['anonymize_days'];
        }

        if ($param !== []) {
            // 与「另一个键的生效值」（显式值或当前配置）比较。两个键都省略时不需要比较：配置本身已经满足不变量
            // （`ConfigService::assertMonitorConsistent()`），运行时再由 `execute()` 兜底正规化。
            $configured = $this->configuredPair();
            $retainDays = $param['retain_days']    ?? $configured['retain_days'];
            $anonymize  = $param['anonymize_days'] ?? $configured['anonymize_days'];

            if ($anonymize >= $retainDays) {
                // 不变量：匿名化期限必须早于删除期限，否则匿名化窗口恒为空集。
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $max = self::DEFAULT_MAX_ROWS;
        if (array_key_exists('max', $raw)) {
            if (!$this->strictPosInt($raw['max']) || (int) $raw['max'] < self::MIN_MAX_ROWS || (int) $raw['max'] > self::MAX_MAX_ROWS) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $max = (int) $raw['max'];
        }

        $param['max'] = $max;

        return $param;
    }

    /**
     * 当前配置里的保留期与匿名化期限，按 v10 `Timming.php` 的读取方正规化。
     *
     * @return array{retain_days: int, anonymize_days: int}
     */
    private function configuredPair(): array
    {
        $cfg = $this->configService->get('monitor');

        return self::normalizePair((int) $cfg['retain_user_access_days'], (int) $cfg['user_access_anonymize_days']);
    }

    /**
     * 先各自钳到合法范围，再对 `anonymize >= retain` 且 `anonymize > 0` 钳成 `retain - 1`（`retain = 1` 时归 0）。
     *
     * @return array{retain_days: int, anonymize_days: int}
     */
    private static function normalizePair(int $retainDays, int $anonymizeDays): array
    {
        $retainDays    = max(self::MIN_RETAIN_DAYS, min(self::MAX_RETAIN_DAYS, $retainDays));
        $anonymizeDays = max(self::MIN_ANONYMIZE_DAYS, min(self::MAX_ANONYMIZE_DAYS, $anonymizeDays));

        if ($anonymizeDays > 0 && $anonymizeDays >= $retainDays) {
            $anonymizeDays = $retainDays - 1;
        }

        return ['retain_days' => $retainDays, 'anonymize_days' => $anonymizeDays];
    }

    public function execute(array $param): array
    {
        // 省略的键现读配置（v10 同）；最终的一对再做一次读取方正规化，覆盖「任务保存之后配置被改」的情形。
        $configured = $this->configuredPair();
        $pair       = self::normalizePair(
            array_key_exists('retain_days', $param) ? (int) $param['retain_days'] : $configured['retain_days'],
            array_key_exists('anonymize_days', $param) ? (int) $param['anonymize_days'] : $configured['anonymize_days'],
        );
        $max = (int) ($param['max'] ?? self::DEFAULT_MAX_ROWS);

        return ($this->pruneService ?? app(UserAccessLogPruneService::class))->prune(
            $pair['retain_days'],
            $pair['anonymize_days'],
            $max,
        );
    }
}
