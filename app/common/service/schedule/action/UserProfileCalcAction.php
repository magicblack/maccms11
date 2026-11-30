<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\UserProfileCalcService;

/**
 * `action_type=user_profile_calc`（，对应 v10 `application/api/controller/Timming.php:327-381` 的 `user_profile`
 * 方法：重算会员画像）。该方法**不在** v10 后台下拉框里（`timming/info.html`），只有手工编辑 `timming.php` 的站点才会配置它，
 * 所以按「增量可选、默认等于 v10」登记。v11 已由 `ScheduleRegistry` 固定登记 `user_profile_calc`（每天 04:00），
 * 本动作是按需触发的同一动作，供站长需要更高频率时另建一条自定义任务，复用同一个 {@see UserProfileCalcService::run()}。
 *
 * **参数映射差异（类别 1：v11 底层无对应参数）**：v10 的 `limit`（每轮处理人数，默认 200）与 `days`（统计窗口，默认 30，
 * 被 `analytics.profile_window_days` 覆盖）在 v11 都没有对应语义——`run()` 无参数、每次全量分块重算，窗口天数读
 * `analytics.profile_window_days`。
 * 因此本动作 `param` 不接受任何键，传入任何键一律 422（而不是静默忽略，让站长知道这两个参数已不再起作用）。
 */
final class UserProfileCalcAction implements CustomScheduleActionInterface
{
    public function __construct(private readonly UserProfileCalcService $userProfileCalcService)
    {
    }

    public function assertParam(array $raw): array
    {
        if ($raw !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [];
    }

    public function execute(array $param): array
    {
        return ['processed' => $this->userProfileCalcService->run()];
    }
}
