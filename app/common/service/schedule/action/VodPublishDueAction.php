<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\VodPublishService;
use app\common\validate\ConcernsStrictIntegers;

/**
 * `action_type=vod_publish_due`（对应 v10 `timming.php` 的 `vodpublish`：
 * 发布到期的定时上架影片）。v11 已由 `ScheduleRegistry` 固定登记
 * `vod_publish_due`（每 60 秒全站扫描一次），本动作类型不是替代全站调度，
 * 而是按验收方决定第 1 条"作为按需触发的同一动作"补齐——复用同一个
 * `VodPublishService::publishDue()`，供站长需要更高频率或单独校验参数
 * 时另建一条自定义任务。
 */
final class VodPublishDueAction implements CustomScheduleActionInterface
{
    use ConcernsStrictIntegers;

    private const MIN_LIMIT     = 1;
    private const MAX_LIMIT     = 500;
    private const DEFAULT_LIMIT = 200;

    public function __construct(private readonly VodPublishService $vodPublishService)
    {
    }

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if ($key !== 'limit') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $limit = self::DEFAULT_LIMIT;
        if (array_key_exists('limit', $raw)) {
            if (!$this->strictPosInt($raw['limit']) || (int) $raw['limit'] < self::MIN_LIMIT || (int) $raw['limit'] > self::MAX_LIMIT) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $limit = (int) $raw['limit'];
        }

        return ['limit' => $limit];
    }

    public function execute(array $param): array
    {
        $count = $this->vodPublishService->publishDue((int) $param['limit']);

        return ['published' => $count];
    }
}
