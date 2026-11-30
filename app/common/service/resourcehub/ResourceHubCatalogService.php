<?php

declare(strict_types=1);

namespace app\common\service\resourcehub;

use app\common\service\collect\CollectSourceClient;
use think\facade\Cache;
use think\facade\Config;

/**
 * 云端资源站目录（阶段 18N-A「资源站中心对齐 v10」计划 §2.1）：拉取
 * `config('resource_hub.cloud_api_url')`（AES-256-CBC 加密的 `sites.json`）
 * → 解密 → 严格格式校验（照 v10 `validateCloudSitesFormat()`）→ 按分类
 * 分组。
 *
 * 缓存语义照抄 v10 `fetchCloudSites()`/`fallbackCloudCache()` 的三层
 * 结构，但**全部落 Valkey**（`think\facade\Cache` 默认驱动，见
 * config/cache.php——兜底值是 redis，不是 file），不落本地磁盘：
 *
 * - 主缓存（`cache_ttl`，默认 3 小时）：命中且非空直接返回，不请求远端。
 * - 备份缓存（`backup_ttl`，默认 30 小时）：主缓存过期后请求远端失败/
 *   解密失败/格式非法时的回退，**不清空**——远端抖动不应该让后台资源站
 *   中心突然变成空目录。
 * - hash 记录（`hash_ttl`，默认 9 小时）：远端数据内容未变时只延长主缓存
 *   TTL，不重复覆盖备份缓存与 hash 记录本身（避免每次拉取都无意义地
 *   刷新备份的"最后已知良好"时间戳）。
 *
 * 远端 HTTP 拉取经 `ResourceHubCloudClientInterface`（默认实现
 * `SafeHttpResourceHubCloudClient`，经 `SafeHttpClient` 出站防线），
 * 测试可注入替身，不需要真实网络（阶段 18N-A 计划验收标准 2）。
 *
 * `type` 编号翻译（阶段 18N-A2）：云端 `sites.json` 的 `type` 是 v10
 * 编号（`1`=XML、`2`=JSON），与 v11 `CollectSourceClient::TYPE_*`
 * 编号相反。`fetchSites()` 的每一条返回路径都经 `toCollectType()`
 * 翻译成 v11 编号后再返回，下游一律直接使用返回值，不单独处理编号。
 */
final class ResourceHubCatalogService
{
    private const CACHE_KEY  = 'resource_hub:cloud_sites';
    private const BACKUP_KEY = 'resource_hub:cloud_sites:backup';
    private const HASH_KEY   = 'resource_hub:cloud_sites:hash';

    /** v10 固定分类顺序（阶段 18N-A 计划 §2.1），custom 由调用方另行追加。 */
    public const CATEGORY_ORDER = ['main', 'vod', 'short', 'anime', 'art', 'midnight'];

    public function __construct(
        private readonly ResourceHubCloudClientInterface $cloudClient = new SafeHttpResourceHubCloudClient(),
    ) {
    }

