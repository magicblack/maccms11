<?php

declare(strict_types=1);

namespace app\common\service\aichat\external;

use think\facade\Db;
use Throwable;

/**
 * 站外目录的库读写（v10 `ExternalSourceRepository`），落 `ext_provider`/`ext_search_cache`/`ext_source_item`/`ext_sync_job`/`ext_sync_log`。
 *
 * **与 v10 的差异**：(类别 1) v11 表用 datetime 列、v10 是 unix 时间戳；v11 `ext_provider` 没有 `provider_*` 前缀列，快照行 `type` 记 `federation`
 * （列注释的取值之一，v10 记 `api`——`api` 在 v11 是「可加入采集的自定义资源站」，混用会让资源中心把它当成可采集站点）；文本列按列宽截断
 * （title 255、subtitle 255、snippet/url/cover 500、release_date 20），v10 的 MySQL 列更宽；(类别 2) 快照 `conf` **不含 `api_key`**
 * （v10 把整份配置连密钥原样写进 `ext_provider.provider_conf`）。写入「先插后改」靠唯一索引（`uk_code`/`uk_provider_item`/`uk_cache_key`）兜并发，
 * 插入撞唯一键即改走 UPDATE。
 *
 * **与 v10 的差异**：(类别 1) v10 没有 8E 的 `collect:dispatch-due`/`SyncJob` 调度链，v11 的 `ext_sync_job` 表与它共用，
 * 所以联合同步的任务用独立类型 {@see self::FEDERATION_JOB_TYPE}，取到期任务也只取这个类型，8E 站长建的 `feed_recent` 任务不受影响；
 * 快照不覆盖同 code 但 `type` 不是 `federation` 的 8E 数据源行，被占用的 code 也不落条目、不建任务；(类别 2) `saveItems` 只落 http(s) 条目链接、非 http(s) 封面落空串（与对话输出同口径，v10 原样落库）。
 */
final class ExternalSourceRepository
{
    /** 联合同步任务的类型。8E 的 `collect:dispatch-due`/`SyncJob` 一律不处理这个类型。 */
    public const FEDERATION_JOB_TYPE = 'federation_recent';

