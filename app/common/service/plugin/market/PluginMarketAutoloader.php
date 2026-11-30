<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use think\App;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Log;

/**
 * 市场插件运行时自动加载器（阶段 19「插件在线安装」计划任务包 PLG-1，
 * 设计文档第 3.3 节）。
 *
 * **独立于 Composer 静态映射**：`plugin_market\` 命名空间**没有**、也
 * **不应该**出现在 `composer.json` 的 `autoload.psr-4` 里——市场插件代码
 * 不随镜像发布，Composer 生成的 `vendor/composer/autoload_psr4.php` 是
 * 构建期静态产物，没法指向一个运行时才根据数据库查询结果决定的本地
 * 缓存路径。本类用 `spl_autoload_register()` 注册一个独立的运行时回调，
 * 只处理 `plugin_market\` 前缀的类名，其余类名原样放行给其它已注册的
 * autoloader（Composer 的）。
 *
 * **算法（逐字对应设计文档 3.3 节）**：
 * 1. 从类名解析出 `{slug 的下划线形式}`（命名空间第二段）。
 * 2. 反查 `plugin` 表：`source='market'` 且 `status` ∈ {1,2}
 *    （已安装或已启用，未安装/已卸载的市场插件不允许被加载），拿到真正
 *    的 `slug`、`market_version` 与 `package_hash`（后者传给物化层做指纹
 *    比对，为 NULL 时不比）。市场插件 slug 不允许连字符，这里仍按
 *    `-`→`_` 归一化匹配，是为了在历史数据里出现 `demo-x`/`demo_x` 撞
 *    同一命名空间时能发现并拒绝（命中多行即拒绝加载）。这里直接查表，
 *    不经任何 Valkey 缓存——与 `HookDispatcher::activeListeners()` 现有
 *    的零缓存查询哲学一致（见该类文档），插件安装/启用状态变更后立即
 *    对下一次自动加载生效。
 * 3. 目标路径：`runtime/plugin_packages/{slug}/{market_version}/{relpath}.php`。
 *    本地缓存不存在时，{@see PluginPackageCache::materialize()} 触发
 *    懒拉取（懒拉取本身的对象存储读取失败/manifest 不合规都返回
 *    `null`，本类据此放弃加载，不抛异常——`spl_autoload_register()`
 *    的回调本来就允许"找不到就不管"，交给 PHP 自身抛
 *    `Class not found`）。
 * 4. `require` 之前做路径穿越/符号链接最后一道复核
 *    （{@see PluginFilePathGuard::isContainedRealpath()}）——路径穿越
 *    （`../`、绝对路径、符号链接）一律拒绝，不因为"manifest 早前已经
 *    校验过 relpath"就省略这一步（纵深防御，同 `PluginPackageCache`
 *    类文档的既定做法）。
 *
 * 只加载"已注册、已在 manifest 结构校验中通过、已被 {@see
 * PluginPackageCache} 物化到本地"的文件——本类本身不做任何反序列化/
 * 解压/执行远程代码的动作，纯粹是"类名 → 本地文件路径"的查找与
 * `require`。
 */
final class PluginMarketAutoloader
{
    private const NS_PREFIX = 'plugin_market\\';

    private static bool $registered = false;

    private function __construct()
    {
    }

    /**
     * 注册运行时自动加载回调。幂等——同一个 PHP 进程内（例如测试套件
     * 里反复 `new App()`）重复调用只会真正注册一次，避免
     * `spl_autoload_register()` 堆积重复回调。
     */
    public static function register(App $app): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        spl_autoload_register(static function (string $class) use ($app): void {
            self::loadClass($app, $class);
        });
    }

    private static function loadClass(App $app, string $class): void
    {
        if (!str_starts_with($class, self::NS_PREFIX)) {
            return;
        }

        $remainder = substr($class, strlen(self::NS_PREFIX));
        $slashPos  = strpos($remainder, '\\');
        if ($slashPos === false) {
            return;
        }

        $slugSnake = substr($remainder, 0, $slashPos);
        $classPath = substr($remainder, $slashPos + 1);
        if ($slugSnake === '' || $classPath === '') {
            return;
        }

        $resolved = self::resolveMarketVersion($slugSnake);
        if ($resolved === null) {
            return;
        }

        [$slug, $marketVersion, $packageHash] = $resolved;

        try {
            $manifest = json_decode(Filesystem::disk('s3')->read(PluginPackageKeys::manifestKey($slug, $marketVersion)), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return;
        }
        if (!is_array($manifest) || PluginManifestValidator::validate($manifest) !== []) {
            return;
        }

        $cache = new PluginPackageCache($app);
        try {
            $root = $cache->materialize($slug, $marketVersion, $packageHash, static fn (string $key): string => Filesystem::disk('s3')->read($key), $manifest);
        } catch (\Throwable) {
            return;
        }
        if ($root === null) {
            return;
        }

        $relpath = str_replace('\\', '/', $classPath) . '.php';
        if (!PluginFilePathGuard::isSafeRelpath($relpath)) {
            Log::warning('PluginMarketAutoloader 拒绝加载：类名解析出的 relpath 不安全：class=' . $class);

            return;
        }

        $file = $root . DIRECTORY_SEPARATOR . $relpath;
        if (!is_file($file)) {
            return;
        }

        if (!PluginFilePathGuard::isContainedRealpath($file, $root)) {
            Log::warning('PluginMarketAutoloader 拒绝加载：路径穿越/符号链接复核未通过：class=' . $class . '，file=' . $file);

            return;
        }

        try {
            PluginPackageClassBinding::bind($slug, $marketVersion, $manifest, $root);
        } catch (\Throwable $error) {
            Log::warning('PluginMarketAutoloader 拒绝已绑定不同指纹的包：slug=' . $slug . ' error=' . $error->getMessage());
            return;
        }
        require $file;
    }

    /**
     * 按命名空间里的下划线形式 slug 反查 `plugin` 表，返回
     * `[真实 slug, market_version, package_hash（可为 null）]`；查不到、
     * 未安装/已卸载、`market_version` 为空、或同一个下划线形式命中多行
     * （例如历史数据里同时有 `demo-x` 与 `demo_x`，二者会落在同一个命名
     * 空间，无法判断该加载哪一份）一律返回 `null`，后者额外记日志。
     *
     * @return array{0: string, 1: string, 2: string|null}|null
     */
    private static function resolveMarketVersion(string $slugSnake): ?array
    {
        $rows = Db::name('plugin')
            ->where('source', 'market')
            ->whereIn('status', [1, 2])
            ->field(['slug', 'market_version', 'package_hash'])
            ->select()
            ->toArray();

        $matched = [];
        foreach ($rows as $row) {
            if (str_replace('-', '_', (string) ($row['slug'] ?? '')) === $slugSnake) {
                $matched[] = $row;
            }
        }

        if ($matched === []) {
            return null;
        }

        if (count($matched) > 1) {
            Log::warning('PluginMarketAutoloader 拒绝加载：多个市场插件映射到同一个命名空间：namespace=' . $slugSnake . '，slugs=' . implode(',', array_column($matched, 'slug')));

            return null;
        }

        $row           = $matched[0];
        $marketVersion = $row['market_version'] ?? null;
        if (!is_string($marketVersion) || $marketVersion === '') {
            return null;
        }

        $packageHash = $row['package_hash'] ?? null;

        return [(string) $row['slug'], $marketVersion, is_string($packageHash) && $packageHash !== '' ? $packageHash : null];
    }
}
