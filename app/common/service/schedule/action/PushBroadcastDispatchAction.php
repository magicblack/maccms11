<?php

declare(strict_types=1);

namespace app\common\service\schedule\action;

use app\common\command\PushDispatchDue;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\validate\ConcernsStrictIntegers;
use RuntimeException;
use think\console\Input;
use think\console\Output;

/**
 * `action_type=push_broadcast_dispatch`（对应 v10 `timming.php` 的
 * `pushbroadcast`：Web Push 全员广播批次派发）。v11 已由
 * `ScheduleRegistry` 固定登记 `push_dispatch_due`（每 60 秒扫描一次
 * `push_queue`，见 `app\common\command\PushDispatchDue`），本动作类型不是
 * 重新实现一遍认领/看门狗逻辑，而是直接复用同一个命令类——写法照抄
 * `app\common\job\Schedule\RunJob::runCommand()`"直接 new 命令类调用
 * run()，不依赖 Console 实例"的既有先例。
 *
 * `batch`/`max`（阶段 19「自定义定时任务」验收方补充决定）：对应 v10
 * `api/controller/Timming.php::pushbroadcast()`
 * `php
 * $batch = isset($output['batch']) ? intval($output['batch']) : 100;
 * $max   = isset($output['max']) ? intval($output['max']) : 500;
 * $res = \app\common\util\PushDispatcher::runQueue($batch, $max);
 * `
 * 均为可选整数参数，缺省时分别取 `PushDispatchDue` 命令自己的默认值
 * （`config.webpush.batch_size`/`MAX_DISPATCH_BATCH=200`，见该命令类
 * 文档），提交时转成 `--batch=`/`--max=` 传给该命令的同名选项，范围校验
 * 与命令侧的 `MIN_OVERRIDE`/`MAX_OVERRIDE`（1-1000）一致，双侧一起收窄
 * 才拒绝，不在这里重复定义一套不同的边界。
 */
final class PushBroadcastDispatchAction implements CustomScheduleActionInterface
{
    use ConcernsStrictIntegers;

    private const MIN_OVERRIDE = 1;
    private const MAX_OVERRIDE = 1000;

    public function assertParam(array $raw): array
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, ['batch', 'max'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $result = [];
        foreach (['batch', 'max'] as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            if (!$this->strictPosInt($raw[$key]) || (int) $raw[$key] < self::MIN_OVERRIDE || (int) $raw[$key] > self::MAX_OVERRIDE) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $result[$key] = (int) $raw[$key];
        }

        return $result;
    }

    public function execute(array $param): array
    {
        $tokens = [];
        if (array_key_exists('batch', $param)) {
            $tokens[] = '--batch=' . $param['batch'];
        }
        if (array_key_exists('max', $param)) {
            $tokens[] = '--max=' . $param['max'];
        }

        $command  = app(PushDispatchDue::class);
        $exitCode = $command->run(new Input($tokens), new Output('buffer'));

        if ($exitCode !== 0) {
            throw new RuntimeException('push:dispatch-due 返回非零退出码：' . $exitCode);
        }

        return ['exit_code' => $exitCode];
    }
}
