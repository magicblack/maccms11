<?php

declare(strict_types=1);

namespace app\common\service\database;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Config;
use think\facade\Db;

/**
 * 后台数据库管理·表清单（阶段 12「后台管理全集」计划任务包 12D「数据库
 * 管理」，v11 取舍 1）：表名／行数／占用空间一律现查
 * `information_schema.tables`，不维护任何本地缓存副本——这张清单同时是
 * `DatabaseMaintainService` 白名单校验表名的唯一依据（不接受请求里的
 * 任意字符串拼进 SQL）。
 *
 * `SELECT ... FROM information_schema.tables WHERE table_schema = :schema`
 * 是固定的 SQL 模板（代码常量），`:schema` 走命名绑定参数，不做任何字符串
 * 拼接；`:schema` 的取值来自服务端自己的数据库连接配置
 * （`database.connections.mysql.database`），不是请求输入。
 */
final class DatabaseTablesService
{
    /**
     * 备份/还原范围排除的表：`db_backup_task` 是任务状态机自己的记账表。
     * 如果整库备份/还原把它也当作普通数据处理，还原会用"目标备份拍下那一刻
     * 的旧快照"整表覆盖掉它——而这张表此时正记录着"当前正在执行的这次还原
     * 任务"本身，覆盖之后这一行凭空消失，`RestoreJob` 随后的
     * `markDone()`/`markFailed()` 条件更新会因为找不到这一行而静默失效，
     * 任务状态永远停在 `running`。因此备份/还原的范围（`DbDumpWriter`）
     * 显式排除这张表，只处理业务数据；表级维护动作（optimize/repair/
     * analyze，`DatabaseMaintainService`）不受影响，仍然可以对它操作
     * （见 `tableNames()`，两者是不同的白名单）。
     *
     * @var list<string>
     */
    private const BACKUP_EXCLUDED_TABLES = ['db_backup_task'];

    /**
     * `DbRestoreExecutor` 的临时表命名前缀（独立审核 P1-1 返工：临时表名
     * + 多表 `RENAME TABLE` 原子换入）——一次正常的还原里这些表只是
     * 转瞬即逝的中间状态，一次异常中止的还原可能把它们遗留下来直到下一次
     * 还原开始前的防御性清理；无论哪种情况都**不应该**出现在运维看的表
     * 清单里，也不参与备份范围（否则会把还没清理掉的还原中间产物当成
     * 正常业务表备份下去）。常量放在这里（而不是 `DbRestoreExecutor` 自己
     * 私有）是为了让"什么算真实表"只有一处定义，避免两边前缀拼写漂移。
     */
    public const RESTORE_TEMP_PREFIX = '__restore_tmp_';
    public const RESTORE_OLD_PREFIX  = '__old_';

    /**
     * @return array<int, array{name: string, rows: int, data_bytes: int, index_bytes: int, engine: ?string}>
     */
    public function list(): array
    {
        $schema = $this->currentSchema();

        $rows = Db::query(
            'SELECT `table_name` AS `name`, `engine` AS `engine`, `table_rows` AS `rows`, '
            . '`data_length` AS `data_bytes`, `index_length` AS `index_bytes` '
            . 'FROM `information_schema`.`tables` '
            . 'WHERE `table_schema` = :schema AND `table_type` = :table_type '
            . 'AND `table_name` NOT LIKE :tmp_pattern AND `table_name` NOT LIKE :old_pattern '
            . 'ORDER BY `table_name` ASC',
            [
                'schema'      => $schema,
                'table_type'  => 'BASE TABLE',
                'tmp_pattern' => self::RESTORE_TEMP_PREFIX . '%',
                'old_pattern' => self::RESTORE_OLD_PREFIX . '%',
            ],
        );

        return array_map(static fn (array $row): array => [
            'name'        => (string) $row['name'],
            'rows'        => (int) $row['rows'],
            'data_bytes'  => (int) $row['data_bytes'],
            'index_bytes' => (int) $row['index_bytes'],
            'engine'      => $row['engine'] !== null ? (string) $row['engine'] : null,
        ], $rows);
    }

    /**
     * 本库实际存在的基础表名清单（`DatabaseMaintainService` 的白名单
     * 来源），只查表名，不带行数/大小这些统计列。不含 `DbRestoreExecutor`
     * 的临时/旧表（见 `RESTORE_TEMP_PREFIX`/`RESTORE_OLD_PREFIX`）。
     *
     * @return list<string>
     */
    public function tableNames(): array
    {
        $schema = $this->currentSchema();

        $rows = Db::query(
            'SELECT `table_name` AS `name` FROM `information_schema`.`tables` '
            . 'WHERE `table_schema` = :schema AND `table_type` = :table_type '
            . 'AND `table_name` NOT LIKE :tmp_pattern AND `table_name` NOT LIKE :old_pattern',
            [
                'schema'      => $schema,
                'table_type'  => 'BASE TABLE',
                'tmp_pattern' => self::RESTORE_TEMP_PREFIX . '%',
                'old_pattern' => self::RESTORE_OLD_PREFIX . '%',
            ],
        );

        return array_values(array_map(static fn (array $row): string => (string) $row['name'], $rows));
    }

    /**
     * 供 `DbDumpWriter` 使用的备份/还原范围——`tableNames()` 去掉
     * `BACKUP_EXCLUDED_TABLES`（见该常量注释）。
     *
     * @return list<string>
     */
    public function backupableTableNames(): array
    {
        return array_values(array_diff($this->tableNames(), self::BACKUP_EXCLUDED_TABLES));
    }

    /**
     * `GET /admin/database/columns`：任意合法表的完整列信息（`SHOW COLUMNS`）。
     * 表名必须在 {@see tableNames()} 里（同 v10 `isValidTable()` 查 `SHOW TABLE STATUS`），否则 422。
     *
     * @return list<array{field: string, type: string, null: string, key: string, default: ?string, extra: string}>
     */
    public function columns(string $table): array
    {
        if (!in_array($table, $this->tableNames(), true)) {
            throw new ApiException(ErrorCode::ValidationFailed, (string) lang('database.table_not_in_db'));
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = Db::query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`');

        return array_map(static fn (array $row): array => [
            'field'   => (string) $row['Field'],
            'type'    => (string) $row['Type'],
            'null'    => (string) $row['Null'],
            'key'     => (string) $row['Key'],
            'default' => $row['Default'] === null ? null : (string) $row['Default'],
            'extra'   => (string) $row['Extra'],
        ], $rows);
    }

    private function currentSchema(): string
    {
        return (string) Config::get('database.connections.mysql.database');
    }
}
