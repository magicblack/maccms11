<?php

declare(strict_types=1);

namespace app\common\service\template;

use app\common\util\CacheKey;
use Aws\S3\Exception\S3Exception;
use think\facade\Filesystem;
use think\facade\Log;
use Throwable;

/**
 * 动态模板包清单（阶段 19「模板/主题管理」计划任务包 TPL-1，设计文档
 * 第 3.1 节「两条存储路径并存」）。
 *
 * 动态模板包 = 市场安装、AI 生成、可视化设计器发布、在线编辑保存产生的
 * 模板，一律落对象存储 `s3` 磁盘，key 结构见 {@see TemplatePackageKeys}。
 * "存在"的判定标准是 `templates/{dir}/current.json` 这个已发布指针文件
 * 存在——一个模板包只要曾经成功保存过一次（哪怕是在线编辑把内建包提升
 * 为动态包的第一次保存），就会有这个指针，此后 `list()`/`exists()`
 * 恒能看到它。
 *
 * ## 独立审核返工 R1（2026-09-25）：整表索引缓存，前台渲染路径零对象存储访问
 *
 * **本类原先"不引入 Valkey 缓存"的立场已被推翻**：首版把"浅层目录扫描
 * 开销可忽略"当成理由，但 `list()`/`exists()`/`currentVersion()` 三个
 * 方法各自直接调用对象存储（`listContents`/`fileExists`/`read
 * current.json`），而它们全部在 `ThemeRenderer::render()` 这条**每个
 * 前台请求都会执行**的路径上被调用——独立审核用 `docker pause` 暂停
 * 对象存储容器实测，内建包首页与已物化动态包首页均被拖住（数据见
 * 「实现记录」订正
 * 5），这是 P0 级缺陷：对象存储从来不该出现在前台渲染的必经路径上。
 *
 * **修法**：把"对象存储里当前有哪些动态模板包、各自当前版本号是多少"
 * 整表缓存进 `CacheKey` 的 `template_pack` 域（{@see
 * \app\common\util\CacheShapeDomainRegistry} 已登记），`list()`/
 * `exists()`/`currentVersion()`/`currentPointer()` 全部只读这份索引
 * （{@see loadIndex()}），命中缓存时零对象存储调用；`readManifest()`
 * 保持直接读对象存储不变——它只在索引未命中需要重建、或
 * `DynamicTemplatePackCache::materialize()` 本地版本目录不存在需要真正
 * 拉取文件内容这两种"确实需要回源"的场景下被调用，不在"每个请求都要
 * 走一遍"的路径上。
 *
 * **写侧失效**：`TemplatePackageService::writeVersion()` 是发布/保存/
 * 删除/回滚/提升（把内建包提升为动态包的首次保存）**唯一**的写口，
 * 成功写入 `current.json` 后调用 {@see invalidate()}，同一进程内立即
 * 清空本地 `$indexCache` 并 `bumpDomain('template_pack')`——下一次请求
 * （不管是不是同一个节点）读到的索引缓存 key 已经是新版本，天然读不到
 * 旧索引，不需要遍历删除旧 key（同 `CacheKey` 类文档的既定用法）。
 *
 * **对象存储不可达时不能把"重建失败"当成"确认没有动态包"缓存下来**：
 * `loadIndex()` 重建失败（`listContents()` 或某个 `current.json` 抛
 * 异常）时只降级本次调用（返回空表，且只记在本请求生命周期内的
 * `$indexCache`，不写回 Valkey）——否则一次瞬时抖动会让全部动态模板包
 * 在 `CACHE_TTL`（300 秒）窗口内被误判成"不存在"，波及面远大于这次
 * 抖动本身。Valkey 不可达走 `CacheKey::get()`/`put()` 既有降级语义
 * （阶段 19V-2）：读失败按未命中处理（触发重建）、写失败静默放弃，
 * 不额外处理。
 *
 * **请求内存化**：`$indexCache` 是实例属性，同一个请求内
 * `TemplateListService`/`ThemeRenderer`/`DynamicTemplatePackCache` 三处
 * 通过依赖注入拿到的是容器缓存的同一个实例（`think\Container::make()`
 * 未传 `$newInstance=true` 时的既定单例行为），`list()`/`exists()`/
 * `currentVersion()` 在同一个请求里各自调用一次也只会触发一次 Valkey
 * 读，避免"一条请求里 N 次独立触达"在依赖故障时叠加成 N 倍超时（同
 * 「read_timeout 是单条命令粒度」一节的教训）——对象存储重建
 * 失败时同样把空表记进 `$indexCache`（而不是只跳过 Valkey 写），道理
 * 相同：避免同一个请求内后续调用又触发一次同样会失败的重建，重复吃满
 * 一次对象存储超时。
 */
final class DynamicTemplatePackRegistry
{
    private const CACHE_TTL = 300;

    /** manifest 里覆盖层元信息的保留键。 */
    public const OVERLAY_KEY = '@overlay';

    /**
     * @var array<string, array{version: string, published_at: int}>|null
     */
    private ?array $indexCache = null;

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    /**
     * 全部已发布的动态模板包目录名，升序返回。
     *
     * @return array<int, string>
     */
    public function list(): array
    {
        $names = array_keys($this->loadIndex());
        sort($names);

        return $names;
    }

    public function exists(string $dir): bool
    {
        if (!self::isValidDirName($dir)) {
            return false;
        }

        return array_key_exists($dir, $this->loadIndex());
    }

    /**
     * @return array{version: string, published_at: int}|null
     */
    public function currentPointer(string $dir): ?array
    {
        return $this->loadIndex()[$dir] ?? null;
    }

