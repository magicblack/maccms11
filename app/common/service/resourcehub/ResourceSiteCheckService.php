<?php

declare(strict_types=1);

namespace app\common\service\resourcehub;

use app\common\enum\CollectCheckError;
use app\common\enum\CollectCheckStatus;
use app\common\service\collect\CollectService;
use think\facade\Db;

/**
 * 按 URL 检测资源站并落库（阶段 18N-A「资源站中心对齐 v10」计划 §2.2）。
 *
 * 与阶段 18M `CollectService::recordCheckResult()`（按 `collect.id` 落库）
 * 是两张不同的表——本类落 `resource_site_check`（按 URL 归一化 hash 落
 * 库，覆盖云端目录站点/自定义站点这些不一定已经加入 `collect` 的地址），
 * 但**状态取值与失败归类词完全复用** `CollectCheckStatus`/
 * `CollectCheckError`，不另起一套词表。
 *
 * `syncCollectRow()` 实现计划硬约束 4：若被检测的 URL 同时存在于
 * `collect` 表，顺带把那一行的 18M 检测四列也更新成同一次结论，保证
 * 资源站中心与采集页看到的是同一个结果，不会一边显示正常一边显示失败。
 */
final class ResourceSiteCheckService
{
    public function __construct(private readonly CollectService $collectService)
    {
    }

    /**
     * 落库一次检测结果，返回本次 `checked_at`（同
     * `CollectService::recordCheckResult()` 的约定：由调用方原样回显，
     * 避免控制器再另算一次时间戳与落库值产生秒级漂移）。
     */
    public function recordCheckResult(string $url, CollectCheckStatus $status, ?int $latencyMs, ?CollectCheckError $errorKind): string
    {
        $urlHash   = ResourceSiteUrlNormalizer::hash($url);
        $checkedAt = date('Y-m-d H:i:s');
        $now       = $checkedAt;

        $existing   = Db::name('resource_site_check')->where('url_hash', $urlHash)->find();
        $attributes = [
            'url_hash'         => $urlHash,
            'url'              => $url,
            'check_status'     => $status->value,
            'checked_at'       => $checkedAt,
            'check_latency_ms' => $latencyMs,
            'check_error'      => $errorKind === null ? '' : $errorKind->value,
            'updated_at'       => $now,
        ];

        if ($existing === null) {
            $attributes['created_at'] = $now;
            Db::name('resource_site_check')->insert($attributes);
        } else {
            Db::name('resource_site_check')->where('id', $existing['id'])->update($attributes);
        }

        $this->syncCollectRow($url, $status, $latencyMs, $errorKind);

        return $checkedAt;
    }

    /**
     * 若该 URL 同时存在于 `collect` 表，顺带更新那一行的 18M 检测四列
     * （计划硬约束 4）。没有命中什么都不做——不是每个被检测的资源站都
     * 已经加入采集，这不是错误。
     */
    private function syncCollectRow(string $url, CollectCheckStatus $status, ?int $latencyMs, ?CollectCheckError $errorKind): void
    {
        $collect = Db::name('collect')->where('url', $url)->find();
        if ($collect === null) {
            return;
        }

        $this->collectService->recordCheckResult((int) $collect['id'], $status, $latencyMs, $errorKind);
    }

    /**
     * @return array{status: int, checked_at: string|null, latency_ms: int|null, error: string}
     */
    public function currentResult(string $url): array
    {
        $row = Db::name('resource_site_check')->where('url_hash', ResourceSiteUrlNormalizer::hash($url))->find();
        if ($row === null) {
            return ['status' => CollectCheckStatus::Unknown->value, 'checked_at' => null, 'latency_ms' => null, 'error' => ''];
        }

        return [
            'status'     => (int) $row['check_status'],
            'checked_at' => $row['checked_at'],
            'latency_ms' => $row['check_latency_ms'] === null ? null : (int) $row['check_latency_ms'],
            'error'      => (string) $row['check_error'],
        ];
    }
}
