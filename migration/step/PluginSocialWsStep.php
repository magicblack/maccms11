<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;

/**
 * v10 `addons/socialws`（弹幕/聊天室 WebSocket 推送）→ v11 `socialws` 插件：只迁启用状态（见 {@see V10AddonStep}）。
 *
 * v10 配置 `addons/socialws/config.php` 的 `ws_url/port/register_address/heartbeat` 是 GatewayWorker 常驻进程的监听与前端直连参数；
 * v11 的社交实时推送走 SSE，没有 WebSocket 常驻进程，这四个键没有落点（架构强制），报 info。v11 插件自己的分域节流配置保持出厂值。
 */
final class PluginSocialWsStep extends V10AddonStep
{
    protected function slug(): string
    {
        return 'socialws';
    }

    public function precheck(Report $report): void
    {
        $root = $this->resolveRoot($report);
        if ($root !== null && ($enabled = $this->v10Enabled($root, $report)) !== null) {
            $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, 'addons/socialws/info.ini', 'state', '预检：v10 ' . ($enabled ? '已启用' : '未启用') . '（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $root = $this->resolveRoot($report);
        if ($root === null || ($enabled = $this->v10Enabled($root, $report)) === null) {
            return;
        }

        $this->applyState($enabled, $report);
        $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, 'addons/socialws/config.php', 0, 'ws_url、port、register_address、heartbeat 是 v10 WebSocket 常驻进程的参数；v11 实时推送走 SSE，没有对应设置，不迁');
    }
}
