<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 18W「多站（站群）能力」计划任务包 18W-5「多站 SEO 集成、预热与
 * 推送按站点扇出」（验收方决定第 5 条）：`static_warm_task` 补一列，支撑
 * `POST /admin/page-cache/warm`/`action_type=page_cache_prewarm` 新增的
 * 可选 `site_ids` 参数——预热任务按站点（默认站点 + 每个启用的 `site`
 * 行）逐站执行，`site_ids` 限定这次任务只覆盖哪些站点。
 *
 * `site_ids` 元素约定：`0` 代表默认站点，非 0 时是具体 `site.id`（写入前
 * 由 `StaticWarmTaskService::assertSiteIdsValid()` 校验其存在且启用，
 * 不存在/已禁用一律 422 `validation_failed`）。`NULL`（缺省）表示"全部
 * 站点"（默认站点 + 全部当前启用的 `site` 行）——与 `type_ids` 的
 * "NULL=不限定子集"同一套既定语义，登记时快照请求内容，不随后续站点
 * 增删漂移。
 *
 * `change()` 由 Phinx 自动生成对称的 down（删列），可逆、幂等。
 */
final class AddSiteIdsToStaticWarmTaskTable extends Migrator
{
    public function change(): void
    {
        $this->table('static_warm_task')
            ->addColumn('site_ids', 'json', [
                'null'    => true,
                'default' => null,
                'after'   => 'devices',
                'comment' => '本次任务覆盖的站点 id 清单（0=默认站点，其余为 site.id），登记时快照；NULL 表示全部站点（默认站点 + 全部启用中的 site 行）',
            ])
            ->update();
    }
}
