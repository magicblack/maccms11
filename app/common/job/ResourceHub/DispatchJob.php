<?php

declare(strict_types=1);

namespace app\common\job\ResourceHub;

use app\common\service\ConfigService;
use app\common\service\resourcehub\ResourceHubCatalogService;
use app\common\service\resourcehub\ResourceSiteUrlNormalizer;
use think\facade\Db;
use think\facade\Queue;
use think\queue\Job;

/**
 * 资源站中心·自动健康检测调度任务（阶段 18N-A「资源站中心对齐 v10」计划
 * §2.3，18N-A 验收返工第 1 条）：由 `php think resource-hub:health-check`
 * 投递（队列 `collect.health_check`），在 worker 里按**正常缓存语义**
 * 取云端目录（`ResourceHubCatalogService::fetchSites()`——缓存有效直接
 * 用缓存，过期/为空才出站拉取，远端失败/解密失败/格式非法均回退备份），
 * 合并自定义站点（`ext_provider`），筛出到期未检测的站点逐条投递
 * `app\common\job\ResourceHub\CheckJob`。
 *
 * **返工背景**：18N-A 首版实现让命令自己读
 * `fetchSitesFromCacheOnly()`（只读缓存/备份，不出站），本意是遵守计划
 * 硬约束 5「定时命令自身不出站」。但那条约束管的是 `schedule:tick`
 * 同步执行的命令本身不能因为逐个探测几十个站点而拖住整轮调度，**不是**
 * 禁止刷新目录——按首版实现，全新安装/没人打开过资源站中心页面时缓存与
 * 备份均为空，每小时自动检测会永远检测不到任何云端站点，「每小时自动
 * 检测」形同虚设。修法是把目录拉取挪到 worker 异步执行的本任务里：
 * 命令本身仍然只做一次 `Queue::push()`，不发起任何出站请求；真正可能
 * 触发一次远端拉取的 `fetchSites()` 调用在这里（worker 进程，不占用
 * `schedule:tick` 的同步调度窗口）。
 */
final class DispatchJob
{
    public function __construct(
        private readonly ResourceHubCatalogService $catalogService,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @param array<never, never> $data 未使用——由 `resource-hub:health-check` 投递时不带参数
     */
    public function fire(Job $job, array $data): void
    {
        $intervalHours = (int) $this->configService->get('collect')['health_check_interval_hours'];
        $threshold     = date('Y-m-d H:i:s', time() - $intervalHours * 3600);

        $sites = [];
        foreach ($this->catalogService->fetchSites()['sites'] as $site) {
            $url = (string) ($site['url'] ?? '');
            if ($url === '') {
                continue;
            }
            $sites[ResourceSiteUrlNormalizer::hash($url)] = [
                'url' => $url, 'type' => (int) ($site['type'] ?? 1), 'appid' => '', 'appkey' => '', 'param' => '',
            ];
        }

        foreach (Db::name('ext_provider')->select()->toArray() as $row) {
            $conf = (array) json_decode((string) $row['conf'], true);
            $url  = (string) ($conf['url'] ?? '');
            if ($url === '') {
                continue;
            }
            $sites[ResourceSiteUrlNormalizer::hash($url)] = [
                'url'    => $url,
                'type'   => (int) ($conf['collect_type'] ?? 1),
                'appid'  => (string) ($conf['appid'] ?? ''),
                'appkey' => (string) ($conf['appkey'] ?? ''),
                'param'  => (string) ($conf['param'] ?? ''),
            ];
        }

        $dueHashes = Db::name('resource_site_check')
            ->whereIn('url_hash', array_keys($sites))
            ->where('checked_at', '>=', $threshold)
            ->column('url_hash');
        $notDueHashes = array_flip($dueHashes);

        foreach ($sites as $hash => $site) {
            if (isset($notDueHashes[$hash])) {
                continue;
            }
            Queue::push(CheckJob::class, $site, 'collect.health_check');
        }

        $job->delete();
    }
}
