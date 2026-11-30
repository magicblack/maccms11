<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 18W「多站（站群）能力」计划任务包 18W-3b「手机模板预热 + 站点缓存
 * 真实故障注入 + 合并缝补测」：`static_warm_task` 补两列，支撑
 * `POST /admin/page-cache/warm`/`action_type=page_cache_prewarm` 新增的
 * `devices` 参数（对应 v10 `Make.php` 的 `ac2=wap`，见
 * `app\common\job\Static\WarmJob` 类文档「设备维度」一节）。
 *
 * - `devices`：登记时快照请求的设备清单（`["pc"]`/`["pc","wap"]`），与
 *   `page_types`/`type_ids` 同样"登记时快照，不随后续配置变更漂移"。
 *   **可为 NULL**（不像 `page_types` 那样 `null=>false`）：直接对表
 *   `insertGetId()` 的既有测试用例（`AdminPageCacheWarmHttpTest.php` 等）
 *   不会显式提供这一列，NULL 时 `StaticWarmTaskService::format()` 按
 *   `["pc"]`（改造前的隐含行为）兜底，保持向后兼容。
 * - `wap_skip_reason`：`devices` 含 `wap` 但站点未配置手机模板、或站点
 *   绑定了独立 WAP 域名（预热范围仅覆盖站点主域，见类文档「已知限制」）
 *   时的跳过原因，供轮询方看懂"为什么没有第二遍手机模板预热"。默认
 *   `NULL` 表示未跳过（未请求 wap，或 wap 确实被预热了）。
 *
 * `change()` 由 Phinx 自动生成对称的 down（删列），可逆、幂等。
 */
final class AddDevicesToStaticWarmTaskTable extends Migrator
{
    public function change(): void
    {
        $this->table('static_warm_task')
            ->addColumn('devices', 'json', [
                'null'    => true,
                'default' => null,
                'after'   => 'type_ids',
                'comment' => '本次任务覆盖的设备清单（["pc"]/["pc","wap"]），登记时快照；NULL 时按 ["pc"] 处理（改造前的隐含行为）',
            ])
            ->addColumn('wap_skip_reason', 'text', [
                'null'    => true,
                'default' => null,
                'after'   => 'error_message',
                'comment' => '请求了 wap 但本次未预热的原因（站点未配置手机模板/绑定了独立 WAP 域名）；未跳过时为 NULL',
            ])
            ->update();
    }
}
