<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：`stat_pv` / `stat_session` 的聚合索引从单列改成覆盖列，供
 * `stat:rollup` 的日汇总与后台运营报表的连表聚合免回表。
 *
 * 现状（改动前）：
 * - `stat_pv` 只有 `idx_created_at (created_at)`，日汇总按
 *   `created_at` 窗口筛完要回表取 `session_id`/`type_id` 才能分组；
 * - `stat_session` 只有 `idx_started_at (started_at)`，同理要回表取
 *   `duration_sec`/`is_bounce`。
 *
 * 改动后：
 * - `stat_pv.idx_created_at = (created_at, session_id, type_id)`
 * - `stat_session.idx_started_at = (started_at, duration_sec, is_bounce)`
 *
 * **为什么不新增索引名**：这两个索引名已被大量查询注释/契约文档引用，改名
 * 等于把「走哪个索引」写散。改名还会让 `EXPLAIN` 的 `key` 列在发布前后
 * 对不上，排障时容易误判。
 *
 * **：大表改成分批重建**。官网 2026-11-08 发布时这条迁移把
 * `stat_pv`（4290 万行，数据 6.8GB + 索引 5.5GB）整表扫一遍，26GB 的
 * `innodb_buffer_pool_size` 被顶满，mysqld anon-rss 冲到 31GB，在 30GB 的
 * host 上被内核 OOM 杀掉。分批重建让**单条语句触碰的行数有上界**：
 *
 * 1. 行数 ≤ `inlineMaxRows()`（默认 200 万）→ 仍是原来那条在线 `ALTER`，
 *    一条语句、原子、快；开发库/小站/测试库都走这条路。
 * 2. 行数超过阈值 → 影子表 `CREATE TABLE ... LIKE`，在**空表**上把旧索引
 *    换成目标索引，然后按主键 `id > ?` 每批 `chunkRows()`（默认 2 万）行
 *    `INSERT ... SELECT ... ORDER BY id LIMIT n`，每批独立语句，**没有任何
 *    一条语句扫全表**；最后短暂 `LOCK TABLES` 补增量、校验行数，
 *    `RENAME TABLE` 换表并删旧表。自增计数器不用单独对齐：按显式 id 批量
 *    `INSERT ... SELECT`，InnoDB 会把计数器顶到 `max(id)+1`。
 *
 * 批大小与阈值可用 `STAT_INDEX_INLINE_MAX_ROWS`、`STAT_INDEX_CHUNK_ROWS`
 * 覆盖（只给测试与极端场景用；非法值按默认处理）。
 *
 * **增量怎么补齐**：`stat_pv` 是追加型（`StatPvFlusher::insertAll()`，只
 * `INSERT`），`id` 单调递增，补 `id > 已拷贝最大 id` 的尾行即完整。
 * `stat_session` 会被 `INSERT ... ON DUPLICATE KEY UPDATE ended_at =
 * GREATEST(...)` 前移 `ended_at`（`StatSessionFlusher`），已拷贝过的行可能
 * 变旧，因此冻结时再按 `ended_at >= 拷贝开始时刻 - 10 分钟` 重刷一遍
 * （10 分钟覆盖缓冲刷写延迟；`ended_at` 只会前移不会回退）。
 *
 * **安全**：换表前两侧行数校验，影子表少于原表即抛异常、删影子表，原表
 * 分毫未动。影子表名固定（`<表>_coveridx`），上次中断留下的残留下次执行
 * 先删掉；已换表成功但没删干净旧表时，下一轮按「已是目标列集合」空操作并
 * 顺手清理 `<表>_coveridx_old`。
 *
 * **先加新索引再删旧索引**：小表路径里同名索引无法共存，因此
 * `DROP INDEX` 与 `ADD INDEX` 放在**同一条** `ALTER TABLE` 里（`$table->update()`
 * 把该表上累积的变更合并成一条语句）。单条 DDL 对其它会话原子，执行期间
 * 不存在「索引全没了、回退到全表扫描」的窗口。
 *
 * **可逆**：`down()` 还原成改动前的单列索引，走同一套流程（大表同样是
 * 分批重建）。
 *
 * **幂等**：`up()`/`down()` 先读 `information_schema.statistics` 判当前
 * 索引的列集合，已是目标形状直接返回；重复执行不报错、不重复建索引。
 * 索引不存在（表刚建/已被手工删）时也按「需要建」处理。
 */
