<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\plugin\PluginRegistry;
use app\common\service\TemplateListService;
use Phinx\Util\Util;

/**
 * 市场插件包 manifest 的结构性校验（阶段 19「插件在线安装」计划任务包
 * PLG-1，设计文档第 3.2 节）。
 *
 * **manifest 优先、绝不先执行代码**：本类全部校验只读 manifest 这份
 * JSON 数据本身，**不 `require` 任何 `.php` 文件、不实例化任何类**——
 * 这是相对 v10「反射插件主类的 public 方法」与 v11 现有内建插件「调用
 * `$plugin->hooks()`」两种既有做法的一次刻意收紧：市场插件代码来自
 * 对象存储、未经人工审核，必须先把能在数据层面确认的事情全部确认完，
 * 再决定要不要执行这份代码（`.php` 文件第一次被 `require` 之后的
 * "manifest 与代码实际行为一致性复核"是另一个方法，见
 * {@see PluginManifestConsistencyChecker}，那一步执行时代码已经跑过一次，
 * 明确不是安全边界，只是发现打包疏漏）。
 *
 * 校验项（全部对应设计文档 3.2 节 manifest 示例结构，`slug`/`migrations`/
 * `entry_class` 比设计原文更严，理由见各项）：
 * - `slug` 匹配 {@see PluginPackageKeys::isValidSlug()}（市场插件不允许
 *   连字符，避免 `demo-x` 与 `demo_x` 撞同一个命名空间）。
 * - `name`/`version`/`author` 是非空字符串，长度不超过 `plugin` 表对应列
 *   （100/20/100）。
 * - `entry_class` 匹配 `plugin_market\{slug}\` 前缀，其后的类路径逐段是
 *   合法标识符（拒绝 `..`、空段、反斜杠之外的任何字符），总长不超过 191
 *   （`plugin.entry_class` 列宽），且它映射出的 `.php` 文件必须在 `files`
 *   里。
 * - `hooks` 里每一项都是 `PluginRegistry::hookPoints()` 的已知钩子名。
 * - `config_fields` 里每一项的 `type` 都落在
 *   `PluginRegistry::CONFIG_FIELD_TYPES` 词汇表内。
 * - `routes`若是存在必须是 list，每项含非空字符串 `method`/`path` 与两字符串
 *   `handler`；handler 类必须在 `plugin_market\{slug}\` 命名空间内，且对应 `.php` 文件在
 *   `files` 里。方法白名单/path 正则/方法存在性属于路由语义，留给 `PluginRouteService`
 *   （安装/启用时返回 `plugin_route_invalid`），本类只做不执行代码的结构性检查。
 * - `domain`若是存在必须是字符串或 null。
 * - `migrations` 里每个条目都是 `migrations/{文件名}.php`（无子目录），
 *   路径安全、文件名通过 Phinx `Util::isValidMigrationFileName()`（与
 *   `PluginMigrationRunner` 加载插件迁移时用的同一个校验函数）、不重复、
 *   在 `files` 里；反过来 `files` 里每个 `migrations/*.php` 也必须在列表
 *   里——二者一一对应，不允许包里夹带一份 manifest 没声明的迁移。
 * - `files` 是必填映射表，每一项的 `hash` 是 `sha256:` 前缀 + 64 位
 *   十六进制、`size` 是非负整数，且 key（relpath）本身通过
 *   {@see PluginFilePathGuard::isSafeRelpath()}。
 * - `package_hash` 同样是 `sha256:` 前缀 + 64 位十六进制。
 *
 * 返回值是错误信息列表，空数组表示校验通过——调用方（本地缓存物化/
 * 安装流程）据此决定是否继续，本类自己不记日志、不做 I/O。
 */
final class PluginManifestValidator
{
    private const HASH_PATTERN = '/^sha256:[0-9a-f]{64}\z/';

    /** `entry_class` 前缀之后的类路径：逐段合法 PHP 标识符，段间用反斜杠。 */
    private const CLASS_PATH_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/';

    private const ENTRY_CLASS_MAX_LENGTH = 191;

    private const MIGRATIONS_DIR = 'migrations/';

    private function __construct()
    {
    }

    private static function isValidImage(mixed $image): bool
    {
        return is_string($image) && ($image === '' || (strlen($image) <= 500 && preg_match('#^https?://[^\s/]#i', $image) === 1));
    }

