<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use think\facade\Log;

/**
 * `GET /admin/monitor/capabilities`（，照 v10 监控首页的能力表，`admin/controller/Monitor.php:45-46,790-` 读
 * `MonitorState` 的 `capabilities`）：最近一次采样取不到的指标与原因，由 `ResourceSampler` 写入 Valkey。只读；
 * Valkey 不可用时返回空表与 `collected_at=null`，不报 5xx（同 `MonitorHeartbeatService::status()`）。
 */
final class MonitorCapabilityService
{
    public function __construct(private readonly ResourceStateStore $store)
    {
    }

    /** @return array{collected_at: ?string, skipped: array<string, string>} */
    public function read(): array
    {
        try {
            return $this->store->readCapabilities();
        } catch (ResourceStateUnavailableException $e) {
            Log::warning('读取监控采集能力失败：' . $e->getMessage());

            return ['collected_at' => null, 'skipped' => []];
        }
    }
}
