<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\service\ConfigService;
use think\facade\Log;

/**
 * `GET /admin/system/resources` 的业务逻辑。 起读 Valkey 里各节点的采样快照（`metric:sample-resources` 写入），
 * 按节点分列返回，并填充 MySQL/Valkey 服务类快照；读路径最多两次往返，请求内已判定不可用时由 `RawRedis::run()` 立即短路。
 *
 * **Valkey 不可用（不可达、读超时、key 类型被污染）时退回本进程即时值**（HM-1 的行为，CPU 与 QPS 因需要做差为 `null`），
 * 顶层 `stale=true`、`degraded=true`，不 500、不挂起。Valkey 可读但还没有任何节点快照（采样命令从未运行）时同样返回本进程
 * 即时值，但 `degraded=false`。
 *
 * 顶层 `stale`：降级，或任一节点超过 5 分钟没更新。`degraded`：这次没能读到 Valkey。
 */
final class SystemResourceService
{
    public function __construct(
        private readonly ConfigService $config,
        private readonly HostResourceProbe $probe,
        private readonly ResourceStateStore $store,
    ) {
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        $settings = $this->config->get('monitor');
        $scope    = $settings['resource_scope']      ?? 'auto';
        $paths    = $settings['resource_disk_paths'] ?? [];
        /** @var array<int, string> $paths */
        $paths = is_array($paths) ? $paths : [];

        $local = $this->probe->snapshot(['scope' => is_string($scope) ? $scope : 'auto', 'paths' => $paths]);

        // 请求内已判定 Valkey 不可用时，readAll() 经 RawRedis::run() 的请求内短路立即抛出，不再等读超时。
        try {
            $all = $this->store->readAll();
        } catch (ResourceStateUnavailableException $e) {
            Log::warning('资源快照读取失败，退回本进程即时值：' . $e->getMessage());

            return $this->withFlags($local, true, true);
        }
        if ($all['nodes'] === []) {
            return $this->withFlags($local, false, false);
        }

        $stale = false;
        foreach ($all['nodes'] as $node) {
            $stale = $stale || ($node['stale'] ?? false) === true;
        }
        $services = $all['services'] ?? [];

        return [
            'generated_at' => $local['generated_at'],
            'nodes'        => $all['nodes'],
            'services'     => [
                'mysql'  => is_array($services['mysql'] ?? null) ? $services['mysql'] : null,
                'valkey' => is_array($services['valkey'] ?? null) ? $services['valkey'] : null,
            ],
            'stale'    => $stale,
            'degraded' => false,
        ];
    }

    /**
     * @param array<string, mixed> $local
     *
     * @return array<string, mixed>
     */
    private function withFlags(array $local, bool $stale, bool $degraded): array
    {
        return $local + ['stale' => $stale, 'degraded' => $degraded];
    }
}
