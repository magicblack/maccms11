<?php

declare(strict_types=1);

namespace app\common\plugin;

use Phinx\Config\Config as PhinxConfig;
use Phinx\Db\Adapter\AdapterFactory;
use Phinx\Db\Adapter\AdapterInterface;
use Phinx\Migration\MigrationInterface;
use Phinx\Util\Util;
use RuntimeException;
use think\App;
use think\migration\NullOutput;

/**
 * 插件迁移执行器（阶段 18「插件体系」计划任务包 18A，取舍 1）。
 *
 * `topthink/think-migration` 自带的 `migrate:run`/`migrate:rollback`
 * 命令把迁移目录（`database/migrations`）与版本表名（`database.
 * migration_table` 配置，默认 `migrations`）都硬编码为单一全局值
 * （`think\migration\command\Migrate::getPath()`/`Command::getDbConfig()`
 * 源码已核实），不支持"这次只跑某一个独立目录、记到独立版本表"这种
 * 按插件隔离的调用方式，因此本类不复用那两个命令，而是直接调用它们
 * 底层依赖的 Phinx `AdapterFactory`/`MigrationInterface` API，对每个
 * 插件单独构造一个指向 `PluginInterface::migrationsPath()` 目录、
 * `migration_table = plugin_<slug>_migrations` 的适配器——这就是计划
 * 取舍 1「走既有 phinx 迁移体系的独立目录与版本表前缀」的落地方式：
 * "独立目录"＝插件自己的迁移目录，"版本表前缀"＝每个插件一张独立的
 * `plugin_<slug>_migrations` 版本表，与核心 `migrations` 表和其它插件
 * 的版本表互不干扰，因此插件迁移版本号不需要与核心迁移或其它插件的
 * 版本号协调、不会撞号。
 *
 * 数据库连接信息取自 `database.connections.<default>`（与核心迁移用
 * 同一个连接，同一个 MySQL 实例，只是版本表名不同），不支持
 * `deploy=1`（读写分离）以外的场景之外的复杂配置——与核心迁移命令的
 * 支持范围一致，本仓库目前也确实是这个形态。
 */
final class PluginMigrationRunner
{
    public function __construct(private readonly App $app)
    {
    }

    /**
     * 跑该插件目录下全部尚未应用的迁移（按版本号升序）。
     *
     * @return list<int> 本次执行的版本号（升序；全部已执行时为空）
     */
    public function migrateUp(PluginInterface $plugin): array
    {
        return $this->migrateUpFromPath($plugin->slug(), $plugin->migrationsPath());
    }

    /**
     * @param array<int, string>|null $files
     *
     * @return list<int> 本次执行的版本号（升序）
     */
    public function migrateUpFromPath(string $slug, string $path, ?array $files = null, ?string $root = null): array
    {
        $adapter    = $this->buildAdapter($slug);
        $migrations = $this->loadMigrations($path, $files, $root);
        $applied    = $adapter->getVersions();

        ksort($migrations);
        $done = [];
        foreach ($migrations as $version => $migration) {
            if (!in_array($version, $applied, true)) {
                $this->execute($adapter, $migration, MigrationInterface::UP);
                $done[] = $version;
            }
        }

        return $done;
    }

    /**
     * 该插件目录下尚未应用的迁移版本号（升序），只读、不执行。
     *
     * @return list<int>
     */
    public function pendingVersions(PluginInterface $plugin): array
    {
        $adapter    = $this->buildAdapter($plugin->slug());
        $migrations = $this->loadMigrations($plugin->migrationsPath());
        $applied    = $adapter->getVersions();

        $pending = array_values(array_filter(array_keys($migrations), static fn (int $version): bool => !in_array($version, $applied, true)));
        sort($pending);

        return $pending;
    }

    /**
     * 回滚该插件目录下全部已应用的迁移（按版本号降序，即完全撤销这个
     * 插件建过的全部表结构）。只有 `PluginManager::uninstall()` 带显式
     * 删数据确认标志时才会调用本方法（取舍 1：卸载默认保留数据表）。
     */
    public function migrateDown(PluginInterface $plugin): void
    {
        $this->migrateDownFromPath($plugin->slug(), $plugin->migrationsPath());
    }

    /** @param array<int, string>|null $files */
    public function migrateDownFromPath(string $slug, string $path, ?array $files = null, ?string $root = null): void
    {
        $adapter    = $this->buildAdapter($slug);
        $migrations = $this->loadMigrations($path, $files, $root);
        $applied    = $adapter->getVersions();

        krsort($migrations);
        foreach ($migrations as $version => $migration) {
            if (in_array($version, $applied, true)) {
                $this->execute($adapter, $migration, MigrationInterface::DOWN);
            }
        }
    }

    private function buildAdapter(string $slug): AdapterInterface
    {
        $config  = $this->dbConfig($slug);
        $adapter = AdapterFactory::instance()->getAdapter($config['adapter'], $config);

        if ($adapter->hasOption('table_prefix') || $adapter->hasOption('table_suffix')) {
            $adapter = AdapterFactory::instance()->getWrapper('prefix', $adapter);
        }

        $adapter->setOutput(new NullOutput());

        return $adapter;
    }

