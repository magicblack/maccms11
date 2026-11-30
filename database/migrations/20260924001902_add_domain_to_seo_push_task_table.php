<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 18W「多站（站群）能力」计划任务包 18W-5「多站 SEO 集成、预热与
 * 推送按站点扇出」：`seo_push_task` 补一列，支撑 SEO 推送按站点（各站点
 * 自己的 canonical 域名）扇出后的**按域名**配额维度。
 *
 * v10 `application/admin/controller/Urlsend.php` 核实：推送本来就只服务
 * 单一全局 `config['site']['site_url']`，没有"多个域名各自配额"这回事，
 * 站群场景下配额该按什么维度计没有 v10 先例可循——本包选择**按域名计**
 * （见 `app\common\service\seo\SeoPushService` 类文档「配额维度」一节）：
 * `A` 站点推送耗尽当日配额不影响 `B` 站点当天仍能推送。
 *
 * `register()`（单条登记，`url` 由管理员任意提供）用 `parse_url($url,
 * PHP_URL_HOST)` 归一化后的 host 作为 `domain`；`registerBatch()`（按
 * 站点扇出批量登记）用该次扇出目标站点的 canonical 域名。历史行（本列
 * 新增前落库的）一律 `''`（不去猜测其归属域名，落在同一个"未知域名"
 * 桶里，不影响新写入行各自域名的配额计算）。
 *
 * 配额锁（`seo_push_quota_lock`）继续保持"一天一行"的粒度，不跟着拆成
 * "一天一域名一行"——锁只是把同一天的并发登记请求整体串行化排队，不需要
 * 按域名细分也能保证正确性（真正决定"能不能再推"的是本列参与的
 * `COUNT(*) WHERE domain = ? AND created_at ...`），改动面因此更小。
 *
 * `change()` 由 Phinx 自动生成对称的 down（删列），可逆、幂等。
 */
final class AddDomainToSeoPushTaskTable extends Migrator
{
    public function change(): void
    {
        $this->table('seo_push_task')
            ->addColumn('domain', 'string', [
                'limit'   => 190,
                'null'    => false,
                'default' => '',
                'after'   => 'url',
                'comment' => '本条推送 URL 的域名（配额按域名计的维度），历史行统一为空串',
            ])
            ->addIndex(['domain', 'created_at'], ['name' => 'idx_domain_created_at'])
            ->update();
    }
}