    /**
     * @return array{sites: array<int, array<string, mixed>>, cloud_unavailable: bool}
     */
    public function fetchSites(): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached) && $cached !== []) {
            return ['sites' => self::translateSites($cached), 'cloud_unavailable' => false];
        }

        $raw = $this->cloudClient->fetch((string) Config::get('resource_hub.cloud_api_url'));
        if ($raw === null) {
            return $this->fallback();
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload) || empty($payload['data']) || empty($payload['iv'])) {
            return $this->fallback();
        }

        $decrypted = openssl_decrypt(
            (string) base64_decode((string) $payload['data'], true),
            'AES-256-CBC',
            (string) Config::get('resource_hub.encrypt_key'),
            OPENSSL_RAW_DATA,
            (string) base64_decode((string) $payload['iv'], true),
        );
        if ($decrypted === false) {
            return $this->fallback();
        }

        $sites = json_decode($decrypted, true);
        if (!self::validateFormat($sites)) {
            return $this->fallback();
        }

        $ttl       = (int) Config::get('resource_hub.cache_ttl');
        $newHash   = md5($decrypted);
        $knownHash = Cache::get(self::HASH_KEY);

        if (is_string($knownHash) && $knownHash === $newHash) {
            // 内容未变：只续期主缓存，不重复覆盖备份缓存 / hash 记录。
            Cache::set(self::CACHE_KEY, $sites, $ttl);

            return ['sites' => self::translateSites($sites), 'cloud_unavailable' => false];
        }

        Cache::set(self::CACHE_KEY, $sites, $ttl);
        Cache::set(self::BACKUP_KEY, $sites, (int) Config::get('resource_hub.backup_ttl'));
        Cache::set(self::HASH_KEY, $newHash, (int) Config::get('resource_hub.hash_ttl'));

        return ['sites' => self::translateSites($sites), 'cloud_unavailable' => false];
    }

    /**
     * 严格校验（照 v10 `validateCloudSitesFormat()`）：非空数组，每一项
     * 都是数组且 `name`/`url` 非空，`url` 必须是 `http`/`https` 绝对地址。
     * 格式非法时**不写任何缓存**，由调用方回退旧数据——这条校验是本包
     * 计划文档 §5.3 敏感性验证第 1 条要守住的最后一道防线，去掉它会让
     * 一个格式错误的远端响应把目录整体清空或写入半成品数据。
     */
    public static function validateFormat(mixed $sites): bool
    {
        if (!is_array($sites) || $sites === []) {
            return false;
        }

        foreach ($sites as $site) {
            if (!is_array($site)) {
                return false;
            }
            if (!isset($site['name'], $site['url']) || $site['name'] === '' || $site['url'] === '') {
                return false;
            }
            if (!is_string($site['url']) || preg_match('#^https?://#i', $site['url']) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, array<string, mixed>> $sites
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function group(array $sites): array
    {
        $grouped = [];
        foreach (self::CATEGORY_ORDER as $category) {
            $grouped[$category] = [];
        }

        foreach ($sites as $site) {
            $category = (string) ($site['category'] ?? '');
            // 18N-A 验收返工第 2 条：未知分类不再丢弃——v10
            // `ResourceHub::index()` 对未知分类同样单独成组展示
            // （`$categoryNames[$cat] ?? $cat`，组名直接用原始分类值）。
            // 直接丢弃的后果是云端哪天新增一个分类，这批站点会在界面上
            // 静默消失，站长完全看不到。未知分类组按首次出现顺序追加在
            // `$grouped` 末尾，落在固定六类之后（调用方 `catalog()` 再把
            // `custom` 追加在最后，顺序即为「六个固定分类, 未知分类…,
            // custom」）。
            if (!array_key_exists($category, $grouped)) {
                $grouped[$category] = [];
            }
            $grouped[$category][] = $site;
        }

        return $grouped;
    }

    /**
     * @return array{sites: array<int, array<string, mixed>>, cloud_unavailable: bool}
     */
    private function fallback(): array
    {
        $backup = Cache::get(self::BACKUP_KEY);
        if (is_array($backup) && $backup !== []) {
            Cache::set(self::CACHE_KEY, $backup, (int) Config::get('resource_hub.cache_ttl'));

            return ['sites' => self::translateSites($backup), 'cloud_unavailable' => false];
        }

        return ['sites' => [], 'cloud_unavailable' => true];
    }

    /**
     * 阶段 18N-A2「资源站目录接口类型编号翻译」：唯一的翻译点。云端
     * `sites.json` 的 `type` 沿用 v10 编号（`1`=XML、`2`=JSON，缺省按
     * `'2'`，见 v10 `ResourceHub::index()` 的 `$site['type'] ?? '2'` 与
     * `getTypes()` 的 `if ($type == '2')` 走 JSON 解析），与 v11
     * `CollectSourceClient`/`collect.type` 的编号（`TYPE_JSON=1`、
     * `TYPE_XML=2`）正好相反。非法/缺省值一律回落 `TYPE_JSON`，对齐 v10
     * 的缺省 `'2'`。
     */
    public static function toCollectType(mixed $v10Type): int
    {
        if (is_array($v10Type)) {
            return CollectSourceClient::TYPE_JSON;
        }

        return match ((string) $v10Type) {
            '1'     => CollectSourceClient::TYPE_XML,
            '2'     => CollectSourceClient::TYPE_JSON,
            default => CollectSourceClient::TYPE_JSON,
        };
    }

    /**
     * 把一批云端目录原始站点（v10 编号）的 `type` 翻译成 v11 编号。只在
     * `fetchSites()` 的每一条返回路径（主缓存命中/远端新拉/备份回退）调用
     * 一次；缓存里始终存远端原始数据（v10 编号），不存翻译后的结果，避免
     * "缓存存翻译后、读出再翻译一次"的双重翻译。
     *
     * @param array<int, array<string, mixed>> $sites
     *
     * @return array<int, array<string, mixed>>
     */
    private static function translateSites(array $sites): array
    {
        return array_map(
            static function (array $site): array {
                $site['type'] = self::toCollectType($site['type'] ?? null);

                return $site;
            },
            $sites,
        );
    }
}