    /**
     * @return array<string, mixed>
     */
    private function dbConfig(string $slug): array
    {
        $default = $this->app->config->get('database.default');
        /** @var array<string, mixed> $config */
        $config = (array) $this->app->config->get("database.connections.{$default}");

        if ((int) ($config['deploy'] ?? 0) === 0) {
            $dbConfig = [
                'adapter'      => $config['type'],
                'host'         => $config['hostname'],
                'name'         => $config['database'],
                'user'         => $config['username'],
                'pass'         => $config['password'],
                'port'         => $config['hostport'],
                'charset'      => $config['charset'],
                'suffix'       => $config['suffix'] ?? '',
                'table_prefix' => $config['prefix'],
            ];
        } else {
            $dbConfig = [
                'adapter'      => explode(',', (string) $config['type'])[0],
                'host'         => explode(',', (string) $config['hostname'])[0],
                'name'         => explode(',', (string) $config['database'])[0],
                'user'         => explode(',', (string) $config['username'])[0],
                'pass'         => explode(',', (string) $config['password'])[0],
                'port'         => explode(',', (string) $config['hostport'])[0],
                'charset'      => explode(',', (string) $config['charset'])[0],
                'suffix'       => explode(',', (string) ($config['suffix'] ?? ''))[0],
                'table_prefix' => explode(',', (string) $config['prefix'])[0],
            ];
        }

        // 独立版本表：与核心 migrations 表、其它插件的版本表互不干扰，
        // 见类文档。
        $dbConfig['migration_table'] = 'plugin_' . $slug . '_migrations';
        $dbConfig['version_order']   = PhinxConfig::VERSION_ORDER_CREATION_TIME;

        return $dbConfig;
    }

    /**
     * @param array<int, string>|null $files
     * @return array<int, MigrationInterface>
     */
    private function loadMigrations(string $path, ?array $files = null, ?string $root = null): array
    {
        if (!is_dir($path)) {
            return [];
        }

        $phpFiles = $files === null ? (glob($path . DIRECTORY_SEPARATOR . '*.php') ?: []) : array_map(static fn (string $file): string => $root . DIRECTORY_SEPARATOR . $file, $files);

        /** @var array<int, MigrationInterface> $migrations */
        $migrations = [];
        /** @var array<string, string> $fileNames */
        $fileNames = [];

        foreach ($phpFiles as $filePath) {
            if ($root !== null && !\app\common\service\plugin\market\PluginFilePathGuard::isContainedRealpath($filePath, $root)) {
                throw new RuntimeException('Market migration path is not contained');
            }
            $basename = basename($filePath);
            if (!Util::isValidMigrationFileName($basename)) {
                continue;
            }

            $version = Util::getVersionFromFileName($basename);
            if (isset($migrations[$version])) {
                throw new RuntimeException(sprintf('插件迁移版本号重复：%s 与已加载的版本 %d 冲突', $filePath, $version));
            }

            $class = Util::mapFileNameToClassName($basename);
            if (isset($fileNames[$class])) {
                throw new RuntimeException(sprintf('插件迁移类名重复：%s 与 %s', $basename, $fileNames[$class]));
            }
            $fileNames[$class] = $basename;

            if ($root !== null && class_exists($class, false)) {
                $reflection = new \ReflectionClass($class);
                if ($reflection->getFileName() !== realpath($filePath)) {
                    throw new RuntimeException('Market migration class is already loaded from another package');
                }
            }

            require_once $filePath;
            if (!class_exists($class)) {
                throw new RuntimeException(sprintf('插件迁移文件 %s 中找不到类 %s', $filePath, $class));
            }

            /** @var MigrationInterface $migration */
            $migration = new $class('default', $version, null, null);

            $migrations[$version] = $migration;
        }

        return $migrations;
    }

    private function execute(AdapterInterface $adapter, MigrationInterface $migration, string $direction): void
    {
        $migration->setAdapter($adapter);
        $migration->setMigratingUp($direction === MigrationInterface::UP);
        $migration->preFlightCheck();

        if ($adapter->hasTransactions()) {
            $adapter->beginTransaction();
        }

        $startTime = time();

        if (method_exists($migration, MigrationInterface::CHANGE)) {
            if ($direction === MigrationInterface::DOWN) {
                /** @var \Phinx\Db\Adapter\ProxyAdapter $proxyAdapter */
                $proxyAdapter = AdapterFactory::instance()->getWrapper('proxy', $adapter);
                $migration->setAdapter($proxyAdapter);
                $migration->{MigrationInterface::CHANGE}();
                $proxyAdapter->executeInvertedCommands();
                $migration->setAdapter($adapter);
            } else {
                $migration->{MigrationInterface::CHANGE}();
            }
        } else {
            $migration->{$direction}();
        }

        if ($adapter->hasTransactions()) {
            $adapter->commitTransaction();
        }

        $migration->postFlightCheck();

        $adapter->migrated($migration, $direction, date('Y-m-d H:i:s', $startTime), date('Y-m-d H:i:s', time()));
    }
}
