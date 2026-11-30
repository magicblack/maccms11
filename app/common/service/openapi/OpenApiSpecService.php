<?php

declare(strict_types=1);

namespace app\common\service\openapi;

use app\common\util\ContractFiles;
use RedisException;
use Symfony\Component\Yaml\Yaml;
use think\App;
use think\facade\Cache;
use think\facade\Log;

/**
 * 对外文档端点（阶段 15「API 平台」计划任务包 15D「对外端点编排与文档」，
 * v11 取舍 5）：`GET /openapi/v1/spec` 直接吐 `docs/contracts/openapi.yaml`
 * 的过滤子集，不手写第二份文档——契约是单一来源，手写第二份必然漂移
 * （v10 `ApiDoc.php` 就是这么漂移的，取舍 5 原文）。
 *
 * **过滤规则**：只保留 `paths` 里至少一个 HTTP 方法的 `tags` 命中
 * `EXTERNAL_TAG`（`openapi-v1`）的路径项，其余（含全部 `/admin/*`、
 * `/api/*` 端点）一律不出现在返回结果里——验收标准第 7 条要求这个集合与
 * `openapi.yaml` 里带这个 tag 的 `paths` 键集合逐个相等，两侧都从同一份
 * YAML 源头算出来，不会漂移。`openapi`/`info`/`servers`/`components` 原样
 * 透出（不裁剪）：这几段不含任何端点路径信息，`components` 里的
 * schema/response `$ref` 需要保持完整才能让第三方按这份文档自解析，裁剪
 * 反而增加"引用悬空"的风险，对"不泄露后台端点"这条真正的安全诉求没有
 * 任何帮助。
 *
 * **缓存**：源文件 1.4MB+/36000+ 行，`Yaml::parseFile()` 每次请求都重新
 * 解析代价明显，而这份文档只随发布变化（同一个部署周期内内容恒定）——
 * 按 `ProvideService` 既有先例存 Valkey，`CACHE_TTL_SECONDS` 到期后自然
 * 用新内容重建，不需要额外的失效机制（这份文件不经任何后台写接口修改，
 * 没有"写操作后必须精确失效"的取舍 7 式要求）。
 */
final class OpenApiSpecService
{
    /** `docs/contracts/openapi.yaml` 里标记"对外可见"的 tag。 */
    public const EXTERNAL_TAG = 'openapi-v1';

    private const CACHE_KEY = 'openapi:spec:v1';

    private const CACHE_TTL_SECONDS = 3600;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function filtered(): array
    {
        // Valkey 不可达时退化为「直接解析、不回写」（阶段 19V-2，同
        // `CacheKey::get()`/`put()` 的降级论证）：源文件 1.4MB+，解析代价
        // 明显但仍是有界的一次性开销，不能让公开文档端点因为缓存基础设施
        // 故障而 500。
        try {
            /** @var array<string, mixed>|null $cached */
            $cached = Cache::store('redis')->get(self::CACHE_KEY);
        } catch (RedisException $e) {
            Log::warning('OpenApiSpecService::filtered() 读取 Valkey 失败，降级为直接解析：' . $e->getMessage());
            $cached = null;
        }

        if ($cached !== null) {
            return $cached;
        }

        $result = $this->build();

        try {
            Cache::store('redis')->set(self::CACHE_KEY, $result, self::CACHE_TTL_SECONDS);
        } catch (RedisException $e) {
            Log::warning('OpenApiSpecService::filtered() 写入 Valkey 失败，放弃回写：' . $e->getMessage());
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function build(): array
    {
        /** @var array<string, mixed> $document */
        $document = Yaml::parseFile($this->specFilePath());

        $paths = [];
        /** @var array<string, mixed> $allPaths */
        $allPaths = (array) ($document['paths'] ?? []);
        foreach ($allPaths as $path => $operations) {
            if (is_array($operations) && self::hasExternalTag($operations)) {
                $paths[$path] = $operations;
            }
        }

        return [
            'openapi'    => $document['openapi'] ?? '3.1.0',
            'info'       => $document['info']    ?? [],
            'servers'    => $document['servers'] ?? [],
            'paths'      => $paths,
            'components' => $document['components'] ?? [],
        ];
    }

    private function specFilePath(): string
    {
        // ：发布包不含 `docs/`，由发布构建复制到 `app/common/resource/contracts/`，见 ContractFiles。
        return ContractFiles::path($this->app->getRootPath(), 'openapi.yaml');
    }

    /**
     * @param array<string, mixed> $operations 某一个 path 下按 HTTP 方法组织的操作集合
     */
    private static function hasExternalTag(array $operations): bool
    {
        foreach ($operations as $operation) {
            if (!is_array($operation)) {
                continue;
            }

            /** @var array<int, mixed> $tags */
            $tags = (array) ($operation['tags'] ?? []);
            if (in_array(self::EXTERNAL_TAG, $tags, true)) {
                return true;
            }
        }

        return false;
    }
}
