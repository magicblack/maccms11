<?php

declare(strict_types=1);

namespace app\common\plugin;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\plugin\market\PluginManagementLoader;
use app\common\util\UrlRuleTemplate;
use think\App;
use think\facade\Db;
use think\facade\Log;
use think\facade\Route;
use think\Request;
use think\Response;
use Throwable;

/**
 * 插件前台路由的校验与注册。
 *
 * **无状态**：路由表不落本地文件。每个 web 请求加载路由时按 `plugin.status=2` 现查已启用插件再注册（内置从注册表、
 * 市场从 `routes_snapshot` 快照），所以在任一节点启用/停用后，其它节点的下一个请求即生效。
 *
 * **对象存储零读取**：注册期只读 `plugin` 表里的路由快照，市场包的 manifest 与代码只在某条路由**命中**时由闭包内
 * `PluginManagementLoader::loadRuntime()` 加载；未命中的前台请求完全不碰对象存储。
 *
 * **冲突检测**（安装/启用时，只对不带 `domain()` 的全局路由）：路径首段被核心 web 路由的字面首段或应用名占用、能被任一
 * `url_rule` 模板反解（`Route::miss` 兜底的伪静态地址）、单段等于内容语言码、与其它已启用插件（内置与市场快照）同方法
 * 同路径 → 拒绝。核心路由先于插件路由注册，即便漏判，ThinkPHP 按声明顺序匹配也是核心先命中；`url_rule` 走 `miss` 兜底，
 * 只能靠启用时的反解检测挡住。
 */
final class PluginRouteService
{
    private const METHODS = ['GET', 'POST'];

    private const PATH_PATTERN = '#^/(?:[A-Za-z0-9_\-.]+|:[A-Za-z_][A-Za-z0-9_]*)(?:/(?:[A-Za-z0-9_\-.]+|:[A-Za-z_][A-Za-z0-9_]*))*$|^/$#';

    private const DOMAIN_PATTERN = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    /** 加载核心路由表取首段时置真，`register()` 不往隔离实例里塞插件路由。 */
    private static bool $collecting = false;

    public function __construct(private readonly App $app, private readonly ConfigService $configService)
    {
    }

    /**
     * 启用前校验：形状 + 冲突（`PluginManager::enable()` 与 `MarketPluginLifecycleService::enable()` 调用）。
     *
     * @throws ApiException plugin_route_invalid / plugin_route_conflict
     */
    public function validate(string $slug, PluginInterface $plugin): void
    {
        if (!$plugin instanceof PluginRoutesInterface) {
            return;
        }

        $this->assertShape($plugin);
        $this->assertNoConflict($slug, $plugin->routes(), $plugin->domain());
    }

    /**
     * 只校验声明形状，不查冲突（市场包安装时调用：冲突依赖"当前已启用"的插件集合，随启停变化，放到启用时更准）。
     *
     * @throws ApiException plugin_route_invalid
     */
    public function assertShape(PluginInterface $plugin): void
    {
        if (!$plugin instanceof PluginRoutesInterface) {
            return;
        }

        // 插件是第三方代码，接口的形状约束只在 docblock 里，运行时逐项核对。
        /** @var array<mixed> $routes */
        $routes = $plugin->routes();
        $domain = $plugin->domain();
        $ns     = self::namespaceOf($plugin::class);
        foreach ($routes as $route) {
            $method  = is_array($route) && is_string($route['method'] ?? null) ? $route['method'] : '';
            $path    = is_array($route) && is_string($route['path'] ?? null) ? $route['path'] : '';
            $handler = is_array($route) && is_array($route['handler'] ?? null) ? $route['handler'] : [];
            $class   = is_string($handler[0] ?? null) ? $handler[0] : '';
            $action  = is_string($handler[1] ?? null) ? $handler[1] : '';
            if (!in_array($method, self::METHODS, true)
                || preg_match(self::PATH_PATTERN, $path) !== 1
                || !str_starts_with($class, $ns)
                || $action === '' || !method_exists($class, $action) || !(new \ReflectionMethod($class, $action))->isPublic()) {
                throw new ApiException(ErrorCode::PluginRouteInvalid, lang('error.plugin_route_invalid') . '：' . $method . ' ' . $path);
            }
        }
        /** @var list<array{method: string, path: string, handler: array{0: class-string, 1: string}}> $routes */
        if ($domain !== null && preg_match(self::DOMAIN_PATTERN, strtolower($domain)) !== 1) {
            throw new ApiException(ErrorCode::PluginRouteInvalid, lang('error.plugin_route_invalid') . '：' . $domain);
        }
    }