    /**
     * @param array<string, mixed> $conf 不含密钥
     *
     * @return bool 该 code 是否归联合同步所有；`false` = 被 8E 资源站占用，调用方不得把条目落到这个 code 名下、不得为它建任务
     */
    public function saveProviderSnapshot(string $code, string $name, bool $enabled, array $conf): bool
    {
        $code = strtolower(trim($code));
        if ($code === '') {
            return false;
        }
        $existing = Db::name('ext_provider')->where('code', $code)->find();
        if ($existing !== null && (string) $existing['type'] !== 'federation') {
            // 站长用 8E 建了同 code 的资源站：不覆盖它的 type 与 conf（含 url/appkey）。
            return false;
        }
        $now  = date('Y-m-d H:i:s');
        $data = [
            'name' => mb_substr($name, 0, 80), 'enabled' => $enabled ? 1 : 0, 'type' => 'federation',
            'conf' => json_encode($conf, JSON_UNESCAPED_UNICODE), 'updated_at' => $now,
        ];
        $this->upsert('ext_provider', ['code' => $code], $data, $now);

        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getSearchCache(string $cacheKey): array
    {
        $row = Db::name('ext_search_cache')->where('cache_key', $cacheKey)->find();
        if ($row === null || ($row['expire_at'] !== null && strtotime((string) $row['expire_at']) < time())) {
            return [];
        }
        $payload = json_decode((string) $row['result_payload'], true);

        return is_array($payload) ? array_values($payload) : [];
    }

    /**
     * @param list<array<string, mixed>> $results
     */
    public function saveSearchCache(string $cacheKey, string $queryWord, int $queryMid, string $providerCode, array $results, int $ttl): void
    {
        $now  = date('Y-m-d H:i:s');
        $data = [
            'query_word'   => mb_substr($queryWord, 0, 255), 'query_mid' => $queryMid, 'provider_code' => $providerCode,
            'result_total' => count($results), 'result_payload' => json_encode($results, JSON_UNESCAPED_UNICODE),
            'expire_at'    => date('Y-m-d H:i:s', time() + max(60, $ttl)), 'updated_at' => $now,
        ];
        $this->upsert('ext_search_cache', ['cache_key' => $cacheKey], $data, $now);
    }

    /**
     * @param list<array<string, mixed>> $items v10 `item_*` 行
     *
     * @return int 写入（新增或更新）条数；没有 `item_key` 的行、条目链接不是 http(s) 的行跳过
     */
    public function saveItems(string $providerCode, array $items): int
    {
        $now   = date('Y-m-d H:i:s');
        $saved = 0;
        foreach ($items as $item) {
            $key = trim((string) ($item['item_key'] ?? ''));
            $url = trim((string) ($item['item_url'] ?? ''));
            if ($key === '' || !ExternalSourceHttp::isHttpUrl($url)) {
                continue;
            }
            $cover = trim((string) ($item['item_cover'] ?? ''));
            $data  = [
                'mid'          => (int) ($item['item_mid'] ?? 0),
                'title'        => mb_substr((string) ($item['item_title'] ?? ''), 0, 255),
                'subtitle'     => mb_substr((string) ($item['item_subtitle'] ?? ''), 0, 255),
                'snippet'      => mb_substr((string) ($item['item_snippet'] ?? ''), 0, 500),
                'url'          => mb_substr($url, 0, 500),
                'cover'        => ExternalSourceHttp::isHttpUrl($cover) ? mb_substr($cover, 0, 500) : '',
                'score'        => max(0.0, min(9999.0, (float) ($item['item_score'] ?? 0))),
                'release_date' => mb_substr((string) ($item['item_release_date'] ?? ''), 0, 20),
                'payload'      => ($item['item_payload'] ?? '') === '' ? null : (string) $item['item_payload'],
                'updated_at'   => $now,
            ];
            $this->upsert('ext_source_item', ['provider_code' => $providerCode, 'item_key' => mb_substr($key, 0, 128)], $data, $now);
            $saved++;
        }

        return $saved;
    }

    public function upsertSyncJob(string $providerCode, int $interval): void
    {
        $providerCode = strtolower(trim($providerCode));
        if ($providerCode === '') {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $job = Db::name('ext_sync_job')->where('provider_code', $providerCode)->where('type', self::FEDERATION_JOB_TYPE)->find();
        if ($job === null) {
            Db::name('ext_sync_job')->insert([
                'provider_code' => $providerCode, 'type' => self::FEDERATION_JOB_TYPE, 'status' => 1, 'param' => null, 'interval_sec' => max(300, $interval),
                'retry'         => 0, 'last_run_at' => null, 'next_run_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);

            return;
        }
        Db::name('ext_sync_job')->where('id', (int) $job['id'])->update(['status' => 1, 'interval_sec' => max(300, $interval), 'updated_at' => $now]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getDueSyncJobs(string $providerCode = ''): array
    {
        $query = Db::name('ext_sync_job')->where('type', self::FEDERATION_JOB_TYPE)->where('status', 1)->where('next_run_at', '<=', date('Y-m-d H:i:s'));
        if ($providerCode !== '') {
            $query->where('provider_code', strtolower(trim($providerCode)));
        }

        return array_values($query->order('next_run_at', 'asc')->order('id', 'asc')->select()->toArray());
    }

    public function updateJobSchedule(int $jobId, int $interval, int $retry): void
    {
        Db::name('ext_sync_job')->where('id', $jobId)->update([
            'last_run_at' => date('Y-m-d H:i:s'), 'next_run_at' => date('Y-m-d H:i:s', time() + max(300, $interval)),
            'retry'       => max(0, min(255, $retry)), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function addSyncLog(int $jobId, string $providerCode, bool $ok, string $msg, int $total, int $success): void
    {
        Db::name('ext_sync_log')->insert([
            'job_id' => $jobId, 'provider_code' => $providerCode, 'status' => $ok ? 1 : 0, 'msg' => mb_substr($msg, 0, 1000),
            'total'  => max(0, $total), 'success' => max(0, $success), 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param array<string, mixed> $where 唯一键
     * @param array<string, mixed> $data
     */
    private function upsert(string $table, array $where, array $data, string $now): void
    {
        $query = Db::name($table)->where($where);
        if ($query->find() !== null) {
            Db::name($table)->where($where)->update($data);

            return;
        }
        try {
            Db::name($table)->insert($where + $data + ['created_at' => $now]);
        } catch (Throwable) {
            // 并发下另一个请求刚插入同一唯一键：改走 UPDATE。
            Db::name($table)->where($where)->update($data);
        }
    }
}
