<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10BundledAddons;
use migration\support\V10SiteRoot;
use think\facade\Config;
use think\facade\Db;

/**
 * ：检测 v10 站点 `addons/` 下的第三方插件并逐个报告（只读，不写目标库）。
 *
 * v10 插件与 v11 插件体系不兼容（结构、钩子、安装方式都不同，见 `docs/v10-plugin-rewrite-guide.md`），
 * v11 不加载它们。这一步让站长在迁移前（`v10:precheck`）就知道哪些插件升级后不再工作、带了哪些数据表。
 *
 * 认定插件的条件照 v10 `get_addon_list()`（`vendor/karsonzhang/fastadmin-addons/src/common.php:134-170`）：
 * 目录下有 `ucfirst(name).php` 主类文件与含 `name` 的 `info.ini`。钩子名按 v10 规则（主类 public 方法去掉
 * 生命周期方法，转下划线）从主类文件文本里读，不执行插件代码；`install.sql` 按 v10 `importsql()` 的
 * `__PREFIX__` 替换解析建表语句，再查 v10 库行数。v10 自带的四个插件（`V10BundledAddons`）由 #538 处理，不报。
 *
 * ：v10 插件的前台路由（插件 config 的 `rewrite`/`domain`）刷新时汇总在 `application/extra/addons.php` 的 `route`
 * （fastadmin-addons `src/common.php:229-247`：字符串键是「规则 => 插件/控制器/方法」，数字键是 `{addon, domain, rule}` 域名组）。
 * v11 插件改用 `PluginRoutesInterface` 声明路由，旧规则不能照搬，每条报一条 warn，提示站长按改写指南移植。
 */
final class LegacyAddonsStep implements Step
{
    /** v10 主类里不是钩子的方法（`Addons` 基类与生命周期方法）。 */
    private const NON_HOOK_METHODS = ['install', 'uninstall', 'enable', 'disable', 'upgrade', '__construct', 'getinfo', 'getconfig', 'setinfo', 'setconfig', 'getfullconfig', 'checkconfig'];

    /** info.ini、主类、install.sql 只读前这么多字节，防异常大文件占满内存。 */
    private const MAX_FILE_BYTES = 1048576;

    private const ADDONS_CONFIG_FILE = 'application/extra/addons.php';

    public function __construct(private readonly string $v10Root)
    {
    }

    public function name(): string
    {
        return 'legacy_addons';
    }

    public function precheck(Report $report): void
    {
        $this->report($report);
    }

    public function run(Report $report): void
    {
        $this->report($report);
    }

