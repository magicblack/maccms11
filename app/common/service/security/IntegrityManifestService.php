<?php

declare(strict_types=1);

namespace app\common\service\security;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use think\facade\Filesystem;
use Throwable;

/**
 * 文件完整性清单的生成与读取（阶段 18「安全巡检」计划任务包 18K-A「A3
 * 文件完整性」，对应 v10 `Safety::file()`）。
 *
 * ## 为什么清单不落节点本地磁盘，而是写对象存储（这是本包最容易想当然
 * 照抄 v10 的一处，类文档专门交代原因）
 *
 * v10 把清单当成从第三方地址下载的临时数据用完即弃；v11 的清单是"构建时
 * 我们自己知道发布了什么"这份基线，必须让运行时的比对（`ScanJob`）能在
 * *任意一次部署* 之后都读到*同一份*基线，不能因为运行比对的是哪个
 * 请求/哪个容器而读到不同答案。这与 14D `StaticBuildService`/
 * `SitemapBuildService` 的既定写法——构建时产物写 `Filesystem::disk('s3')`、
 * 不落本地——是同一个问题、同一个答案：
 *
 * 1. **无状态铁律**： 第四章禁止把状态写进
 *    节点本地磁盘。清单是"运行时比对要用到的基线数据"，性质与备份产物/
 *    SEO 静态快照完全一样，该走对象存储。
 * 2. **`runtime/` 不是好选项**：`runtime/` 被 `../deploy/release.sh` 的
 *    `PROTECT_EXCLUDES` 排除在 rsync 之外——服务器上的 `runtime/` 跨发布
 *    保留不动，若清单落在这里，"构建时生成"和"运行时读到的那份"就可能是
 *    两次不同发布的产物，且本仓库全量测试套件对 `runtime/` 有逐用例的
 *    无状态回归防线（`tests/Pest.php` `statelessGuardRecursiveSnapshot()`），
 *    命令产生的清单文件如果不在测试自己的用例边界内清理干净，会把失败
 *    误记到无关用例头上。
 * 3. **仓库根目录同理不能用**：根目录只做非递归快照，但一样是回归防线
 *    覆盖的范围，且语义上更不合适——清单是数据产物，不是源码。
 *
 * 因此本类固定把清单写到 `Filesystem::disk('s3')` 的 {@see MANIFEST_KEY}，
 * `php think integrity:manifest` 在真实发布环境下应当作为部署后（拿到
 * `.env`/对象存储凭据之后）的一步执行——与 `migrate:run` 同属"发布后在
 * 已部署好的容器里跑一次"的操作，不是 `release.sh` 的 `build()` 阶段
 * （那一步还没有 `.env`，见 `../deploy/release.sh`，本仓库不改该文件，
 * 这里只如实记录衔接点）。
 *
 * ## `vendor/` 要不要纳入（实现者取舍，写进本类文档）
 *
 * **本实现默认不纳入**（`--include-vendor` 显式开启才纳入）。理由：
 * - `vendor/` 由 `composer.lock` 锁定确定性版本，供应链完整性已经有
 *   `composer.lock` 的哈希锁定 + `composer install` 校验这条独立防线，
 *   不依赖本包重新发明一遍。
 * - 文件数上万（实测本仓库 `vendor/` 远超 `app/`+`config/`+`database/`+
 *   `extend/`+`migration/`+`plugin/`+`public/`+`theme/` 之和），默认纳入
 *   会让 `integrity:manifest`/`ScanJob` 的耗时与清单体积暴涨一个数量级，
 *   而 v11 应用代码本身（`app/`/`extend/`/`plugin/` 等）被篡改的风险
 *   显著高于"`composer install` 装出来的第三方包内容被就地改过"——后者
 *   本来就应该用 `composer.lock` 的校验和机制去查，不该指望一个应用层
 *   安全巡检页面。
 * - 代价：`vendor/` 内容被就地篡改（不经过 `composer install`，直接改
 *   `vendor/` 里的文件）查不出来。这是本取舍**有意接受**的盲区，站长如果
 *   更看重这一面，可以用 `--include-vendor` 生成一份更严格的清单，
 *   本类同时支持两种模式，不是二选一锁死。
 *
 * ## 对象存储不可达时的降级（阶段 18Q 缺陷修复第 3 条）
 *
 * {@see self::exists()}/{@see self::load()} 内部读对象存储的调用全部
 * 包了 try/catch，失败一律收窄成 {@see IntegrityStorageUnreachableException}
 * 抛出——不再是裸的 Flysystem/AWS/Guzzle 异常。调用方
 * （`IntegrityScanService`）据此分别降级：GET 端点把
 * `manifest_available` 置为 false，POST 触发端点返回 422
 * `integrity_storage_unreachable`，都不会变成未经处理的 500。
 * `generate()`（CLI 命令的写路径）不在这次改动范围内——它是站长在
 * 终端手动执行的命令，异常直接显示在终端就是可接受的排障方式，不经过
 * HTTP 契约。
 */
