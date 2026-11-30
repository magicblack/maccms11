<?php

declare(strict_types=1);

namespace app\common\service\apidoc;

use app\common\util\ContractFiles;
use RedisException;
use Symfony\Component\Yaml\Yaml;
use think\App;
use think\facade\Cache;
use think\facade\Log;

/**
 * 后台「API 文档」的 OpenAPI 文档。
 *
 * v10 把 `api.php` 的纯文本接口说明手写成一份 1158 行的 PHP 生成器；v11 不写第二份文档（手写必然漂移，同
 * `OpenApiSpecService` 的取舍），从两份契约现算：
 * - `docs/contracts/openapi.yaml` 里 `/api/` 开头的全部 path（前台原生接口），`components` 原样带上保证 `$ref` 可解析；
 * - `docs/contracts/legacy-entrypoints.md`（`api.php` 旧入口的唯一契约，按设计不进 openapi.yaml）：
 *   - 带「动作」表的控制器小节，每行一个 `/api.php/<controller>/<action>`，参数取「请求参数」列；
 *   - 带「参数」表的入口小节（`provide`/`receive`/`timming`/`monitor`），路径取「路径与方法」那一条。
 *
 * `servers[0].url` 是当前请求的协议、域名与安装子目录（v10 `apiBaseUrl()` 同义）。结果按 base URL 缓存 1 小时（同
 * v10）；Valkey 不可达时直接生成、不回写（同 `OpenApiSpecService` 的降级）。
 */
final class ApiDocSpecService
{
    private const CACHE_PREFIX = 'apidoc:spec:';

    private const CACHE_TTL_SECONDS = 3600;

    /** 旧入口方法不限；`receive` 是推送入库（v10 文档写 POST 表单），其余按 GET 查询串展示。 */
    private const POST_SECTIONS = ['receive'];

    public function __construct(private readonly App $app)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function spec(string $baseUrl): array
    {
        $key = self::CACHE_PREFIX . md5($baseUrl);
        try {
            /** @var array<string, mixed>|null $cached */
            $cached = Cache::store('redis')->get($key);
        } catch (RedisException $e) {
            Log::warning('ApiDocSpecService::spec() 读取 Valkey 失败，降级为直接生成：' . $e->getMessage());
            $cached = null;
        }
        if (is_array($cached)) {
            return $cached;
        }

        $spec = $this->build($baseUrl);

        try {
            Cache::store('redis')->set($key, $spec, self::CACHE_TTL_SECONDS);
        } catch (RedisException $e) {
            Log::warning('ApiDocSpecService::spec() 写入 Valkey 失败，放弃回写：' . $e->getMessage());
        }

        return $spec;
    }

    /**
     * @return array<string, mixed>
     */
    public function build(string $baseUrl): array
    {
        $root = $this->app->getRootPath();

        /** @var array<string, mixed> $document */
        $document = Yaml::parseFile(ContractFiles::path($root, 'openapi.yaml'));

        $paths    = [];
        $usedTags = [];
        foreach ((array) ($document['paths'] ?? []) as $path => $item) {
            if (!is_string($path) || !str_starts_with($path, '/api/') || !is_array($item)) {
                continue;
            }
            $paths[$path] = $item;
            foreach ($item as $operation) {
                if (is_array($operation)) {
                    foreach ((array) ($operation['tags'] ?? []) as $tag) {
                        $usedTags[(string) $tag] = true;
                    }
                }
            }
        }

        $tags = [];
        foreach ((array) ($document['tags'] ?? []) as $tag) {
            if (is_array($tag) && isset($usedTags[(string) ($tag['name'] ?? '')])) {
                $tags[] = $tag;
            }
        }

        $markdown = (string) file_get_contents(ContractFiles::path($root, 'legacy-entrypoints.md'));
        foreach (self::legacyPaths($markdown) as $path => $item) {
            $paths[$path] = $item['item'];
            if (!isset($usedTags[$item['tag']])) {
                $usedTags[$item['tag']] = true;
                $tags[]                 = ['name' => $item['tag'], 'description' => 'v10 兼容旧入口 `' . substr($item['tag'], 1) . '`，详见 `docs/contracts/legacy-entrypoints.md`。'];
            }
        }

        ksort($paths);

        return [
            'openapi' => (string) ($document['openapi'] ?? '3.1.0'),
            'info'    => [
                'title'       => 'MacCMS v11 API',
                'version'     => (string) (((array) ($document['info'] ?? []))['version'] ?? ''),
                'description' => '本站对外接口：`/api/*` 前台原生接口与 `api.php` 旧入口（v10 兼容）。旧入口默认返回 v10 方言（`code/msg`），'
                    . '多数受后台「旧入口」开关约束；参数与返回以 `docs/contracts/legacy-entrypoints.md` 为准。',
            ],
            'servers'    => [['url' => $baseUrl, 'description' => '当前站点']],
            'tags'       => $tags,
            'paths'      => $paths,
            'components' => $document['components'] ?? [],
        ];
    }

