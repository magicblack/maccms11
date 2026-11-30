<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 14「SEO、静态化、多域名」计划任务包 14C：给 `schedule_lock` 补种
 * `sitemap_build` 一行——写法与理由逐字照抄
 * `20260918001401_seed_dashboard_schedule_lock.php`（该迁移的类文档有
 * 完整推导："从零迁移"场景下 `20260918001301_create_schedule_tables.php`
 * 的 `up()` 会用**执行时刻**的 `ScheduleRegistry::keys()` 动态播种，天然
 * 含本次新增的 `sitemap_build`；但 <部署服务器> 这类在本迁移之前就已经跑过
 * `20260918001301` 的既有库不会自动补上这一行，因此仍然需要一条独立的
 * 存在性检查 + 播种迁移）。
 *
 * `ScheduleService::trigger()` 对不存在的锁行直接抛
 * `RuntimeException`——`POST /admin/sitemaps/build` 复用这条触发路径
 * （见 `app\admin\controller\Sitemap::build()`），缺这一行会让该端点
 * 在 <部署服务器> 上先天不可用，因此这条迁移是真实需求，不是形式主义。
 */
final class SeedSitemapBuildScheduleLock extends Migrator
{
    private const SCHEDULE_KEY = 'sitemap_build';

    public function up(): void
    {
        $existing = $this->fetchRow(
            "SELECT `schedule_key` FROM `schedule_lock` WHERE `schedule_key` = '" . self::SCHEDULE_KEY . "'",
        );
        if ($existing !== false) {
            return;
        }

        $this->table('schedule_lock')->insert([
            'schedule_key'   => self::SCHEDULE_KEY,
            'status'         => 'idle',
            'current_run_id' => null,
            'updated_at'     => date('Y-m-d H:i:s'),
        ])->saveData();
    }

    public function down(): void
    {
        $this->execute("DELETE FROM `schedule_lock` WHERE `schedule_key` = '" . self::SCHEDULE_KEY . "'");
    }
}