    /**
     * @param array<string, mixed> $manifest
     *
     * @return array<int, string> 错误信息列表，空数组表示通过
     */
    public static function validate(array $manifest): array
    {
        $errors = [];

        $slug = $manifest['slug'] ?? null;
        if (!is_string($slug) || !PluginPackageKeys::isValidSlug($slug)) {
            $errors[] = 'slug 缺失或格式不合法';
            // slug 都不合法，后面依赖 slug 的校验（entry_class 前缀）没有
            // 意义，直接返回。
            return $errors;
        }

        foreach (['name' => 100, 'version' => 20, 'author' => 100] as $field => $maxLength) {
            $value = $manifest[$field] ?? null;
            if (!is_string($value) || $value === '' || mb_strlen($value) > $maxLength) {
                $errors[] = "{$field} 缺失、不是字符串或超过 {$maxLength} 个字符";
            }
        }

        // ：可选展示字段，安装登记时写入 `plugin.intro`/`plugin.image`（列宽 500）。图片只收 http(s) 绝对地址：
        // 插件包在对象存储里，没有可供浏览器直接访问的包内路径。
        if (array_key_exists('intro', $manifest) && (!is_string($manifest['intro']) || mb_strlen($manifest['intro']) > 500)) {
            $errors[] = 'intro 不是字符串或超过 500 个字符';
        }
        if (array_key_exists('image', $manifest) && !self::isValidImage($manifest['image'])) {
            $errors[] = 'image 必须是 http(s) 绝对地址且不超过 500 个字符';
        }
        if (array_key_exists('theme', $manifest)) {
            $theme = $manifest['theme'];
            if (!is_string($theme) || !TemplateListService::isValidName($theme) || str_starts_with($theme, '_')) {
                $errors[] = 'theme 不是合法的主题目录名';
            }
        }

        $files = $manifest['files'] ?? null;
        // files 不是数组时下面单独报错，这里只是让依赖它的校验有个空集可用。
        $fileMap = is_array($files) ? $files : [];

        $entryClass = $manifest['entry_class'] ?? null;
        if (!is_string($entryClass) || $entryClass === '') {
            $errors[] = 'entry_class 缺失';
        } else {
            $expectedPrefix = 'plugin_market\\' . self::slugToSnake($slug) . '\\';
            if (!str_starts_with($entryClass, $expectedPrefix)) {
                $errors[] = "entry_class 命名空间前缀不合法，期望以 {$expectedPrefix} 开头";
            } else {
                $classPath = substr($entryClass, strlen($expectedPrefix));
                if (strlen($entryClass) > self::ENTRY_CLASS_MAX_LENGTH) {
                    $errors[] = 'entry_class 超过 ' . self::ENTRY_CLASS_MAX_LENGTH . ' 个字符';
                } elseif (preg_match(self::CLASS_PATH_PATTERN, $classPath) !== 1) {
                    $errors[] = 'entry_class 类路径含非法字符或空段：' . $classPath;
                } else {
                    $entryFile = str_replace('\\', '/', $classPath) . '.php';
                    if (!array_key_exists($entryFile, $fileMap)) {
                        $errors[] = "entry_class 对应的文件不在 files 里：{$entryFile}";
                    }
                }
            }
        }

        $hooks = $manifest['hooks'] ?? [];
        if (!is_array($hooks)) {
            $errors[] = 'hooks 必须是数组';
        } else {
            $knownHooks = PluginRegistry::hookPoints();
            foreach ($hooks as $hook) {
                if (!is_string($hook) || !in_array($hook, $knownHooks, true)) {
                    $errors[] = 'hooks 包含未知钩子点：' . (is_string($hook) ? $hook : gettype($hook));
                }
            }
        }

        $configFields = $manifest['config_fields'] ?? [];
        if (!is_array($configFields)) {
            $errors[] = 'config_fields 必须是对象';
        } else {
            foreach ($configFields as $key => $field) {
                if (!is_array($field)) {
                    $errors[] = "config_fields.{$key} 必须是对象";
                    continue;
                }
                $type = $field['type'] ?? null;
                if (!is_string($type) || !in_array($type, PluginRegistry::CONFIG_FIELD_TYPES, true)) {
                    $errors[] = "config_fields.{$key} 的 type 未知：" . (is_string($type) ? $type : gettype($type));
                }
            }
        }

        if (array_key_exists('routes', $manifest)) {
            $errors = array_merge($errors, self::routeErrors($manifest['routes'], $fileMap, $slug));
        }
        if (array_key_exists('domain', $manifest) && $manifest['domain'] !== null && !is_string($manifest['domain'])) {
            $errors[] = 'domain 必须是字符串或 null';
        }

        if (!is_array($files)) {
            $errors[] = 'files 必须是对象';
        } else {
            foreach ($files as $relpath => $meta) {
                if (!is_string($relpath) || !PluginFilePathGuard::isSafeRelpath($relpath)) {
                    $errors[] = 'files 包含不安全的 relpath：' . (is_string($relpath) ? $relpath : gettype($relpath));
                    continue;
                }
                if (!is_array($meta)) {
                    $errors[] = "files.{$relpath} 必须是对象";
                    continue;
                }
                $hash = $meta['hash'] ?? null;
                if (!is_string($hash) || preg_match(self::HASH_PATTERN, $hash) !== 1) {
                    $errors[] = "files.{$relpath} 的 hash 格式不合法";
                }
                $size = $meta['size'] ?? null;
                if (!is_int($size) || $size < 0) {
                    $errors[] = "files.{$relpath} 的 size 必须是非负整数";
                }
            }
        }

        $migrations = $manifest['migrations'] ?? [];
        if (!is_array($migrations)) {
            $errors[] = 'migrations 必须是数组';
        } else {
            $declared = [];
            foreach ($migrations as $migrationFile) {
                if (!is_string($migrationFile)) {
                    $errors[] = 'migrations 包含非字符串项';
                    continue;
                }
                if (!self::isValidMigrationEntry($migrationFile)) {
                    $errors[] = 'migrations 条目不合法（必须是 migrations/ 下无子目录、符合 Phinx 命名的 .php 文件）：' . $migrationFile;
                    continue;
                }
                if (isset($declared[$migrationFile])) {
                    $errors[] = 'migrations 含重复条目：' . $migrationFile;
                    continue;
                }
                $declared[$migrationFile] = true;
                if (!array_key_exists($migrationFile, $fileMap)) {
                    $errors[] = "migrations 声明的文件不在 files 里：{$migrationFile}";
                }
            }
            foreach (array_keys($fileMap) as $relpath) {
                if (is_string($relpath)
                    && str_starts_with($relpath, self::MIGRATIONS_DIR)
                    && str_ends_with($relpath, '.php')
                    && !isset($declared[$relpath])) {
                    $errors[] = "files 里的迁移文件没有在 migrations 里声明：{$relpath}";
                }
            }
        }

        $packageHash = $manifest['package_hash'] ?? null;
        if (!is_string($packageHash) || preg_match(self::HASH_PATTERN, $packageHash) !== 1) {
            $errors[] = 'package_hash 缺失或格式不合法';
        }

        return $errors;
    }

