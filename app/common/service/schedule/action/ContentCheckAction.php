<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\contentcheck\ContentCheckRunService;

/**
 * `action_type=content_check`（，对应 v10 `Timming.php` 内置任务 `content_check`：资源检测每日探测，
 * v10 默认每 300 秒跑一次、每次最多 240 秒，当天一轮跑完后后续触发直接返回）。执行委托 {@see ContentCheckRunService::run()}。
 *
 * `param` 只收 `auto_disable`（0/1）：连续两天失败的视频 / 漫画是否自动停用。缺省 = 1，照 v10 `autoDisableParam()`
 * 「只有显式 `auto_disable=0` 才关闭」。其它键一律 422。
 */
final class ContentCheckAction implements CustomScheduleActionInterface
{
    public function __construct(private readonly ContentCheckRunService $runService)
    {
    }

    public function assertParam(array $raw): array
    {
        if (array_diff_key($raw, ['auto_disable' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $value = $raw['auto_disable'] ?? 1;
        if ($value !== 0 && $value !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ['auto_disable' => $value];
    }

    public function execute(array $param): array
    {
        return ['message' => $this->runService->run(($param['auto_disable'] ?? 1) !== 0)];
    }
}
