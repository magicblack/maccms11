<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：影片分类列表按热度（`hits` / `hits_month` / `hits_week`）或更新时间排序时，
 * 「本分类或它的一级分类」的 `type_id = ? OR type_id_1 = ?` 让优化器停在只以 `status` 为前缀
 * 的 `idx_hits*` 上，要扫 5.6 万～6.7 万行再逐行过滤分类（见 issue 正文的线上 EXPLAIN）。
 *
 * 这里补「分类 + 可见性 + 排序键 + id」的复合索引；`ORDER BY … DESC` 用反向扫描，不复制降序索引。
 * `idx_list` / `idx_type1` 同时补 `recycled_at` 与 `id`，让 `updated_at` 排序也完整走索引。
 *
 * 只改 `vod`；`art` / `manga` 同形索引另开任务。全部沿用 InnoDB 在线 DDL（`LOCK=NONE`），
 * 不锁长写。`up()` / `down()` 均按索引名与列序判断，可重复执行。
 */
final class AddTypeHitsIndexesToVod extends Migrator
{
    /**  新增：分类（子分类 / 父分类）+ 可见性 + 排序键 + id，全部升序。 */
    private const NEW_INDEXES = [
        'idx_type_hits'        => ['type_id', 'status', 'recycled_at', 'hits', 'id'],
        'idx_type_hits_month'  => ['type_id', 'status', 'recycled_at', 'hits_month', 'id'],
        'idx_type_hits_week'   => ['type_id', 'status', 'recycled_at', 'hits_week', 'id'],
        'idx_type1_hits'       => ['type_id_1', 'status', 'recycled_at', 'hits', 'id'],
        'idx_type1_hits_month' => ['type_id_1', 'status', 'recycled_at', 'hits_month', 'id'],
        'idx_type1_hits_week'  => ['type_id_1', 'status', 'recycled_at', 'hits_week', 'id'],
    ];

    /** 调整后的 `idx_list` / `idx_type1`。 */
    private const REBUILT_INDEXES = [
        'idx_list'  => ['type_id', 'status', 'recycled_at', 'updated_at', 'id'],
        'idx_type1' => ['type_id_1', 'status', 'recycled_at', 'updated_at', 'id'],
    ];

    /** `down()` 要把 `idx_list` / `idx_type1` 还原成的列序（`20260910000004_create_vod_tables.php`）。 */
    private const LEGACY_INDEXES = [
        'idx_list'  => ['type_id', 'status', 'updated_at'],
        'idx_type1' => ['type_id_1', 'status', 'updated_at'],
    ];

    public function up(): void
    {
        if (!$this->hasTable('vod')) {
            return;
        }

        // 先加新索引，再重建旧索引：重建期间列表仍能用到旧列序的前两列。
        foreach (self::NEW_INDEXES as $name => $columns) {
            $this->ensureIndex($name, $columns);
        }
        foreach (self::REBUILT_INDEXES as $name => $columns) {
            $this->ensureIndex($name, $columns);
        }
    }

    public function down(): void
    {
        if (!$this->hasTable('vod')) {
            return;
        }

        foreach (self::LEGACY_INDEXES as $name => $columns) {
            $this->ensureIndex($name, $columns);
        }
        foreach (array_keys(self::NEW_INDEXES) as $name) {
            if ($this->indexColumns($name) !== []) {
                $this->execute("ALTER TABLE `vod` DROP INDEX `{$name}`");
            }
        }
    }

    /**
     * 索引不存在则建；列序不同则先删再建；已经一致就不动（幂等）。
     *
     * @param list<string> $columns
     */
    private function ensureIndex(string $name, array $columns): void
    {
        $current = $this->indexColumns($name);
        if ($current === $columns) {
            return;
        }

        if ($current !== []) {
            $this->execute("ALTER TABLE `vod` DROP INDEX `{$name}`");
        }

        $list = implode(', ', array_map(static fn (string $column): string => "`{$column}`", $columns));
        $this->execute("ALTER TABLE `vod` ADD INDEX `{$name}` ({$list}), ALGORITHM=INPLACE, LOCK=NONE");
    }

    /**
     * 索引当前的列名（按 `SEQ_IN_INDEX` 排序）；索引不存在返回空数组。
     *
     * @return list<string>
     */
    private function indexColumns(string $name): array
    {
        // 索引名只来自本类的常量，直接内联；`fetchAll()` 不支持绑定参数（phinx 的 `AbstractMigration`）。
        $rows = $this->fetchAll(
            'SELECT COLUMN_NAME AS column_name, SEQ_IN_INDEX AS seq FROM information_schema.STATISTICS'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vod' AND INDEX_NAME = '{$name}'"
            . ' ORDER BY SEQ_IN_INDEX ASC'
        );

        $columns = [];
        foreach ($rows as $row) {
            $column = (string) ($row['column_name'] ?? $row['COLUMN_NAME'] ?? '');
            if ($column !== '') {
                $columns[(int) ($row['seq'] ?? $row['SEQ_IN_INDEX'] ?? 0)] = $column;
            }
        }
        ksort($columns);

        return array_values($columns);
    }
}
