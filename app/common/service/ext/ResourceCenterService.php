<?php

declare(strict_types=1);

namespace app\common\service\ext;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\CollectService;
use think\facade\Db;

/**
 * 资源中心（阶段 8「采集与数据交换」计划任务包 8E，v11 取舍 11：只读的
 * provider 列表 + 「加入采集」）。只读列表复用 `ext_provider` 数据，附带
 * `ext_sync_log` 最近一条同步结果；「加入采集」按 provider 的 `conf` 生成
 * 一条 `collect` 记录，**不绕过 `CollectService::create()` 直接写库**
 * （强制约束 6：入库走白名单 Service）。
 *
 * 幂等：同一 provider 的 `conf.url` + `conf.mid` 已经存在对应 `collect`
 * 记录时直接返回该记录，不重复创建（`collect` 表本身没有 `url`+`mid`
 * 的唯一索引，这里在应用层查重——`collect` 是站长配置表，只有后台这一个
 * 写入入口，「重复加入同一 provider」是本功能唯一关心的并发场景，没有
 * 采集执行那种高频写入竞态，查重后再插入足够安全，不需要额外加唯一索引
 * 这种影响面更大的迁移变更）。
 */
final class ResourceCenterService
{
    public function __construct(
        private readonly ExtProviderService $providerService,
        private readonly CollectService $collectService,
    ) {
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listProviders(int $page, int $perPage): array
    {
        $result = $this->providerService->list($page, $perPage);

        $items = array_map(function (array $provider): array {
            $lastLog = Db::name('ext_sync_log')
                ->where('provider_code', $provider['code'])
                ->order('id', 'desc')
                ->find();

            return [
                'id'        => $provider['id'],
                'code'      => $provider['code'],
                'name'      => $provider['name'],
                'enabled'   => $provider['enabled'],
                'type'      => $provider['type'],
                'last_sync' => $lastLog === null ? null : [
                    'status'     => (int) $lastLog['status'] === 1 ? 'success' : 'failed',
                    'msg'        => (string) $lastLog['msg'],
                    'total'      => (int) $lastLog['total'],
                    'success'    => (int) $lastLog['success'],
                    'created_at' => $lastLog['created_at'],
                ],
            ];
        }, $result['items']);

        return ['items' => $items, 'total' => $result['total']];
    }

    /**
     * @return array{collect: array<string, mixed>, created: bool}
     */
    public function addToCollect(int $providerId): array
    {
        $provider = $this->providerService->findRaw($providerId);
        if ((string) $provider['type'] !== ExtProviderService::TYPE_API) {
            throw new ApiException(ErrorCode::ExtProviderTypeUnsupported);
        }

        $conf = (array) json_decode((string) $provider['conf'], true);
        $url  = (string) ($conf['url'] ?? '');
        $mid  = (int) ($conf['mid'] ?? 0);

        $existing = Db::name('collect')->where('url', $url)->where('mid', $mid)->find();
        if ($existing !== null) {
            return ['collect' => $this->collectService->detail((int) $existing['id']), 'created' => false];
        }

        $collect = $this->collectService->create([
            'name'   => (string) $provider['name'],
            'url'    => $url,
            'type'   => (int) ($conf['collect_type'] ?? 1),
            'mid'    => $mid,
            'appid'  => (string) ($conf['appid'] ?? ''),
            'appkey' => (string) ($conf['appkey'] ?? ''),
            'param'  => (string) ($conf['param'] ?? ''),
        ]);

        return ['collect' => $collect, 'created' => true];
    }
}
