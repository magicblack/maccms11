<?php

declare(strict_types=1);

namespace app\common\service\search;

use app\common\service\ConfigService;
use RuntimeException;
use think\facade\Config;

/**
 * 阶段 5D-1「索引与同步管道」计划：Meilisearch REST API 的最小手写 curl
 * 客户端。与 v10 `MeilisearchHttp.php` 同一路数——纯手写 curl，本仓库
 * `composer.json` 未引入官方 SDK（`meilisearch/meilisearch-php`），照
 * `MeiliPing.php`（5D-0）已经确立的骨架延伸：host/port/timeout 走
 * `ConfigService::get('meili')`；密钥见 {@see apiKeyOf()}（：`.env` 优先，
 * 其次后台 `meili.api_key`，不回显）。
 *
 * **只做传输层**，不做降级判断——每个方法失败时统一抛 `RuntimeException`
 * （连接失败/超时/非 2xx 状态码/响应体无法解析 JSON 均视为失败），把「失败
 * 要不要吞、吞了要不要记日志」这类决策留给调用方（`MeiliSyncService`/
 * `MeiliReindex` 命令），与 `MeiliPing::ping()` 把 try/catch 放在
 * `execute()` 外层是同一分工原则。
 *
 * 5D-2 才会做的降级/熔断（连续失败后跳过请求直接回退 MySQL）不在本类
 * 职责内——本类只负责单次请求的成败判定。
 */
final class MeiliClient
{
    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * 供 `MeiliReindex` 展示当前索引地址/进度用，不含鉴权信息。
     */
    public function baseUrl(): string
    {
        return self::baseUrlOf($this->configService->get('meili'));
    }

    /**
     * ：协议取 `meili.scheme`（v10 `meilisearch.host` 本身带协议）。`MeiliPing` 共用。
     *
     * @param array<string, mixed> $config `ConfigService::get('meili')`
     */
    public static function baseUrlOf(array $config): string
    {
        return sprintf('%s://%s:%d', (string) $config['scheme'] === 'https' ? 'https' : 'http', (string) $config['host'], (int) $config['port']);
    }

    /**
     * ：请求用的密钥——`.env` 的 `MEILI_MASTER_KEY`（`config/meili.php`）非空时优先，否则用后台 `meili.api_key`
     * （v10 `meilisearch.api_key`，迁移带过来）。`MeiliPing` 共用。
     *
     * @param array<string, mixed> $config `ConfigService::get('meili')`
     */
    public static function apiKeyOf(array $config): string
    {
        $env = trim((string) Config::get('meili.master_key', ''));

        return $env !== '' ? $env : trim((string) ($config['api_key'] ?? ''));
    }

    /**
     * 状态面板用：密钥来源（`env`/`config`/`none`）与末 6 位（v10 `meili_key_tail`），不返回完整密钥。
     *
     * @return array{source: string, tail: string}
     */
    public function keyInfo(): array
    {
        $config = $this->configService->get('meili');
        $key    = self::apiKeyOf($config);
        $source = $key === '' ? 'none' : (trim((string) Config::get('meili.master_key', '')) !== '' ? 'env' : 'config');

        return ['source' => $source, 'tail' => $key === '' ? '' : substr($key, -6)];
    }

    /**
     * ：照 v10 `MeilisearchHttp.php:26-27`，https 且 `ssl_verify` 关闭时不校验证书（自签名内网实例）。
     * 其余情况返回空数组，沿用 curl 默认（校验）。`MeiliPing` 共用。
     *
     * @param array<string, mixed> $config `ConfigService::get('meili')`
     *
     * @return array<int, mixed>
     */
    public static function tlsCurlOptions(array $config): array
    {
        if ((string) $config['scheme'] !== 'https' || (bool) $config['ssl_verify']) {
            return [];
        }

        return [CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0];
    }