final class AddCoveringIndexesToStatPvSession extends Migrator
{
    /**
     * 表 => [索引名, 目标列, 回滚列, 增量列]。
     *
     * `delta_column`：拷贝期间可能被更新的时间列，冻结时按它重刷已拷贝的
     * 行；追加型表没有可更新的列，填 `null`（只补尾行）。
     *
     * @var array<string, array{index: string, up: array<int, string>, down: array<int, string>, delta_column: string|null}>
     */
    private const TARGETS = [
        'stat_pv' => [
            'index'        => 'idx_created_at',
            'up'           => ['created_at', 'session_id', 'type_id'],
            'down'         => ['created_at'],
            'delta_column' => null,
        ],
        'stat_session' => [
            'index'        => 'idx_started_at',
            'up'           => ['started_at', 'duration_sec', 'is_bounce'],
            'down'         => ['started_at'],
            'delta_column' => 'ended_at',
        ],
    ];

    /** 行数不超过它就走单条在线 ALTER。 */
    private const DEFAULT_INLINE_MAX_ROWS = 2_000_000;

    /** 分批重建时每批拷贝的行数。 */
    private const DEFAULT_CHUNK_ROWS = 20_000;

    /** 影子表 / 旧表后缀，最终表名形如 `stat_pv_coveridx`。 */
    private const SHADOW_SUFFIX = '_coveridx';
    private const OLD_SUFFIX    = '_coveridx_old';

    /** 冻结时重刷 `ended_at` 的回看秒数，覆盖缓冲刷写延迟。 */
    private const DELTA_LOOKBACK_SECONDS = 600;

    /** 上一轮 `copyAllRows()` 实际发出的批数（用例断言「真的分批」）。 */
    private int $batches = 0;

    public function up(): void
    {
        $this->apply('up');
    }

    public function down(): void
    {
        $this->apply('down');
    }

    private function apply(string $direction): void
    {
        foreach (self::TARGETS as $table => $target) {
            $table = $this->ident($table);
            if (!$this->hasTable($table)) {
                continue;
            }

            $current = $this->indexColumns($table)[$target['index']] ?? [];
            /** @var array<int, string> $wanted */
            $wanted = $target[$direction];

            if ($current === $wanted) {
                // 已是目标形状（预览站、重复执行、上次换表后没删干净旧表）。
                $this->dropTableIfExists($table . self::OLD_SUFFIX);
                continue;
            }

            if ($this->rowCount($table) <= $this->inlineMaxRows()) {
                $this->alterInPlace($table, $target['index'], $current, $wanted);
                continue;
            }

            $this->rebuildInChunks($table, $target['index'], $current, $wanted, $target['delta_column']);
        }
    }

    /**
     * 小表：一条在线 ALTER 同时删旧索引、建目标索引（原子，无「索引全没了」窗口）。
     *
     * @param array<int, string> $current
     * @param array<int, string> $wanted
     */
    private function alterInPlace(string $table, string $index, array $current, array $wanted): void
    {
        $target = $this->table($table);
        if ($current !== []) {
            $target->removeIndexByName($this->ident($index));
        }
        $target->addIndex($wanted, ['name' => $this->ident($index)]);
        $target->update();
    }

    /**
     * 大表：影子表 + 按主键分批拷贝 + 冻结补增量 + 换表。
     *
     * @param array<int, string> $current
     * @param array<int, string> $wanted
     */
    private function rebuildInChunks(
        string $table,
        string $index,
        array $current,
        array $wanted,
        ?string $deltaColumn,
    ): void {
        $startedAt = microtime(true);

        $this->writeLine(sprintf(
            '  = %s：%d 行，分批重建（每批 %d 行）',
            $table,
            $this->rowCount($table),
            $this->chunkRows(),
        ));

        $copyStartedAt = date('Y-m-d H:i:s');
        $shadow        = $this->prepareShadowTable($table, $index, $current, $wanted);
        $copied        = $this->copyAllRows($table, $shadow);

        $this->freezeAndSwap($table, $shadow, $deltaColumn, $copyStartedAt);

        $this->writeLine(sprintf('    %s：换表完成，共 %d 行，%.1fs', $table, $copied, microtime(true) - $startedAt));
    }

    /**
     * 建影子表：`CREATE TABLE ... LIKE`（结构与索引照抄），在**空表**上把旧
     * 索引换成目标索引——空表加索引是瞬时的，不碰数据页。
     *
     * 公开给用例驱动分步流程（`tests/Feature/Migration/StatCoveringIndexesBatchedIssue1863Test.php`），
     * 正式路径只经 `up()` / `down()`。
     *
     * @param array<int, string> $current
     * @param array<int, string> $wanted
     *
     * @return string 影子表名
     */
    public function prepareShadowTable(string $table, string $index, array $current, array $wanted): string
    {
        $shadow = $this->ident($table) . self::SHADOW_SUFFIX;

        // 上次中断的残留：影子表是这一轮要重建的，旧表是上一轮换完没删的。
        $this->dropTableIfExists($shadow);
        $this->dropTableIfExists($this->ident($table) . self::OLD_SUFFIX);

        $this->execute('CREATE TABLE `' . $shadow . '` LIKE `' . $this->ident($table) . '`');
        $ddl = 'ALTER TABLE `' . $shadow . '`';
        if ($current !== []) {
            $ddl .= ' DROP INDEX `' . $this->ident($index) . '`,';
        }
        $ddl .= ' ADD INDEX `' . $this->ident($index) . '` (' . $this->columnList($wanted) . ')';
        $this->execute($ddl);

        return $shadow;
    }