final class IntegrityManifestService
{
    /** 清单在对象存储 `s3` 磁盘上的固定 key。 */
    public const MANIFEST_KEY = 'integrity/manifest.json';

    /**
     * 发布包自带清单：发布脚本在构建目录里执行
     * `php think integrity:manifest --bundle` 生成，随代码同步到每个节点。它是发布产物、各节点内容相同，
     * 运行时只读，不属于「节点本地状态」；文件自身不进清单。
     */
    public const BUNDLE_FILE = 'integrity-manifest.json';

    private const DISK = 's3';

    /**
     * 应用目录范围内、恒不纳入清单的顶层路径（相对仓库根）。
     *
     * 口径逐一对应 `../deploy/release.sh`（本仓库不改该文件，只读它确定
     * "生产实际发布了什么"）的 `PROTECT_EXCLUDES`/`DEV_EXCLUDES`：
     * - `.env`/`runtime`/`REVISION`：`PROTECT_EXCLUDES`，服务器独有、
     *   每次部署都不同或干脆不随发布走，纳入清单只会制造永远"不一致"
     *   的噪音（`.env`/`REVISION` 干脆不允许读，见 18K-A 硬约束 3）。
     * - `tests`/`docs`/`admin-ui`/`docker`/`phpunit.xml`/`phpstan.neon`/
     *   `.php-cs-fixer.php`///`.gitignore`：
     *   `DEV_EXCLUDES`，`release.sh` 的 `build()` 会先从构建目录里
     *   整个删掉，生产环境根本不存在这些路径，纳入只会在生产比对时
     *   全部报 "missing"。
     * - `.git`：开发/测试环境（本仓库工作区、CI）才会出现，`git archive`
     *   导出的构建目录天然没有它；防御性排除，避免在非生产环境跑本命令
     *   时把版本库历史一起扫进去。
     *
     * `vendor` 不在这里——是否纳入由 `generate()`/`scanLocalFiles()` 的
     * `$includeVendor` 参数单独控制（见类文档「vendor 要不要纳入」）。
     *
     * @var array<int, string>
     */
    private const EXCLUDED_TOP_LEVEL = [
        '.env', 'runtime', 'REVISION',
        'tests', 'docs', 'admin-ui', 'docker',
        'phpunit.xml', 'phpstan.neon', '.php-cs-fixer.php',
        '', '', '.gitignore',
        '.git',
        self::BUNDLE_FILE,
    ];

    /**
     * 恒不纳入清单的相对路径前缀（比顶层粒度更细，需要匹配到嵌套路径）。
     *
     * `public/storage` 是规范第六章 A 档单机降级模式下的本地上传落盘目录
     * （`config/filesystem.php` 的 `local` 磁盘），是**用户数据**，不是
     * 应用代码——纳入会让站长每上传/删除一个文件，清单就多一条永久的
     * "modified"/"extra"噪音，且用户数据的完整性不是本包要解决的问题
     * （本包查的是"部署的应用代码有没有被篡改"）。`public/` 下其余内容
     * （`index.php`/`router.php`/`.htaccess`/`favicon.ico`/`robots.txt`/
     * `static/`）是固定资产，正常纳入。
     *
     * @var array<int, string>
     */
    private const EXCLUDED_NESTED_PREFIXES = [
        'public/storage/',
    ];