    /**
     * 创建索引（若已存在，Meili 返回 409 `index_already_exists`，按成功处理——
     * 幂等，供全量重建/首次同步反复调用而不必先查是否存在）。
     */
    public function ensureIndex(string $uid, string $primaryKey): void
    {
        try {
            $this->request('POST', '/indexes', ['uid' => $uid, 'primaryKey' => $primaryKey]);
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(), 'index_already_exists')) {
                throw $e;
            }
        }
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed> Meili 的入队响应（含 `taskUid`， setup 据此等待任务）
     */
    public function updateSettings(string $uid, array $settings): array
    {
        return $this->request('PATCH', "/indexes/{$uid}/settings", $settings);
    }

    /**
     * （v10 `MeilisearchService::ensureIndex()` 先 GET 再建）：索引是否存在。
     */
    public function indexExists(string $uid): bool
    {
        try {
            $this->request('GET', "/indexes/{$uid}");

            return true;
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), '异常状态码 404')) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * （v10 `MeilisearchService::getSettings()`）：`GET /indexes/{uid}/settings`。
     *
     * @return array<string, mixed>
     */
    public function getSettings(string $uid): array
    {
        return $this->request('GET', "/indexes/{$uid}/settings");
    }

    /**
     * （v10 `MeilisearchService::waitForTask()`）：`GET /tasks/{taskUid}`。
     *
     * @return array<string, mixed>
     */
    public function getTask(int $taskUid): array
    {
        return $this->request('GET', '/tasks/' . $taskUid);
    }

    /**
     * `primaryKey=id` 作为查询参数显式指定——`MeiliDocumentMapper` 产出的
     * 文档同时有 `id`/`mid`/`rid`/`type_id`（部分类型还有 `vod_id`/`actor_id`）
     * 等多个以 `id` 结尾的字段，Meili 在索引首次建出来（还没有
     * `primaryKey`）时按文档字段自动推断主键会因为候选字段不唯一直接
     * 失败（`index_primary_key_multiple_candidates_found`），且**失败是
     * 异步任务级别的**——本方法的 HTTP 响应仍然是 202 已入队，不会在这里
     * 抛出异常，只有事后查 `/tasks` 才能看到。显式传 `primaryKey` 让 Meili
     * 在索引不存在时按这个值建索引，索引已存在时这个参数被忽略，两种情况
     * 都不会出错——是本类唯一负责「文档怎么建」的地方，`ensureIndex()`/
     * `primaryKey` 参数因此必须处处保持 `id` 这一个值。
     *
     * @param array<int, array<string, mixed>> $documents
     */
    public function addOrUpdateDocuments(string $uid, array $documents): void
    {
        if ($documents === []) {
            return;
        }

        $this->request('POST', "/indexes/{$uid}/documents?primaryKey=id", $documents);
    }

    /**
     * @param array<int, string> $ids
     */
    public function deleteDocuments(string $uid, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $this->request('POST', "/indexes/{$uid}/documents/delete-batch", $ids);
    }

    public function deleteAllDocuments(string $uid): void
    {
        $this->request('DELETE', "/indexes/{$uid}/documents");
    }

    /**
     * 按主键取单条文档，供 `meili:reindex` 之外的自检/测试核对索引内容
     * 用；不存在返回 `null`（不是异常）。
     *
     * @return array<string, mixed>|null
     */
    public function getDocument(string $uid, string $id): ?array
    {
        try {
            return $this->request('GET', "/indexes/{$uid}/documents/{$id}");
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), '异常状态码 404')) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * 阶段 5D-3「后台管理与自检」计划：`GET /version`，不依赖任何具体索引是否
     * 存在——供 `GET /admin/meili/status` 自检连通性用（与 `MeiliPing`
     * 命令探测的是同一个端点，`MeiliPing` 是 5D-0 独立写就的最小 CLI 骨架，
     * 保留不动；本方法只是把同一能力补进共用客户端供 HTTP 侧复用）。
     *
     * @return array<string, mixed> 原样返回 Meili 响应体（含 `pkgVersion`/`commitSha`）
     */
    public function version(): array
    {
        return $this->request('GET', '/version');
    }

    /**
     * 阶段 5D-3「后台管理与自检」计划：`GET /indexes?limit=...`，供孤儿索引
     * 检测（`MeiliOrphanIndexService`）枚举当前 Meili 实例上的全部索引。
     * 不做游标翻页——本仓库只会产生个位数的索引（每个 `config.lang.default`
     * 取值一个），默认 `limit` 已远超正常场景。
     *
     * @return array<int, array<string, mixed>>
     */
    public function listIndexes(int $limit = 100): array
    {
        $data = $this->request('GET', sprintf('/indexes?limit=%d', $limit));

        /** @var array<int, array<string, mixed>> $results */
        $results = is_array($data['results'] ?? null) ? $data['results'] : [];

        return $results;
    }

    /**
     * 阶段 5D-3「后台管理与自检」计划：`DELETE /indexes/{uid}`，供孤儿索引
     * 清理用。不存在的 uid Meili 返回 404，按成功处理——幂等，调用方
     * （`MeiliOrphanIndexService`）已经用「删前先查一遍现存列表」把关，这里
     * 只再兜底一层，避免"刚查完还没删就被别的地方顺手清掉"的竞态被当成
     * 报错。
     */
    public function deleteIndex(string $uid): void
    {
        try {
            $this->request('DELETE', "/indexes/{$uid}");
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(), '异常状态码 404')) {
                throw $e;
            }
        }
    }

    /**
     * @return array{numberOfDocuments: int, isIndexing: bool}
     */
    public function stats(string $uid): array
    {
        /** @var array<string, mixed> $data */
        $data = $this->request('GET', "/indexes/{$uid}/stats");

        return [
            'numberOfDocuments' => (int) ($data['numberOfDocuments'] ?? 0),
            'isIndexing'        => (bool) ($data['isIndexing'] ?? false),
        ];
    }

    /**
     * 阶段 5D-2「查询接入与降级」计划：`POST /indexes/{uid}/search`。只做
     * 传输层——不判断要不要发起这次请求（`search_only_wd`/熔断这些决策在
     * `MeiliSearchGateway`），也不重试；失败（含超时、非 2xx）同其余方法
     * 一样统一抛 `RuntimeException`，交调用方决定怎么降级。
     *
     * @param array<string, mixed> $params `q`/`filter`/`limit`/`offset`/
     *                                      `attributesToRetrieve` 等 Meili
     *                                      搜索请求体字段，由调用方拼好
     *
     * @return array<string, mixed> 原样返回 Meili 响应体（`hits`/
     *                               `estimatedTotalHits` 等）
     */
    public function search(string $uid, array $params): array
    {
        return $this->request('POST', "/indexes/{$uid}/search", $params);
    }

    /**
     * 阶段 5D-2「查询接入与降级」计划：`GET /tasks?indexUids=...&limit=...`，
     * 供 `MeiliTaskMonitor` 扫描**任务级失败**（HTTP 202 只代表入队，真正
     * 成败要查这个端点——5D-1 交付说明记录的 `index_primary_key_multiple_
     * candidates_found` 就是这类只在任务级别可见的失败）。默认按 uid 倒序
     * 返回最新的一批任务，不做游标翻页——`MeiliTaskMonitor` 自己按已见过的
     * 最大 uid 去重，不依赖这里的分页语义。
     *
     * @return array<int, array<string, mixed>>
     */
    public function listTasks(string $uid, int $limit = 100): array
    {
        $data = $this->request('GET', sprintf('/tasks?indexUids=%s&limit=%d', rawurlencode($uid), $limit));

        /** @var array<int, array<string, mixed>> $results */
        $results = is_array($data['results'] ?? null) ? $data['results'] : [];

        return $results;
    }

    /**
     * @param mixed $body
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, mixed $body = null): array
    {
        $config    = $this->configService->get('meili');
        $timeout   = (int) $config['timeout'];
        $masterKey = self::apiKeyOf($config);

        $url = self::baseUrlOf($config) . $path;

        if ($method === '') {
            throw new RuntimeException('HTTP 方法不能为空');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('无法初始化 HTTP 请求');
        }

        $headers = ['Accept: application/json'];
        if ($masterKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $masterKey;
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => $timeout,
        ] + self::tlsCurlOptions($config);

        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[]                   = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
        }

        curl_setopt_array($ch, $options);

        $responseBody = curl_exec($ch);
        $errno        = curl_errno($ch);
        $error        = curl_error($ch);
        $httpCode     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $responseBody === false) {
            throw new RuntimeException(sprintf('Meilisearch 不可达：%s', $error !== '' ? $error : ('curl errno ' . $errno)));
        }

        /** @var string $responseBody CURLOPT_RETURNTRANSFER=true 时 curl_exec 失败已在上面排除，剩下必为 string */

        if ($httpCode < 200 || $httpCode >= 300) {
            throw new RuntimeException(sprintf('Meilisearch 返回异常状态码 %d：%s', $httpCode, $responseBody));
        }

        if ($responseBody === '') {
            return [];
        }

        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Meilisearch 返回内容无法解析');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
