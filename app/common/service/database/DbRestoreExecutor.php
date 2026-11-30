<?php

declare(strict_types=1);

namespace app\common\service\database;

use RuntimeException;
use think\facade\Db;

/**
 * `DbRestoreExecutorInterface` 的真实实现（阶段 12「后台管理全集」计划
 * 任务包 12D，独立审核 P1-1 返工）：按 `DbDumpWriter` 产出的 JSON Lines
 * 格式重建每张表并写回全部行。
 *
 * **P1-1 裁定：临时表名 + 多表 `RENAME TABLE` 原子换入**，不是"逐表
 * `DROP TABLE IF EXISTS` + `CREATE TABLE` + 灌数据"（独立审核第一轮的
 * 实现）。原实现的问题：MySQL DDL 逐条自动提交，不在事务范围内，进程被
 * SIGKILL/OOM 杀死时崩溃窗口是"每张表一次"——可能停在 `DROP` 之后
 * `CREATE` 之前（该表永久消失），也可能停在 `CREATE` 之后灌数据完成之前
 * （该表变成空表）；且正常路径下从 `DROP` 到重建完成这段时间，该表对外
 * 完全不可用。
 *
 * 新流程：
 * 1. 开始前先清理上一次可能遗留的 `__restore_tmp_*`/`__old_*` 表
 *    （`cleanupStaleTempTables()`）——这些残留只可能来自上一次执行体在
 *    本方法中途被杀死；不能假设内存状态，必须现查 `information_schema`。
 * 2. 每张表先建 `__restore_tmp_<table>`（`CREATE TABLE` 语句取自备份内容，
 *    只是把表名换成临时名）灌完全部数据，此时原表 `<table>` 完全不受
 *    影响，仍然可读写。
 * 3. 全部表的临时表都就绪后，用**一条**多表 `RENAME TABLE` 语句把
 *    `<table> -> __old_<table>`、`__restore_tmp_<table> -> <table>`
 *    一次性整体换入——MySQL 的多表 `RENAME TABLE` 是原子操作（要么全部
 *    生效要么全部不生效），崩溃窗口从"每张表一次"收窄成"这一条语句"；
 *    正常路径下原表只在这一瞬间切换，之前的 `CREATE`+`INSERT` 阶段完全
 *    不影响原表的可用性。
 * 4. 清理换出来的 `__old_<table>`。就算这一步没执行到（比如换入之后、
 *    清理之前进程被杀），下一次还原开始前的 `cleanupStaleTempTables()`
 *    会把它们扫出来删掉——`__old_*` 此时已经是废弃数据，不影响正确性。
 *
 * 本类执行的 SQL 表名来源与原实现一致：`DROP TABLE`/`CREATE TABLE` 的
 * 表名来自备份文件内容（本系统自己在备份时写入，不是还原请求携带的
 * 自由文本），临时表名是在这个基础上加固定前缀拼出来的，同样不是请求
 * 输入；标识符按标准反引号转义。行数据不拼 SQL：`Db::name($table)->
 * insert($data)` 走参数化查询构造器。
 *
 * 代价（写进 `docs/contracts/admin-database.md`「已知限制」）：还原期间
 * 磁盘占用翻倍（新旧数据同时存在，直到 `RENAME` 之后旧表被清理）。
 */
final class DbRestoreExecutor implements DbRestoreExecutorInterface
{
    /** MySQL 标识符长度上限。 */
    private const MAX_IDENTIFIER_LENGTH = 64;

    /** 单条 RENAME TABLE 语句的安全长度上限（防御性，见类文档）。 */
    private const MAX_RENAME_SQL_LENGTH = 1_000_000;

    public function restore(string $localPath): array
    {
        $this->cleanupStaleTempTables();

        $handle = fopen($localPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('无法读取还原文件：' . $localPath);
        }

        $tables           = [];
        $generatedColumns = [];
        $totalRows        = 0;

        try {
            while (($line = fgets($handle)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }

                /** @var array<string, mixed>|null $payload */
                $payload = json_decode($line, true);
                if (!is_array($payload) || !isset($payload['t'], $payload['table'])) {
                    throw new RuntimeException('备份内容格式不合法（无法解析的行）');
                }

                $table = (string) $payload['table'];

                if ($payload['t'] === 'schema') {
                    $ddl = $payload['ddl'] ?? null;
                    if (!is_string($ddl) || $ddl === '') {
                        throw new RuntimeException('备份内容格式不合法：表 ' . $table . ' 缺少建表语句');
                    }

                    $tmpTable = DatabaseTablesService::RESTORE_TEMP_PREFIX . $table;
                    $this->assertIdentifierLength($tmpTable, $table);

                    // 防御性：理论上 cleanupStaleTempTables() 已经清过一轮，
                    // 这里再兜底一次，避免同一张表在本次执行内出现两条
                    // schema 行（备份文件格式异常）导致 CREATE 报错。
                    $this->dropTableIfExists($tmpTable);
                    Db::execute($this->rewriteCreateTableName($ddl, $table, $tmpTable));

                    // MySQL 生成列只能由其表达式重算，备份整行中的值不能显式插入。
                    $generatedColumns[$table] = [];
                    foreach (Db::query('SHOW COLUMNS FROM ' . $this->quote($tmpTable)) as $column) {
                        if (preg_match('/(?:STORED|VIRTUAL) GENERATED/', (string) $column['Extra']) === 1) {
                            $generatedColumns[$table][] = (string) $column['Field'];
                        }
                    }
                    $tables[] = $table;

                    continue;
                }

                if ($payload['t'] === 'row') {
                    $data = $payload['data'] ?? null;
                    if (!is_array($data)) {
                        throw new RuntimeException('备份内容格式不合法：表 ' . $table . ' 存在无效行数据');
                    }

                    $b64Columns = is_array($payload['b64'] ?? null) ? $payload['b64'] : [];
                    foreach ($b64Columns as $column) {
                        if (array_key_exists($column, $data) && is_string($data[$column])) {
                            $decoded = base64_decode($data[$column], true);
                            if ($decoded === false) {
                                throw new RuntimeException('备份内容格式不合法：表 ' . $table . ' 列 ' . $column . ' base64 解码失败');
                            }
                            $data[$column] = $decoded;
                        }
                    }

                    foreach ($generatedColumns[$table] ?? [] as $column) {
                        unset($data[$column]);
                    }
                    Db::name(DatabaseTablesService::RESTORE_TEMP_PREFIX . $table)->insert($data);
                    $totalRows++;

                    continue;
                }

                throw new RuntimeException('备份内容格式不合法：未知行类型 ' . (string) $payload['t']);
            }
        } finally {
            fclose($handle);
        }

        $uniqueTables = array_values(array_unique($tables));
        $this->atomicSwap($uniqueTables);

        return ['tables' => count($uniqueTables), 'rows' => $totalRows];
    }

