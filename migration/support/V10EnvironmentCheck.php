<?php

declare(strict_types=1);

namespace migration\support;

use migration\Report;
use migration\ReportCode;
use think\facade\Config;
use think\facade\Db;
use think\facade\Filesystem;

/**
 * ：`v10:precheck` 整体预检的环境检查——v10 版本、表结构、字符集、对象存储。
 * 依据与取值见  第一节。
 */
final class V10EnvironmentCheck
{
    private const STEP = 'environment';

    /**
     * v11 迁移支持的最低 v10 版本：v10 master 的版本号（maccms10 `507be8bc`「更新至 v2026.1000.4056」）。
     * 更早的版本先在 v10 后台在线升级，`application/data/update/database.php` 会把表结构补齐。
     */
    public const MIN_VERSION = '2026.1000.4056';

    public static function runAll(Report $report, string $v10Root): void
    {
        self::version($report, $v10Root);
        self::schema($report);
        self::charset($report);
        self::storage($report);
    }

    /** 未配置根目录时跳过：需要根目录的步骤已各自报 `v10_site_root_missing`。 */
    public static function version(Report $report, string $v10Root): void
    {
        if ($v10Root === '') {
            return;
        }
        $path = rtrim($v10Root, '/') . '/application/extra/version.php';
        try {
            $data = PhpArrayFileReader::read($path);
        } catch (\Throwable $e) {
            $report->error(self::STEP, ReportCode::V10_VERSION_UNKNOWN, 'application/extra/version.php', 0, '读不到 v10 版本号：' . $e->getMessage());

            return;
        }
        $code = $data['code'] ?? null;
        if (!is_string($code) || preg_match('/^\d+\.\d+\.\d+$/', $code) !== 1) {
            $report->error(self::STEP, ReportCode::V10_VERSION_UNKNOWN, 'application/extra/version.php', 0, 'version.php 里没有合法的 code');

            return;
        }
        if (version_compare($code, self::MIN_VERSION, '<')) {
            $report->error(self::STEP, ReportCode::V10_VERSION_UNSUPPORTED, 'application/extra/version.php', 0, "v10 版本 {$code} 低于支持的最低版本 " . self::MIN_VERSION . '，先在 v10 后台在线升级');
        } elseif (version_compare($code, self::MIN_VERSION, '>')) {
            $report->warn(self::STEP, ReportCode::V10_VERSION_UNTESTED, 'application/extra/version.php', 0, "v10 版本 {$code} 高于验证过的版本 " . self::MIN_VERSION . '，以缺表缺列检查为准');
        }
    }

    public static function schema(Report $report): void
    {
        $prefix = (string) Config::get('database.connections.v10.prefix', 'mac_');
        $actual = [];
        foreach (self::v10()->query('SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()') as $row) {
            $actual[(string) $row['t']][(string) $row['c']] = true;
        }

        foreach (V10SchemaManifest::TABLES as $table => $columns) {
            $name = $prefix . $table;
            if (!isset($actual[$name])) {
                if (in_array($table, V10SchemaManifest::OPTIONAL, true)) {
                    $report->info(self::STEP, ReportCode::V10_OPTIONAL_TABLE_MISSING, $name, 0, "{$name} 不存在，相关步骤按无数据处理");
                } else {
                    $report->error(self::STEP, ReportCode::V10_TABLE_MISSING, $name, 0, "v10 缺少表 {$name}，先在 v10 后台在线升级；并确认 V10_DB_PREFIX 与 v10 一致");
                }

                continue;
            }
            $missing  = array_values(array_filter($columns, static fn (string $column): bool => !isset($actual[$name][$column])));
            $optional = array_values(array_intersect($missing, V10SchemaManifest::OPTIONAL_COLUMNS[$table] ?? []));
            if ($optional !== []) {
                $report->info(self::STEP, ReportCode::V10_OPTIONAL_COLUMN_MISSING, $name, 0, "{$name} 没有列：" . implode(', ', $optional) . '（在线升级形态），按该形态迁移');
                $missing = array_values(array_diff($missing, $optional));
            }
            if ($missing !== []) {
                $report->error(self::STEP, ReportCode::V10_COLUMN_MISSING, $name, 0, "{$name} 缺少列：" . implode(', ', $missing) . '，先在 v10 后台在线升级');
            }
        }
    }

    /**
     * 只看迁移读取的表：表是 utf8mb4 而连接字符集不是，4 字节字符读出来会变成 `?`（error）；
     * 表不是 utf8mb4（v10 建表默认 utf8）时按同一字符集读取没有损失，给一条说明（info）。
     */
    public static function charset(Report $report): void
    {
        $connectionCharset = strtolower((string) Config::get('database.connections.v10.charset', 'utf8'));
        $prefix            = (string) Config::get('database.connections.v10.prefix', 'mac_');

        $wide   = [];
        $narrow = [];
        foreach (self::v10()->query('SELECT TABLE_NAME AS t, TABLE_COLLATION AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()') as $row) {
            $table = (string) $row['t'];
            if (!str_starts_with($table, $prefix) || !isset(V10SchemaManifest::TABLES[substr($table, strlen($prefix))])) {
                continue;
            }
            $charset = strtolower(explode('_', (string) $row['c'])[0]);
            if ($charset === 'utf8mb4') {
                $wide[] = $table;
            } else {
                $narrow[$charset] = ($narrow[$charset] ?? 0) + 1;
            }
        }

        if ($wide !== [] && $connectionCharset !== 'utf8mb4') {
            $report->error(self::STEP, ReportCode::V10_CHARSET_MISMATCH, 'v10', 0, "V10_DB_CHARSET={$connectionCharset}，但这些表是 utf8mb4：" . implode(', ', $wide) . '；把 V10_DB_CHARSET 改成 utf8mb4');
        }
        if ($narrow !== []) {
            $parts = [];
            foreach ($narrow as $charset => $count) {
                $parts[] = "{$charset} {$count} 张";
            }
            $report->info(self::STEP, ReportCode::V10_CHARSET_NOT_UTF8MB4, 'v10', 0, 'v10 数据表字符集：' . implode('，', $parts) . "（不是 utf8mb4），连接字符集 {$connectionCharset}，按同一字符集读取无损");
        }
    }

    /** 在默认磁盘写入并删除一个探测对象。 */
    public static function storage(Report $report): void
    {
        $disk = (string) Config::get('filesystem.default');
        $path = '.cmsai-precheck/' . bin2hex(random_bytes(8)) . '.txt';
        try {
            $storage = Filesystem::disk($disk);
            $storage->write($path, 'v10 precheck probe');
            $storage->delete($path);
        } catch (\Throwable $e) {
            $report->error(self::STEP, ReportCode::STORAGE_UNREACHABLE, 'filesystem.' . $disk, 0, '对象存储写入/删除探测对象失败：' . $e->getMessage());
        }
    }

    private static function v10(): \think\db\PDOConnection
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect('v10');

        return $connection;
    }
}