    /**
     * web 路由文件末尾（`Route::miss` 之前）调用，注册已启用插件的路由。
     */
    public function register(): void
    {
        if (self::$collecting) {
            return;
        }

        try {
            $declarations = $this->enabledDeclarations(null);
        } catch (Throwable $e) {
            Log::warning('PluginRouteService::register() 读取已启用插件失败，本次不注册插件路由：' . $e->getMessage());

            return;
        }

        if ($declarations === []) {
            return;
        }

        $domainDeploy = (bool) ($this->configService->get('site')['plugin_domain_deploy'] ?? false);
        foreach ($declarations as $declaration) {
            $domain = $declaration['domain'];
            if ($domain === null) {
                $this->registerDeclaration($declaration);
            } elseif ($domainDeploy) {
                Route::domain(strtolower($domain), function () use ($declaration): void {
                    $this->registerDeclaration($declaration);
                });
            }
        }
    }

    /**
     * 路由快照（`plugin.routes_snapshot` 的写入值）。
     *
     * @return array{domain: string|null, routes: list<array{method: string, path: string, handler: array{0: string, 1: string}}>}
     */
    public static function snapshotOf(PluginInterface $plugin): array
    {
        $routes = $plugin instanceof PluginRoutesInterface ? $plugin->routes() : [];
        $domain = $plugin instanceof PluginRoutesInterface ? $plugin->domain() : null;

        return ['domain' => self::normalizeDomain($domain), 'routes' => $routes];
    }

    /**
     * 解析 `routes_snapshot`；结构不合法返回 null（调用方跳过，不让坏数据进注册流程）。
     *
     * @return array{domain: string|null, routes: list<array{method: string, path: string, handler: array{0: string, 1: string}}>}|null
     */
    public static function decodeSnapshot(mixed $raw): ?array
    {
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !array_key_exists('domain', $decoded) || !array_key_exists('routes', $decoded)) {
            return null;
        }
        $domain = $decoded['domain'];
        if ($domain !== null && !is_string($domain)) {
            return null;
        }
        $routes = $decoded['routes'];
        if (!is_array($routes) || !array_is_list($routes)) {
            return null;
        }
        $clean = [];
        foreach ($routes as $route) {
            if (!self::isRouteShape($route)) {
                return null;
            }
            $clean[] = ['method' => $route['method'], 'path' => $route['path'], 'handler' => [$route['handler'][0], $route['handler'][1]]];
        }