    private function report(Report $report): void
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return;
        }
        $this->reportRoutes($report, $root);

        $addonsDir = $root . '/addons';
        if (!is_dir($addonsDir)) {
            return;
        }

        $names = scandir($addonsDir);
        if ($names === false) {
            return;
        }
        sort($names);
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || in_array($name, V10BundledAddons::NAMES, true)) {
                continue;
            }
            $dir = $addonsDir . '/' . $name;
            if (!is_dir($dir) || !is_file($dir . '/' . ucfirst($name) . '.php') || !is_file($dir . '/info.ini')) {
                continue;
            }
            $info = self::readIni($dir . '/info.ini');
            if (!isset($info['name'])) {
                continue;
            }

            $parts = [
                '插件 ' . $name . (isset($info['title']) ? "（{$info['title']}）" : ''),
                '版本 ' . ($info['version'] ?? '未知'),
                '作者 ' . ($info['author'] ?? '未知'),
                (string) ($info['state'] ?? '0') === '1' ? '已启用' : '未启用',
            ];
            $hooks   = self::hooks($dir . '/' . ucfirst($name) . '.php');
            $parts[] = $hooks === [] ? '无钩子' : '钩子 ' . implode(', ', $hooks);
            if (is_file($dir . '/install.sql')) {
                $parts[] = 'install.sql 建表：' . $this->tableSummary($dir . '/install.sql');
            }
            $parts[] = 'v11 不加载 v10 插件，升级后该插件功能不可用；改写方法见 docs/v10-plugin-rewrite-guide.md';

            $report->warn($this->name(), ReportCode::LEGACY_ADDON_NOT_SUPPORTED, 'addons/' . $name, 0, implode('；', $parts));
        }
    }

    private function reportRoutes(Report $report, string $root): void
    {
        $file = $root . '/' . self::ADDONS_CONFIG_FILE;
        if (!is_file($file)) {
            return;
        }
        try {
            $config = PhpArrayFileReader::read($file);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::ADDONS_CONFIG_FILE, 0, $e->getMessage());

            return;
        }
        $routes = is_array($config['route'] ?? null) ? $config['route'] : [];
        $hint   = 'v11 不注册 v10 插件路由，升级后这条地址不可用；按 docs/v10-plugin-rewrite-guide.md 在 v11 插件里实现 routes()/domain()';
        foreach ($routes as $rule => $target) {
            if (is_array($target)) {
                $domain = (string) ($target['domain'] ?? '');
                $addon  = (string) ($target['addon'] ?? '');
                $rules  = is_array($target['rule'] ?? null) ? $target['rule'] : [];
                if ($rules === []) {
                    $rules = [':controller/[:action]' => $addon . '/:controller/:action'];
                }
                foreach ($rules as $domainRule => $domainTarget) {
                    $report->warn($this->name(), ReportCode::LEGACY_ADDON_ROUTE_NOT_MIGRATED, self::ADDONS_CONFIG_FILE, 0, "插件 {$addon} 绑定域名 {$domain}：{$domainRule} → " . (is_string($domainTarget) ? $domainTarget : '') . '；' . $hint);
                }
            } elseif (is_string($target) && $target !== '') {
                $report->warn($this->name(), ReportCode::LEGACY_ADDON_ROUTE_NOT_MIGRATED, self::ADDONS_CONFIG_FILE, 0, '插件 ' . strstr($target . '/', '/', true) . "：{$rule} → {$target}；" . $hint);
            }
        }
    }

    /** @return array<string, string> */
    private static function readIni(string $path): array
    {
        $text = self::read($path);
        $data = $text === null ? false : @parse_ini_string($text, false, INI_SCANNER_RAW);
        if (!is_array($data)) {
            return [];
        }
        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $result[(string) $key] = trim($value);
            }
        }

        return $result;
    }

    /** @return list<string> 下划线钩子名（v10 `Loader::parseName($method, 0, false)`） */
    private static function hooks(string $classFile): array
    {
        $text = self::read($classFile);
        if ($text === null || preg_match_all('/\bpublic\s+function\s+&?\s*([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $text, $matches) === false) {
            return [];
        }
        $hooks = [];
        foreach ($matches[1] as $method) {
            if (in_array(strtolower($method), self::NON_HOOK_METHODS, true)) {
                continue;
            }
            $hooks[] = strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $method));
        }

        return array_values(array_unique($hooks));
    }

    private function tableSummary(string $sqlFile): string
    {
        $sql = self::read($sqlFile);
        if ($sql === null || preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $sql, $matches) === 0) {
            return '未解析出表名';
        }
        $prefix = (string) Config::get('database.connections.v10.prefix', 'mac_');
        $tables = [];
        foreach (array_unique($matches[1]) as $raw) {
            $table    = str_ireplace('__PREFIX__', $prefix, $raw);
            $tables[] = $table . ' ' . $this->rowCount($table);
        }

        return implode('，', $tables);
    }

    private function rowCount(string $table): string
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect('v10');
        if ($connection->query('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]) === []) {
            return '表不存在';
        }
        $rows = $connection->query('SELECT COUNT(*) AS c FROM `' . str_replace('`', '', $table) . '`');

        return (int) ($rows[0]['c'] ?? 0) . ' 行';
    }

    /** 只读前 MAX_FILE_BYTES 字节：带数据的 install.sql 可能很大，建表语句在前面。 */
    private static function read(string $path): ?string
    {
        $text = @file_get_contents($path, false, null, 0, self::MAX_FILE_BYTES);

        return $text === false ? null : $text;
    }
}