    /**
     * 市场插件 manifest 的 `routes` 结构校验：不做方法白名单/path 正则（那是
     * `PluginRouteService` 的路由语义校验），只确认形状能安全地进入快照与冲突比较。
     *
     * @param mixed                $routes
     * @param array<string, mixed> $fileMap
     *
     * @return array<int, string>
     */
    private static function routeErrors(mixed $routes, array $fileMap, string $slug): array
    {
        if (!is_array($routes) || !array_is_list($routes)) {
            return ['routes 必须是数组'];
        }

        $errors         = [];
        $expectedPrefix = 'plugin_market\\' . self::slugToSnake($slug) . '\\';
        foreach ($routes as $index => $route) {
            if (!is_array($route)) {
                $errors[] = "routes.{$index} 必须是对象";
                continue;
            }
            foreach (['method', 'path'] as $key) {
                $value = $route[$key] ?? null;
                if (!is_string($value) || $value === '') {
                    $errors[] = "routes.{$index}.{$key} 必须是非空字符串";
                }
            }
            $handler = $route['handler'] ?? null;
            if (!is_array($handler) || !array_is_list($handler) || count($handler) !== 2
                                    || !is_string($handler[0]) || $handler[0] === '' || !is_string($handler[1]) || $handler[1] === '') {
                $errors[] = "routes.{$index}.handler 必须是 [类名, 方法名]";
                continue;
            }
            if (!str_starts_with($handler[0], $expectedPrefix)) {
                $errors[] = "routes.{$index}.handler 命名空间前缀不合法，期望以 {$expectedPrefix} 开头";
                continue;
            }
            $classPath = substr($handler[0], strlen($expectedPrefix));
            if (preg_match(self::CLASS_PATH_PATTERN, $classPath) !== 1) {
                $errors[] = "routes.{$index}.handler 类路径含非法字符或空段：{$classPath}";
                continue;
            }
            $file = str_replace('\\', '/', $classPath) . '.php';
            if (!array_key_exists($file, $fileMap)) {
                $errors[] = "routes.{$index}.handler 对应的文件不在 files 里：{$file}";
            }
        }

        return $errors;
    }

    /**
     * `migrations/{文件名}`：路径安全、扩展名 `.php`、目录后面直接是文件名
     * （不含子目录）、文件名通过 Phinx 迁移命名校验。
     */
    private static function isValidMigrationEntry(string $entry): bool
    {
        if (!PluginFilePathGuard::isSafeRelpath($entry)
            || !str_starts_with($entry, self::MIGRATIONS_DIR)
            || !str_ends_with($entry, '.php')) {
            return false;
        }

        $basename = substr($entry, strlen(self::MIGRATIONS_DIR));
        if (str_contains($basename, '/')) {
            return false;
        }

        return Util::isValidMigrationFileName($basename);
    }

    /** `demo-second` 这类含连字符的 slug 转成 entry_class 命名空间要求的下划线形式。 */
    private static function slugToSnake(string $slug): string
    {
        return str_replace('-', '_', $slug);
    }
}
