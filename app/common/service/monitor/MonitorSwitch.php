<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\service\ConfigService;

/**
 * 监控总开关。v10 `api/controller/Monitor.php:39`：不为 `'1'` 时 cron 端点直接回
 * `monitor disabled`，整轮 `MonitorCron::run()`（请求桶 flush、系统与业务采集、心跳、异常访问检测、告警评估、小时汇总、
 * 清理、外部心跳）都不执行。v11 把这一轮拆成了多条 scheduler 命令，每条在开头调本类，关闭时直接退出、不读不写任何指标。
 * 请求指标的写入不归本开关管（v10 `MonitorRequest` 只看 `req_metrics_enabled`）。
 */
final class MonitorSwitch
{
    public const DISABLED_MESSAGE = 'monitor disabled';

    public function __construct(private readonly ConfigService $configService)
    {
    }

    public function enabled(): bool
    {
        return (bool) ($this->configService->get('monitor')['enabled'] ?? true);
    }
}