    /**
     * 分批拷贝全部行，每批一条 `INSERT ... SELECT ... WHERE id > ? ORDER BY id LIMIT n`
     * ——没有任何一条语句扫全表，单条语句的工作集 = 一批 2 万行。
     *
     * @return int 拷贝的行数
     */
    public function copyAllRows(string $table, string $shadow): int
    {
        $columns       = $this->insertableColumns($table);
        $startedAt     = microtime(true);
        $lastLogAt     = $startedAt;
        $this->batches = 0;

        $lastId = 0;
        $copied = 0;
        while (true) {
            $batch  = $this->copyBatch($table, $shadow, $columns, $lastId);
            $lastId = $batch['last_id'];
            if ($batch['copied'] === 0) {
                break;
            }
            $copied += $batch['copied'];
            // 大批量时每批一行会把窗口日志刷成几千行，按「距上次打印 5 秒」节流。
            if (microtime(true) - $lastLogAt >= 5.0) {
                $lastLogAt = microtime(true);
                $this->writeLine(sprintf(
                    '    %s：已拷贝 %d 行（id ≤ %d，%.1fs）',
                    $table,
                    $copied,
                    $lastId,
                    $lastLogAt - $startedAt,
                ));
            }
        }

        return $copied;
    }

    /**
     * 拷贝一批 `id > $afterId` 的行，返回本批行数与最大 id。
     *
     * @param array<int, string> $columns
     *
     * @return array{copied: int, last_id: int}
     */
    private function copyBatch(string $source, string $target, array $columns, int $afterId): array
    {
        $list     = $this->columnList($columns);
        $affected = $this->execute(
            'INSERT INTO `' . $target . '` (' . $list . ')'
            . ' SELECT ' . $list . ' FROM `' . $this->ident($source) . '`'
            . ' WHERE `id` > ? ORDER BY `id` ASC LIMIT ' . $this->chunkRows(),
            [$afterId],
        );
        if ($affected <= 0) {
            return ['copied' => 0, 'last_id' => $afterId];
        }
        $this->batches++;

        return ['copied' => $affected, 'last_id' => $this->maxId($target)];
    }

    /**
     * 冻结写入 → 补增量 → 校验行数 → 换表删旧表。
     *
     * 锁只覆盖「补尾行 + 重刷 + 校验 + 换名」这一小段；分批拷贝期间站点
     * 正常读写。校验不通过（影子表行数少于原表）时删影子表、抛异常，
     * 原表分毫未动。
     */
    public function freezeAndSwap(string $table, string $shadow, ?string $deltaColumn, string $copyStartedAt): void
    {
        $table   = $this->ident($table);
        $shadow  = $this->ident($shadow);
        $old     = $table . self::OLD_SUFFIX;
        $columns = $this->insertableColumns($table);
        $lastId  = $this->maxId($shadow);
        $locked  = false;

        try {
            $this->execute('LOCK TABLES `' . $table . '` WRITE, `' . $shadow . '` WRITE');
            $locked = true;

            // 尾行：拷贝期间新插入的行（主键递增，追加型表的全部增量）。
            while (true) {
                $batch  = $this->copyBatch($table, $shadow, $columns, $lastId);
                $lastId = $batch['last_id'];
                if ($batch['copied'] === 0) {
                    break;
                }
            }

            // 已拷贝但被更新过的行：按增量时间列重刷（REPLACE = 删后插，影子表无外键引用）。
            if ($deltaColumn !== null) {
                $list  = $this->columnList($columns);
                $since = date(
                    'Y-m-d H:i:s',
                    (int) strtotime($copyStartedAt) - self::DELTA_LOOKBACK_SECONDS,
                );
                $this->execute(
                    'REPLACE INTO `' . $shadow . '` (' . $list . ')'
                    . ' SELECT ' . $list . ' FROM `' . $table . '`'
                    . ' WHERE `' . $this->ident($deltaColumn) . '` >= ?',
                    [$since],
                );
            }

            $sourceCount = $this->rowCount($table);
            $shadowCount = $this->rowCount($shadow);
            if ($shadowCount < $sourceCount) {
                throw new RuntimeException(sprintf(
                    '分批重建校验失败：%s 影子表 %d 行 < 原表 %d 行，已放弃换表（原表未改动）',
                    $table,
                    $shadowCount,
                    $sourceCount,
                ));
            }

            $this->execute('RENAME TABLE `' . $table . '` TO `' . $old . '`, `' . $shadow . '` TO `' . $table . '`');
            $this->execute('DROP TABLE `' . $old . '`');
        } catch (Throwable $e) {
            $this->dropTableIfExists($shadow);
            throw $e;
        } finally {
            if ($locked) {
                try {
                    $this->execute('UNLOCK TABLES');
                } catch (Throwable) {
                    // 换表后连接上的锁名已变，UNLOCK 失败不影响结果。
                }
            }
        }
    }

