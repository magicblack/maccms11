<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\analytics\StatRollupService;

/**
 * `action_type=analytics_rollup`（对应 v10 `timming.php` 的 `analytics`：
 * 运营统计小时/日聚合）。v11 已由 `ScheduleRegistry` 固定登记
 * `stat_rollup_hour`/`stat_rollup_day`（全站一份全局调度即可覆盖常规场景），
 * 本动作类型复用同一个 `StatRollupService::rollupHour()`/`rollupDay()`，
 * 供站长补算历史 bucket（`at` 参数，同 `stat:rollup --at=` 的既有用途）
 * 或另设调度节奏。
 *
 * `mode`（`hour`/`day`）对应 v10 `analytics` 的 `mode` 参数；`at` 对应 v10
 * `date` 参数，格式校验（是否能被解析、是否是一个已完整结束的 bucket）
 * 留给 `StatRollupService` 在 `execute()` 时判定——非法格式会抛
 * `InvalidArgumentException`，被 `RunJob` 顶层 `catch(Throwable)` 记成
 * 本次调度失败，同 `StatRollup` 命令捕获同一异常类型的既定口径。
 *
 * **`assertParam()` 的返回值必须能被再次原样喂给 `assertParam()` 而不
 * 出错**（同 `CachePurgeAction` 类文档"round-trip 安全"一节）：未提交
 * `at` 时返回值里**不带 `at` 键**——带一个值为 `null` 的 `at` 键会在下
 * 一次保存时被"`at` 存在则必须是非空字符串"这条规则拒绝。
 */
final class AnalyticsRollupAction implements CustomScheduleActionInterface
{
    private const MODES = ['hour', 'day'];

    public function __construct(private readonly StatRollupService $statRollupService)
    {
    }

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, ['mode', 'at'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $mode = $raw['mode'] ?? null;
        if (!is_string($mode) || !in_array($mode, self::MODES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = ['mode' => $mode];
        if (array_key_exists('at', $raw)) {
            if (!is_string($raw['at']) || trim($raw['at']) === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $result['at'] = $raw['at'];
        }

        return $result;
    }

    public function execute(array $param): array
    {
        $at = $param['at'] ?? null;

        return $param['mode'] === 'hour'
            ? $this->statRollupService->rollupHour($at)
            : $this->statRollupService->rollupDay($at);
    }
}