    /**
     * 解析旧入口契约。只认两种表：「| 动作 |」开头的动作表与「| 参数 |」开头的参数表；其它表（映射键、偏离表等）忽略。
     *
     * @return array<string, array{tag: string, item: array<string, mixed>}>
     */
    public static function legacyPaths(string $markdown): array
    {
        $paths   = [];
        $section = null;
        $base    = null;
        $table   = null;
        // 不能用 `\R`：不带 /u 时它匹配单字节 0x85，会把含该字节的 UTF-8 汉字从中间切断。
        foreach (preg_split('/\r\n|\n|\r/', $markdown) ?: [] as $line) {
            if (preg_match('/^###\s+`([a-z_]+)`/', $line, $m) === 1) {
                $section = $m[1];
                $base    = null;
                $table   = null;
                continue;
            }
            if (str_starts_with($line, '#')) {
                $section = null;
                $table   = null;
                continue;
            }
            if ($section === null) {
                continue;
            }
            if ($base === null && str_contains($line, '**路径与方法**') && preg_match('/`(api\.php\/[^`]+)`/', $line, $m) === 1) {
                $base = $m[1];
                continue;
            }
            if (!str_starts_with($line, '|')) {
                $table = null;
                continue;
            }
            $cells = self::cells($line);
            if ($table === null) {
                $table = match ($cells[0] ?? '') {
                    '动作'  => 'action',
                    '参数'  => 'param',
                    default => 'other',
                };
                if ($table === 'param' && $base !== null) {
                    $paths[self::pathOf($base)] ??= self::operationFor($section, $base, '', []);
                }
                continue;
            }
            if (preg_match('/^-+$/', str_replace([':', ' '], '', $cells[0] ?? '')) === 1) {
                continue;
            }

            if ($table === 'action' && preg_match('/^`([A-Za-z_]+)`$/', $cells[0] ?? '', $m) === 1 && count($cells) >= 5) {
                $route         = 'api.php/' . $section . '/' . $m[1];
                $paths[$route] = self::operationFor($section, $route, $cells[3], self::actionParams($cells[2]), $cells[1], $cells[4]);
            } elseif ($table === 'param' && $base !== null && count($cells) >= 3) {
                $key = self::pathOf($base);
                if (!isset($paths[$key])) {
                    continue;
                }
                foreach (self::paramNames($cells[0]) as $name) {
                    $paths[$key]['item'] = self::withParam($paths[$key]['item'], $name, $cells[2] === '是', strip_tags(str_replace('<br>', ' ', $cells[count($cells) >= 5 ? 4 : 2])));
                }
            }
        }

        $out = [];
        foreach ($paths as $route => $entry) {
            $out['/' . self::pathOf($route)] = $entry;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private static function cells(string $line): array
    {
        $inner = trim(trim($line), '|');

        return array_map('trim', explode('|', $inner));
    }

    /** `api.php/provide/<type>` → `api.php/provide/{type}`。 */
    private static function pathOf(string $route): string
    {
        return (string) preg_replace('/<([a-z_]+)>/', '{$1}', $route);
    }

    /**
     * 「请求参数」列：`<br>` 分隔，每段开头的反引号名是参数名，段内含「必填」即必填；`无` 表示没有参数。
     *
     * @return list<array{name: string, required: bool, description: string}>
     */
    private static function actionParams(string $cell): array
    {
        $params = [];
        foreach (explode('<br>', $cell) as $fragment) {
            $fragment = trim($fragment);
            if (preg_match('/^`([A-Za-z_][A-Za-z0-9_\[\]]*)`/', $fragment, $m) !== 1) {
                continue;
            }
            $params[] = [
                'name'        => $m[1],
                'required'    => str_contains($fragment, '必填'),
                'description' => trim(substr($fragment, strlen($m[0]))),
            ];
        }

        return $params;
    }

    /**
     * 参数表首列：一个或多个反引号名（`a`、`b`／`c`）；带 `<`、`*` 的是通配写法，不是具体参数名，跳过。
     *
     * @return list<string>
     */
    private static function paramNames(string $cell): array
    {
        preg_match_all('/`([A-Za-z_][A-Za-z0-9_]*)`/', $cell, $m);

        return $m[1];
    }

    /**
     * @param list<array{name: string, required: bool, description: string}> $params
     *
     * @return array{tag: string, item: array<string, mixed>}
     */
    private static function operationFor(string $section, string $route, string $success, array $params, string $login = '', string $failure = ''): array
    {
        $method = in_array($section, self::POST_SECTIONS, true) ? 'post' : 'get';
        $tag    = '/api.php/' . $section;
        $lines  = [];
        if ($login !== '') {
            $lines[] = '登录：' . self::plain($login);
        }
        if ($success !== '') {
            $lines[] = '成功：' . self::plain($success);
        }
        if ($failure !== '') {
            $lines[] = '失败：' . self::plain($failure);
        }

        $item = [
            $method => [
                'tags'        => [$tag],
                'summary'     => $route,
                'description' => implode("\n\n", $lines),
                'operationId' => 'legacy_' . preg_replace('/[^A-Za-z0-9]+/', '_', self::pathOf($route)),
                'security'    => [],
                'parameters'  => [],
                'responses'   => ['200' => ['description' => 'v10 方言响应（见描述）']],
            ],
        ];
        if (preg_match_all('/\{([a-z_]+)\}/', self::pathOf($route), $m) > 0) {
            foreach ($m[1] as $name) {
                $item[$method]['parameters'][] = ['name' => $name, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];
            }
        }
        foreach ($params as $param) {
            $item = self::withParam($item, $param['name'], $param['required'], $param['description']);
        }

        return ['tag' => $tag, 'item' => $item];
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private static function withParam(array $item, string $name, bool $required, string $description): array
    {
        $method = (string) array_key_first($item);
        /** @var list<array<string, mixed>> $existing */
        $existing = $item[$method]['parameters'];
        foreach ($existing as $param) {
            if ($param['name'] === $name) {
                return $item;
            }
        }
        $existing[] = [
            'name'        => $name,
            'in'          => 'query',
            'required'    => $required,
            'description' => self::plain($description),
            'schema'      => ['type' => 'string'],
        ];
        $item[$method]['parameters'] = $existing;

        return $item;
    }

    private static function plain(string $cell): string
    {
        return trim(str_replace('<br>', "\n", $cell));
    }
}