    /**
     * 生成一份清单并写入对象存储，覆盖旧清单（清单只有"最新一份"，不留
     * 历史版本——旧清单一旦被新清单取代就不再有比对意义，与
     * `StaticBuildService::writeManifest()` 覆盖旧 manifest 是同一个道理）。
     *
     * @return array{generated_at: string, include_vendor: bool, file_count: int}
     * `$root` 仅供测试注入一个隔离的小型夹具目录，验证排除规则本身
     * （见类文档「排除范围」）；生产代码路径不传第二参数，恒扫真实
     * `app()->getRootPath()`。
     */
    public function generate(bool $includeVendor, ?string $root = null): array
    {
        $files = $this->scanLocalFiles($includeVendor, $root);

        $manifest = [
            'generated_at'   => date('c'),
            'include_vendor' => $includeVendor,
            'file_count'     => count($files),
            'files'          => $files,
        ];

        Filesystem::disk(self::DISK)->write(
            self::MANIFEST_KEY,
            json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        return [
            'generated_at'   => $manifest['generated_at'],
            'include_vendor' => $includeVendor,
            'file_count'     => $manifest['file_count'],
        ];
    }

    /**
     * @param null|string $bundlePath 发布包自带清单的路径；`null` 为仓库根下的 {@see BUNDLE_FILE}（测试注入隔离路径用）
     */
    public function __construct(private readonly ?string $bundlePath = null)
    {
    }

    /**
     * 生成发布包自带清单（`php think integrity:manifest --bundle`，发布脚本构建期执行，）。
     *
     * @return array{generated_at: string, include_vendor: bool, file_count: int}
     */
    public function generateBundle(bool $includeVendor, ?string $root = null): array
    {
        $files    = $this->scanLocalFiles($includeVendor, $root);
        $manifest = [
            'generated_at'   => date('c'),
            'include_vendor' => $includeVendor,
            'file_count'     => count($files),
            'files'          => $files,
        ];

        $path = $root !== null ? rtrim($root, '/\\') . '/' . self::BUNDLE_FILE : $this->bundlePath();
        if (file_put_contents($path, json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) === false) {
            throw new \RuntimeException('写入发布包清单失败：' . $path);
        }

        return ['generated_at' => $manifest['generated_at'], 'include_vendor' => $includeVendor, 'file_count' => $manifest['file_count']];
    }

    /**
     * @throws IntegrityStorageUnreachableException 对象存储不可达/请求失败
     *         （阶段 18Q 缺陷修复第 3 条：原来直接把 Flysystem/AWS/Guzzle
     *         的底层异常冒泡出去，会在控制器层变成未经处理的 500——见类
     *         文档与 `IntegrityStorageUnreachableException` 类文档）。
     */
    public function exists(): bool
    {
        // 发布包自带清单在场时不必再问对象存储（不可达也不影响开箱比对，）。
        if ($this->loadBundle() !== null) {
            return true;
        }

        return $this->storedExists();
    }

    private function storedExists(): bool
    {
        try {
            return Filesystem::disk(self::DISK)->fileExists(self::MANIFEST_KEY);
        } catch (Throwable $e) {
            throw new IntegrityStorageUnreachableException($e);
        }
    }

    /**
     * @return null|array{generated_at: string, include_vendor: bool, file_count: int, files: array<string, string>}
     *
     * @throws IntegrityStorageUnreachableException 见 {@see self::exists()}
     */
    public function load(): ?array
    {
        $bundle = $this->loadBundle();

        try {
            $stored = $this->loadStored();
        } catch (IntegrityStorageUnreachableException $e) {
            if ($bundle === null) {
                throw $e;
            }

            return $bundle;
        }

        // 两份都在时取较新的一份：新版本发布后自带清单比对象存储里的旧基线新；
        // 站长在发布之后自己重建的基线又比自带清单新。
        if ($bundle === null || $stored === null) {
            return $bundle ?? $stored;
        }

        return (int) strtotime($stored['generated_at']) > (int) strtotime($bundle['generated_at']) ? $stored : $bundle;
    }

    /**
     * @return null|array{generated_at: string, include_vendor: bool, file_count: int, files: array<string, string>}
     *
     * @throws IntegrityStorageUnreachableException 见 {@see self::exists()}
     */
    private function loadStored(): ?array
    {
        if (!$this->storedExists()) {
            return null;
        }

        try {
            $raw = (string) Filesystem::disk(self::DISK)->read(self::MANIFEST_KEY);
        } catch (Throwable $e) {
            throw new IntegrityStorageUnreachableException($e);
        }

        return self::decode($raw);
    }

    /**
     * @return null|array{generated_at: string, include_vendor: bool, file_count: int, files: array<string, string>}
     */
    private function loadBundle(): ?array
    {
        $path = $this->bundlePath();
        if (!is_file($path)) {
            return null;
        }

        $raw = file_get_contents($path);

        return $raw === false ? null : self::decode($raw);
    }

    private function bundlePath(): string
    {
        return $this->bundlePath ?? rtrim(app()->getRootPath(), '/\\') . '/' . self::BUNDLE_FILE;
    }

    /**
     * @return null|array{generated_at: string, include_vendor: bool, file_count: int, files: array<string, string>}
     */
    private static function decode(string $raw): ?array
    {
        $decoded = json_decode($raw, true);

        if (!is_array($decoded) || !isset($decoded['files']) || !is_array($decoded['files'])) {
            return null;
        }

        return [
            'generated_at'   => (string) ($decoded['generated_at'] ?? ''),
            'include_vendor' => (bool) ($decoded['include_vendor'] ?? false),
            'file_count'     => (int) ($decoded['file_count'] ?? count($decoded['files'])),
            /** @var array<string, string> */
            'files' => $decoded['files'],
        ];
    }

    /**
     * 遍历应用目录，按 {@see EXCLUDED_TOP_LEVEL}/{@see EXCLUDED_NESTED_PREFIXES}
     * 排除后，对每个普通文件算 sha256（不是 v10 用的 md5——sha256 是当前
     * 未被判定为存在实用碰撞攻击的哈希算法，新写的完整性校验不该继续用
     * md5）。生成清单与运行时扫描共用本方法，保证两边"哪些文件在范围内"
     * 的口径完全一致，不会出现"清单排除了 X、扫描却把 X 算进来"这种
     * 自相矛盾的漂移。
     *
     * @param null|string $root 仅供测试注入隔离夹具目录；`null` 时扫真实
     *                          `app()->getRootPath()`（生产路径，
     *                          {@see \app\common\job\Integrity\ScanJob}
     *                          恒不传本参数）
     *
     * @return array<string, string> 相对路径（正斜杠）=> sha256 十六进制
     */
    public function scanLocalFiles(bool $includeVendor, ?string $root = null): array
    {
        $root = rtrim($root ?? app()->getRootPath(), '/\\');

        $excludedTop = self::EXCLUDED_TOP_LEVEL;
        if (!$includeVendor) {
            $excludedTop[] = 'vendor';
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                // 第三个参数在文档里标注类型是 RecursiveDirectoryIterator，
                // 但 `getDepth()` 其实定义在 RecursiveIteratorIterator 上，
                // 不在 RecursiveDirectoryIterator/RecursiveCallbackFilterIterator
                // 的方法集里——调用会直接报 `Call to undefined method`。判断
                // "是否为顶层条目"改用 dirname() 与 $root 直接比较，不依赖
                // 迭代器的深度 API。
                static function (SplFileInfo $current, string $key) use ($root, $excludedTop): bool {
                    $isTopLevel = dirname($current->getPathname()) === $root;
                    if ($isTopLevel && in_array($current->getFilename(), $excludedTop, true)) {
                        return false;
                    }

                    if ($current->isDir()) {
                        $relative = self::toRelative($root, $current->getPathname()) . '/';
                        foreach (self::EXCLUDED_NESTED_PREFIXES as $prefix) {
                            if (str_starts_with($relative, $prefix)) {
                                return false;
                            }
                        }
                    }

                    return true;
                },
            ),
        );

        $files = [];
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if (!$item->isFile()) {
                continue;
            }

            $relative = self::toRelative($root, $item->getPathname());
            $hash     = hash_file('sha256', $item->getPathname());
            if ($hash !== false) {
                $files[$relative] = $hash;
            }
        }

        ksort($files);

        return $files;
    }

    private static function toRelative(string $root, string $absolute): string
    {
        $relative = substr($absolute, strlen($root) + 1);

        return str_replace('\\', '/', $relative);
    }
}