    /**
     * 当前库中某张表每个索引的列（按 `seq_in_index` 升序）。
     *
     * 不用 phinx 的 `getIndexes()`：它返回的是迁移 DSL 对象，判断「列的集合」
     * 要再拆一层；直接读 `information_schema` 拿到的是库里的真实形状，
     * 幂等判断与排障看到的是同一份事实。
     *
     * @return array<string, array<int, string>>
     */
    private function indexColumns(string $table): array
    {
        $rows = $this->selectRows(
            'SELECT INDEX_NAME AS index_name, COLUMN_NAME AS column_name'
            . ' FROM information_schema.STATISTICS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            . ' ORDER BY INDEX_NAME ASC, SEQ_IN_INDEX ASC',
            [$table],
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['index_name']][] = (string) $row['column_name'];
        }

        return $map;
    }

    /**
     * 可以写进 `INSERT ... SELECT` 的列（排除生成列）。
     *
     * @return array<int, string>
     */
    private function insertableColumns(string $table): array
    {
        $rows = $this->selectRows(
            'SELECT COLUMN_NAME AS column_name, EXTRA AS extra'
            . ' FROM information_schema.COLUMNS'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            . ' ORDER BY ORDINAL_POSITION ASC',
            [$table],
        );

        $columns = [];
        foreach ($rows as $row) {
            if (stripos((string) $row['extra'], 'GENERATED') !== false) {
                continue;
            }
            $columns[] = $this->ident((string) $row['column_name']);
        }

        if ($columns === []) {
            throw new RuntimeException('分批重建找不到可拷贝的列：' . $table);
        }

        return $columns;
    }

    /** 上一次 `copyAllRows()` 实际发出的批数（空批次不算）。 */
    public function batchCount(): int
    {
        return $this->batches;
    }

    private function rowCount(string $table): int
    {
        $row = $this->selectRow('SELECT COUNT(*) AS total FROM `' . $this->ident($table) . '`');

        return (int) ($row['total'] ?? 0);
    }

    private function maxId(string $table): int
    {
        $row = $this->selectRow('SELECT MAX(`id`) AS max_id FROM `' . $this->ident($table) . '`');

        return (int) ($row['max_id'] ?? 0);
    }

    /**
     * 读多行。全程走 phinx 适配器那条连接——`LOCK TABLES` 之后同一会话里的
     * 读才不会被自己的写锁挡住（`Db::connect()` 是另一条连接）。
     *
     * @param array<int, mixed> $params
     *
     * @return array<int, array<string, mixed>>
     */
    private function selectRows(string $sql, array $params = []): array
    {
        $stmt = $this->query($sql, $params);
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @param array<int, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function selectRow(string $sql, array $params = []): array
    {
        return $this->selectRows($sql, $params)[0] ?? [];
    }

    /**
     * 标识符白名单：表名/列名只允许字母、数字、下划线，避免把
     * `information_schema` 读到的字符串直接拼进 DDL。
     */
    private function ident(string $name): string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
            throw new RuntimeException('非法标识符：' . $name);
        }

        return $name;
    }

    /**
     * @param array<int, string> $columns
     */
    private function columnList(array $columns): string
    {
        return implode(', ', array_map(fn (string $column): string => '`' . $this->ident($column) . '`', $columns));
    }

    private function inlineMaxRows(): int
    {
        return $this->envInt('STAT_INDEX_INLINE_MAX_ROWS', self::DEFAULT_INLINE_MAX_ROWS, 0);
    }

    private function chunkRows(): int
    {
        return $this->envInt('STAT_INDEX_CHUNK_ROWS', self::DEFAULT_CHUNK_ROWS, 1);
    }

    private function envInt(string $name, int $default, int $min): int
    {
        $raw = getenv($name);
        if ($raw === false || preg_match('/^[0-9]{1,9}$/', $raw) !== 1) {
            return $default;
        }
        $value = (int) $raw;

        return $value < $min ? $default : $value;
    }

    private function dropTableIfExists(string $table): void
    {
        $this->execute('DROP TABLE IF EXISTS `' . $this->ident($table) . '`');
    }

    private function writeLine(string $message): void
    {
        $this->getOutput()?->writeln($message);
    }
}
