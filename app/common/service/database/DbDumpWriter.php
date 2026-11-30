<?php

declare(strict_types=1);

namespace app\common\service\database;

use RuntimeException;
use think\facade\Db;

/**
 * `DbDumpWriterInterface` 的真实实现（阶段 12「后台管理全集」计划任务包
 * 12D）：整库导出为 JSON Lines 文本文件，每行一个 JSON 对象，两种类型：
 *
 * - `{"t":"schema","table":"...","ddl":"CREATE TABLE ..."}`：表结构，
 *   `ddl` 取自 `SHOW CREATE TABLE`（表名已经过 `DatabaseTablesService`
 *   现查的白名单，不是请求输入）。
 * - `{"t":"row","table":"...","data":{...},"b64":["col",...]}`：一行数据，
 *   `b64` 列出本行里按 base64 编码存放的列名（用于非 UTF-8 安全的二进制
 *   列，避免 `json_encode` 因无效 UTF-8 直接失败或静默丢数据）。
 *
 * 备份范围是 `DatabaseTablesService::backupableTableNames()`（现查
 * `information_schema` 得到的本库实际表清单，排除 `db_backup_task`
 * 自身——见该方法文档：还原会用旧快照整表覆盖它，如果不排除，还原任务
 * 正在写入的这一行会被自己还原掉，导致状态机再也更新不了）。
 *
 * 选择 JSON Lines 而不是原始 SQL 文本：还原时不需要写一个"按分号切分多语句
 * SQL"的解析器（字符串/BLOB 内容本身可能含分号、引号，手写 SQL 语句切分
 * 容易出错）；行数据用 `Db::name($table)->insert()` 走参数化查询写回，
 * 不拼接 SQL 文本。
 *
 * **一致性取舍**：不开长事务做一致性快照（`START TRANSACTION WITH
 * CONSISTENT SNAPSHOT`），按主键无关的 `LIMIT/OFFSET` 分页读取——避免一个
 * 跨越全库的超长事务占用行锁与 undo 空间；代价是备份期间发生的并发写入
 * 可能导致极少数行的新旧状态混合（不是精确时间点快照）。这对后台"人工
 * 点一下备份"的使用场景是可接受的取舍，已写入
 * `docs/contracts/admin-database.md`。
 */
final class DbDumpWriter implements DbDumpWriterInterface
{
    private const CHUNK_SIZE = 500;

    public function __construct(private readonly DatabaseTablesService $tablesService)
    {
    }

    public function writeDump(string $localPath, ?array $tables = null): array
    {
        $backupable = $this->tablesService->backupableTableNames();
        $tables     = self::exportOrder($tables === null ? $backupable : array_intersect($backupable, $tables));

        $handle = fopen($localPath, 'wb');
        if ($handle === false) {
            throw new RuntimeException('无法创建备份临时文件：' . $localPath);
        }

        $totalRows = 0;

        try {
            foreach ($tables as $table) {
                $ddl = $this->showCreateTable($table);
                $this->writeLine($handle, ['t' => 'schema', 'table' => $table, 'ddl' => $ddl]);

                $offset = 0;
                while (true) {
                    $rows = Db::name($table)->limit($offset, self::CHUNK_SIZE)->select()->toArray();
                    if ($rows === []) {
                        break;
                    }

                    foreach ($rows as $row) {
                        [$data, $b64Columns] = $this->encodeRow($row);
                        $this->writeLine($handle, ['t' => 'row', 'table' => $table, 'data' => $data, 'b64' => $b64Columns]);
                        $totalRows++;
                    }

                    $offset += self::CHUNK_SIZE;
                    if (count($rows) < self::CHUNK_SIZE) {
                        break;
                    }
                }
            }
        } finally {
            fclose($handle);
        }

        return ['tables' => count($tables), 'rows' => $totalRows];
    }

    /**
     * 导出顺序：按表名排序，管理员类表（`admin`、`admin_*`、`*_admin*`）排最后（，照 v10 `Database::export()` 把 `_admin`
     * 表挪到最后——v10 只挪一张，这里全挪）。
     *
     * @param array<int, string> $tables
     *
     * @return list<string>
     */
    public static function exportOrder(array $tables): array
    {
        sort($tables);
        $isAdmin = static fn (string $table): bool => $table === 'admin' || str_starts_with($table, 'admin_') || str_contains($table, '_admin');

        return array_merge(
            array_filter($tables, static fn (string $table): bool => !$isAdmin($table)),
            array_filter($tables, $isAdmin),
        );
    }

    /**
     * @param resource             $handle
     * @param array<string, mixed> $payload
     */
    private function writeLine($handle, array $payload): void
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new RuntimeException('备份内容序列化失败（table=' . ($payload['table'] ?? '?') . '）：' . json_last_error_msg());
        }

        if (fwrite($handle, $encoded . "\n") === false) {
            throw new RuntimeException('写入备份临时文件失败');
        }
    }

    /**
     * 表名已经过白名单校验（来自 `information_schema` 现查结果），这里的
     * `SHOW CREATE TABLE` 是固定 SQL 模板，标识符按标准方式反引号转义。
     *
     * @return string
     */
    private function showCreateTable(string $table): string
    {
        $quoted = '`' . str_replace('`', '', $table) . '`';
        $rows   = Db::query('SHOW CREATE TABLE ' . $quoted);
        $ddl    = $rows[0]['Create Table'] ?? null;
        if (!is_string($ddl)) {
            throw new RuntimeException('无法读取表结构：' . $table);
        }

        return $ddl;
    }

    /**
     * 非合法 UTF-8 的字符串值改用 base64 存放，返回值与"哪些列被 base64
     * 编码"的列表。
     *
     * @param array<string, mixed> $row
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function encodeRow(array $row): array
    {
        $b64 = [];
        foreach ($row as $column => $value) {
            if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                $row[$column] = base64_encode($value);
                $b64[]        = $column;
            }
        }

        return [$row, $b64];
    }
}