        return ['domain' => $domain === null ? null : strtolower($domain), 'routes' => $clean];
    }

    /** 快照（安装/启用时写入的库内声明）与插件代码实际 `routes()`/`domain()` 是否一致（顺序无关、域名大小写无关）。 */
    public static function snapshotMatches(mixed $snapshot, PluginInterface $plugin): bool
    {
        if (!is_array($snapshot)) {
            return false;
        }
        $actualRoutes = $plugin instanceof PluginRoutesInterface ? $plugin->routes() : [];
        $actualDomain = $plugin instanceof PluginRoutesInterface ? $plugin->domain() : null;

        return self::canonicalRoutes($snapshot['routes'] ?? [])                                           === self::canonicalRoutes($actualRoutes)
            && self::normalizeDomain(is_string($snapshot['domain'] ?? null) ? $snapshot['domain'] : null) === self::normalizeDomain($actualDomain);
    }

    /** manifest 声明（数据）与插件代码（行为）是否一致；给 `PluginManifestConsistencyChecker` 复用同一套比较口径。 */
    public static function declarationsMatch(mixed $declaredRoutes, mixed $declaredDomain, PluginInterface $plugin): bool
    {
        $actualRoutes = $plugin instanceof PluginRoutesInterface ? $plugin->routes() : [];
        $actualDomain = $plugin instanceof PluginRoutesInterface ? $plugin->domain() : null;
        $routes       = is_array($declaredRoutes) ? array_values($declaredRoutes) : [];

        return self::canonicalRoutes($routes)                                             === self::canonicalRoutes($actualRoutes)
            && self::normalizeDomain(is_string($declaredDomain) ? $declaredDomain : null) === self::normalizeDomain($actualDomain);
    }

    /**
     * 与核心冲突的路由（`METHOD path` 列表）。
     *
     * @param list<array{method: string, path: string, handler: array{0: string, 1: string}}> $routes
     *
     * @return list<string>
     */
    private function coreConflicts(array $routes): array
    {
        $reserved  = $this->reservedFirstSegments();
        $templates = array_filter(
            array_map('strval', array_filter($this->configService->get('url_rule'), 'is_string')),
            static fn (string $t): bool => UrlRuleTemplate::isValidTemplate($t),
        );
        $langs = explode('|', 'zh-Hans|zh-Hant|en|ja|ko|de|es|fr|pt');

        $conflicts = [];
        foreach ($routes as $route) {
            $path     = $route['path'];
            $segments = explode('/', trim($path, '/'));
            $first    = strtolower($segments[0]);
            $probe    = (string) preg_replace('#/:[A-Za-z_][A-Za-z0-9_]*#', '/x', $path);
            $hit      = $path === '/'
                || ($first !== '' && $first[0] !== ':' && isset($reserved[$first]))
                || (count($segments) === 1 && in_array($segments[0], $langs, true));
            foreach ($templates as $template) {
                if ($hit) {
                    break;
                }
                $hit = UrlRuleTemplate::parse($template, $probe) !== null;
            }
            if ($hit) {
                $conflicts[] = $route['method'] . ' ' . $path;
            }
        }

        return $conflicts;
    }

    /**
     * 与其它已启用插件（内置注册表 + 市场快照）的冲突。
     *
     * @param list<array{method: string, path: string, handler: array{0: string, 1: string}}> $routes
     */
    private function assertNoConflict(string $slug, array $routes, ?string $domain): void
    {
        $conflicts = $domain === null ? $this->coreConflicts($routes) : [];
        foreach ($this->enabledDeclarations($slug) as $other) {
            if ($domain !== null) {
                if ($other['domain'] !== null && strtolower($other['domain']) === strtolower($domain)) {
                    $conflicts[] = $domain;
                }

                continue;
            }
            if ($other['domain'] !== null) {
                continue;
            }
            foreach ($other['routes'] as $taken) {
                foreach ($routes as $route) {
                    if ($taken['method'] === $route['method'] && $taken['path'] === $route['path']) {
                        $conflicts[] = $route['method'] . ' ' . $route['path'];
                    }
                }
            }
        }

        if ($conflicts !== []) {
            throw new ApiException(ErrorCode::PluginRouteConflict, lang('error.plugin_route_conflict') . '：' . implode('，', array_values(array_unique($conflicts))));
        }
    }

    /** @param array{slug: string, routes: list<array{method: string, path: string, handler: array{0: string, 1: string}}>, domain: string|null, market: array<string, mixed>|null} $declaration */
    private function registerDeclaration(array $declaration): void
    {
        foreach ($declaration['routes'] as $route) {
            $handler = $route['handler'];
            $target  = $declaration['market'] === null
                ? static function (Request $request) use ($handler): Response {
                    $result = app()->make($handler[0])->{$handler[1]}($request);

                    return $result instanceof Response ? $result : Response::create((string) $result, 'html');
                }
            : self::marketRouteTarget($declaration['market'], $handler);
            $rule = $route['path'] === '/' ? '/' : ltrim($route['path'], '/');
            Route::rule($rule, $target, $route['method'])->completeMatch();
        }
    }

    /**
     * 市场包的惰性路由目标：命中时才加载包（注册期不读对象存储）。加载/执行失败记日志后原样抛出，
     * 由框架渲染该请求的错误页，不影响其它路由。
     *
     * @param array<string, mixed>                                                             $row
     * @param array{0: string, 1: string}                                                      $handler
     */
    private static function marketRouteTarget(array $row, array $handler): \Closure
    {
        return static function (Request $request) use ($row, $handler): Response {
            $loaded = null;
            try {
                $loaded = app(PluginManagementLoader::class)->loadRuntime($row);
                $result = app()->make($handler[0])->{$handler[1]}($request);

                return $result instanceof Response ? $result : Response::create((string) $result, 'html');
            } catch (Throwable $e) {
                Log::error(sprintf(
                    'market plugin route failed: slug=%s handler=%s::%s error=%s',
                    (string) ($row['slug'] ?? ''),
                    $handler[0],
                    $handler[1],
                    $e->getMessage()
                ));

                throw $e;
            } finally {
                $loaded?->close();
            }
        };
    }

    /**
     * 已启用插件的路由声明（内置在前、市场按 id 升序），可排除一个 slug。
     *
     * @return list<array{slug: string, routes: list<array{method: string, path: string, handler: array{0: string, 1: string}}>, domain: string|null, market: array<string, mixed>|null}>
     */
    private function enabledDeclarations(?string $exceptSlug): array
    {
        $out     = [];
        $builtin = array_values(array_filter(
            PluginRegistry::slugsImplementing(PluginRoutesInterface::class),
            static fn (string $slug): bool => $slug !== $exceptSlug,
        ));
        if ($builtin !== []) {
            $enabled = Db::name('plugin')->whereIn('slug', $builtin)->where('status', 2)->column('slug');
            foreach ($builtin as $slug) {
                if (!in_array($slug, $enabled, true)) {
                    continue;
                }
                $plugin = PluginRegistry::get($slug);
                if ($plugin instanceof PluginRoutesInterface) {
                    $out[] = ['slug' => $slug, 'routes' => $plugin->routes(), 'domain' => $plugin->domain(), 'market' => null];
                }
            }
        }

        $rows = Db::name('plugin')->where('status', 2)->where('source', 'market')->whereNotNull('routes_snapshot')
            ->field(['id', 'slug', 'market_version', 'package_hash', 'entry_class', 'hooks_snapshot', 'routes_snapshot'])
            ->order('id')->select()->toArray();
        foreach ($rows as $row) {
            if ((string) $row['slug'] === $exceptSlug) {
                continue;
            }
            $snapshot = self::decodeSnapshot($row['routes_snapshot'] ?? null);
            if ($snapshot === null) {
                Log::warning('PluginRouteService: 忽略结构损坏的市场插件路由快照：slug=' . (string) $row['slug']);

                continue;
            }
            if ($snapshot['routes'] === [] && $snapshot['domain'] === null) {
                continue;
            }
            $out[] = ['slug' => (string) $row['slug'], 'routes' => $snapshot['routes'], 'domain' => $snapshot['domain'], 'market' => $row];
        }

        return $out;
    }

    /**
     * 核心占用的首段：web 路由文件里字面开头的规则首段 + 应用名。把路由文件加载进一个独立的 `think\Route` 实例读取，
     * 不影响当前请求的路由表。
     *
     * @return array<string, true>
     */
    private function reservedFirstSegments(): array
    {
        $reserved = [];
        foreach (glob($this->app->getRootPath() . 'app/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            if ($name !== 'common') {
                $reserved[strtolower($name)] = true;
            }
        }

        $original = $this->app->route;
        $isolated = new \think\Route($this->app);
        $this->app->instance('route', $isolated);
        self::$collecting = true;
        try {
            include $this->app->getRootPath() . 'app/web/route/route.php';
        } finally {
            self::$collecting = false;
            $this->app->instance('route', $original);
        }

        foreach ($isolated->getRuleList() as $item) {
            $first = strtolower(explode('/', trim(str_replace('<MISS>', '', (string) $item['rule']), '/'))[0]);
            if ($first !== '' && !str_starts_with($first, ':') && !str_starts_with($first, '[') && !str_starts_with($first, '<')) {
                $reserved[$first] = true;
            }
        }

        return $reserved;
    }

    private static function namespaceOf(string $class): string
    {
        $pos = strrpos($class, '\\');

        return $pos === false ? '' : substr($class, 0, $pos + 1);
    }

    /** @param mixed $route */
    private static function isRouteShape(mixed $route): bool
    {
        if (!is_array($route)) {
            return false;
        }
        $handler = $route['handler'] ?? null;

        return is_string($route['method'] ?? null)
            && is_string($route['path'] ?? null)
            && is_array($handler)
            && array_is_list($handler)
            && count($handler) === 2
            && is_string($handler[0]) && $handler[0] !== ''
            && is_string($handler[1]) && $handler[1] !== '';
    }

    /**
     * 顺序无关的规范化路由行（`METHOD path class::action`），用于快照/manifest 与代码比较。
     *
     * @param array<mixed> $routes
     *
     * @return list<string>
     */
    private static function canonicalRoutes(array $routes): array
    {
        $out = [];
        foreach ($routes as $route) {
            if (!is_array($route)) {
                $out[] = 'invalid:' . gettype($route);

                continue;
            }
            $handler = is_array($route['handler'] ?? null) ? $route['handler'] : [];
            $out[]   = (is_string($route['method'] ?? null) ? $route['method'] : '?')
                . ' ' . (is_string($route['path'] ?? null) ? $route['path'] : '?')
                . ' ' . (is_string($handler[0] ?? null) ? $handler[0] : '?')
                . '::' . (is_string($handler[1] ?? null) ? $handler[1] : '?');
        }
        sort($out);

        return $out;
    }

    private static function normalizeDomain(?string $domain): ?string
    {
        return $domain === null ? null : strtolower($domain);
    }
}