    /**
     * 全部临时表就绪后，一条多表 `RENAME TABLE` 原子换入，随后清理换出来
     * 的旧表。见类文档「新流程」步骤 3/4。
     *
     * @param list<string> $tables
     */
    private function atomicSwap(array $tables): void
    {
        if ($tables === []) {
            return;
        }

        $pairs = [];
        foreach ($tables as $table) {
            $old = DatabaseTablesService::RESTORE_OLD_PREFIX . $table;
            $this->assertIdentifierLength($old, $table);
            // 防御性：避免上一次遗留的同名 __old_ 表撞车（正常情况下
            // cleanupStaleTempTables() 已经清过，这里是最后一道保险）。
            $this->dropTableIfExists($old);

            $pairs[] = $this->quote($table) . ' TO ' . $this->quote($old);
            $pairs[] = $this->quote(DatabaseTablesService::RESTORE_TEMP_PREFIX . $table) . ' TO ' . $this->quote($table);
        }

        $sql = 'RENAME TABLE ' . implode(', ', $pairs);
        if (strlen($sql) > self::MAX_RENAME_SQL_LENGTH) {
            // 按当前表规模（约百余张）不会触发；真触发时不应该自行降级成
            // 别的方案（比如拆成多条 RENAME，会重新引入"多条语句非原子"
            // 的窗口），必须回报人工评估。
            throw new RuntimeException('RENAME TABLE 语句长度超出安全上限，涉及表数：' . count($tables) . '，需要人工评估分批策略');
        }

        Db::execute($sql);

        foreach ($tables as $table) {
            $this->dropTableIfExists(DatabaseTablesService::RESTORE_OLD_PREFIX . $table);
        }
    }

    /**
     * 开始还原前清理上一次可能遗留的 `__restore_tmp_*`/`__old_*` 表——
     * 这些表只可能来自上一次执行体在本方法中途被杀死，不能信任内存状态，
     * 必须现查 `information_schema`。查询是固定 SQL 模板 + 命名绑定参数，
     * 不拼接请求输入。
     */
    private function cleanupStaleTempTables(): void
    {
        $rows = Db::query(
            'SELECT `table_name` AS `name` FROM `information_schema`.`tables` '
            . 'WHERE `table_schema` = DATABASE() AND `table_type` = :table_type '
            . 'AND (`table_name` LIKE :tmp_pattern OR `table_name` LIKE :old_pattern)',
            ['table_type' => 'BASE TABLE', 'tmp_pattern' => DatabaseTablesService::RESTORE_TEMP_PREFIX . '%', 'old_pattern' => DatabaseTablesService::RESTORE_OLD_PREFIX . '%'],
        );

        foreach ($rows as $row) {
            $this->dropTableIfExists((string) $row['name']);
        }
    }

    private function dropTableIfExists(string $table): void
    {
        Db::execute('DROP TABLE IF EXISTS ' . $this->quote($table));
    }

    private function quote(string $identifier): string
    {
        return '`' . str_replace('`', '', $identifier) . '`';
    }

    /**
     * 备份内容里的 `CREATE TABLE` 语句把表名换成临时/旧表名——`SHOW CREATE
     * TABLE` 默认对表名加反引号（`sql_quote_show_create` 默认开启），
     * 只替换语句最前面这一处表名标识符，不触碰语句其余部分（列定义、
     * 索引名等）。
     */
    private function rewriteCreateTableName(string $ddl, string $originalName, string $newName): string
    {
        $prefix = 'CREATE TABLE ' . $this->quote($originalName);
        if (!str_starts_with($ddl, $prefix)) {
            throw new RuntimeException('备份内容格式不合法：表 ' . $originalName . ' 的建表语句首部与预期表名不一致');
        }

        return 'CREATE TABLE ' . $this->quote($newName) . substr($ddl, strlen($prefix));
    }

    private function assertIdentifierLength(string $identifier, string $originalTable): void
    {
        if (strlen($identifier) > self::MAX_IDENTIFIER_LENGTH) {
            throw new RuntimeException('表名加前缀后超过 MySQL 标识符长度上限（' . self::MAX_IDENTIFIER_LENGTH . ' 字符）：' . $originalTable);
        }
    }
}