    public function currentVersion(string $dir): ?string
    {
        return $this->currentPointer($dir)['version'] ?? null;
    }

    /**
     * `TemplatePackageService::writeVersion()` 成功写入 `current.json`
     * 后必须调用——发布/保存/删除/回滚/提升五种操作都经过那一个方法，
     * 因此只需要这一个调用点，不需要在五个公开方法各自登记一次。
     */
    public function invalidate(): void
    {
        $this->indexCache = null;
        $this->cacheKey->bumpDomain('template_pack');
    }

    /**
     * @return array<string, array{hash: string, size: int, mtime?: int}>|null
     */
    public function readManifest(string $dir, string $version): ?array
    {
        $decoded = $this->readManifestDocument($dir, $version);
        if ($decoded === null) {
            return null;
        }

        $manifest = [];
        foreach ($decoded as $relpath => $entry) {
            if (!is_string($relpath) || !is_array($entry) || !isset($entry['hash'], $entry['size'])) {
                continue;
            }
            $manifest[$relpath] = ['hash' => (string) $entry['hash'], 'size' => (int) $entry['size']];
            // ：文件内容最后一次变化的时间（unix 秒）；早期 manifest 没有这一项。
            if (isset($entry['mtime']) && is_int($entry['mtime'])) {
                $manifest[$relpath]['mtime'] = $entry['mtime'];
            }
        }

        return $manifest;
    }

    /**
     * 覆盖层版本的元信息：manifest 保留键 {@see OVERLAY_KEY} 的内容。覆盖层版本只存站点改动过的文件，
     * 其余文件按「覆盖层 → `theme/{dir}/`」逐文件回落；`removed` 是站点删掉的内建文件。不是覆盖层版本（市场包、
     * 另存为的新主题、旧的整包副本）或 manifest 读不到时返回 `null`。保留键没有 `hash`/`size`，{@see readManifest()}
     * 本来就会跳过它，只读文件清单的调用方看不到它。
     *
     * @return array{removed: list<string>}|null
     */
    public function readOverlay(string $dir, string $version): ?array
    {
        $meta = $this->readManifestDocument($dir, $version)[self::OVERLAY_KEY] ?? null;
        if (!is_array($meta) || ($meta['base'] ?? null) !== 'builtin') {
            return null;
        }

        $removed = [];
        foreach (is_array($meta['removed'] ?? null) ? $meta['removed'] : [] as $relpath) {
            if (is_string($relpath) && TemplateFilePathGuard::isSafeRelpath($relpath)) {
                $removed[] = $relpath;
            }
        }

        return ['removed' => $removed];
    }

    /**
     * manifest 原文。不做请求内缓存：同一个 `dir/version` 在测试里会被删掉重建成不同内容（固定版本号的夹具），缓存会读到旧的。
     *
     * @return array<mixed>|null
     */
    private function readManifestDocument(string $dir, string $version): ?array
    {
        try {
            $raw = Filesystem::disk('s3')->read(TemplatePackageKeys::manifestKey($dir, $version));
        } catch (Throwable) {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * `dir => {version, published_at}` 整表索引，命中缓存时零对象存储
     * 访问；未命中时回源对象存储重建（列目录 + 逐个读 `current.json`），
     * 重建成功（含"确认当前没有任何动态模板包"这个合法空表结果）才写回
     * 缓存，重建失败只降级本次调用，详见类文档。
     *
     * @return array<string, array{version: string, published_at: int}>
     */
    private function loadIndex(): array
    {
        if ($this->indexCache !== null) {
            return $this->indexCache;
        }

        $key    = $this->cacheKey->make('template_pack', '_', 'index');
        $cached = $this->cacheKey->get($key);
        if (is_array($cached)) {
            /** @var array<string, array{version: string, published_at: int}> $cached */
            $this->indexCache = $cached;

            return $cached;
        }

        try {
            $index = [];
            foreach (Filesystem::disk('s3')->listContents(TemplatePackageKeys::topPrefix(), false) as $item) {
                if (!$item->isDir()) {
                    continue;
                }

                $name = basename($item->path());
                if (!self::isValidDirName($name)) {
                    continue;
                }

                $pointer = $this->readCurrentPointerFromStorage($name);
                if ($pointer !== null) {
                    $index[$name] = $pointer;
                }
            }
        } catch (Throwable $e) {
            Log::warning('DynamicTemplatePackRegistry::loadIndex() 重建索引失败（对象存储不可达），本次请求按"当前没有任何动态模板包"降级，不写回缓存：' . $e->getMessage());

            // 只记本请求内的内存缓存，不写 Valkey——见类文档「对象存储不
            // 可达时不能把『重建失败』当成『确认没有动态包』缓存下来」。
            $this->indexCache = [];

            return [];
        }

        $this->indexCache = $index;
        $this->cacheKey->put($key, $index, self::CACHE_TTL);

        return $index;
    }

    /**
     * @return array{version: string, published_at: int}|null
     */
    private function readCurrentPointerFromStorage(string $dir): ?array
    {
        try {
            $raw = Filesystem::disk('s3')->read(TemplatePackageKeys::currentKey($dir));
        } catch (Throwable $e) {
            if (!$this->isMissingPointer($e)) {
                throw $e;
            }

            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['version'], $decoded['published_at'])) {
            return null;
        }

        return [
            'version'      => (string) $decoded['version'],
            'published_at' => (int) $decoded['published_at'],
        ];
    }

    private function isMissingPointer(Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof S3Exception) {
                $code = $current->getAwsErrorCode();

                return $code === 'NoSuchKey'
                    || (($code === null || $code === '') && $current->getStatusCode() === 404);
            }
        }

        return false;
    }

    private static function isValidDirName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,60}\z/', $name) === 1;
    }
}
