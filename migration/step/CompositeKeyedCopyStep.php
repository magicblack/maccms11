<?php

declare(strict_types=1);

namespace migration\step;

use migration\ChunkConfigurable;
use migration\ProgressReporting;
use migration\Report;
use migration\ReportsProgress;
use migration\Step;
use migration\support\ChunkedTargetGuard;
use migration\support\Ledger;
use migration\support\RowHash;
use think\db\BaseQuery;
use think\facade\Db;

/**
 * 「N 列复合主键、源表一行 → 目标表一行」的分块迁移骨架（：`analytics_day_overview` 1 列、`analytics_content_day` 与
 * `analytics_retention_cohort` 3 列）。即 {@see PairKeyedCopyStep} 推广到任意列数：同一套覆盖保护（`ChunkedTargetGuard` 的 5 类判定），
 * 账本业务键是各列值用 `:` 连接（`rkey` 宽 64），源表与目标表都按键集翻页（`a > x OR (a = x AND b > y) OR …`）。
 * 键值按字符串比较，所以键列只放整数、`Y-m-d` 日期或短串；只有**最后一列**可以含 `:`（拆键时余下部分都归最后一列）。
 *
 * `transform()` 返回 `null` 表示该源行不迁（不进账本，子类负责记报告）；判断「源库是否还在」时也按 `transform()` 是否会迁它来算。
 * {@see self::targetScope()} 限定目标表里归本步骤管的行（同表另有 v11 自己写的行时用），覆盖保护只看范围内的行。
 */
abstract class CompositeKeyedCopyStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 1000;
    private int $chunkSize      = self::DEFAULT_CHUNK;

    /** v10 源表名（不含前缀）。 */
    abstract protected function sourceTable(): string;

    /** @return non-empty-list<string> v10 源表键列（顺序即翻页顺序） */
    abstract protected function sourceKeyColumns(): array;

    /** v11 目标表名。 */
    abstract protected function targetTable(): string;

    /** @return non-empty-list<string> v11 目标表键列，与源键列一一对应 */
    abstract protected function targetKeyColumns(): array;

    /**
     * 源行 → 目标行属性（含键列）；返回 null 表示不迁移该行。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, int|string|null>|null
     */
    abstract protected function transform(array $row, Report $report): ?array;

    /**
     * 目标行（写入前的属性或从目标表读回的行）→ 参与哈希的列，按列类型归一。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, int|string|null>
     */
    abstract protected function normalize(array $row): array;

    /** 限定目标表里归本步骤管的行。默认整张表。 */
    protected function targetScope(BaseQuery $query): void
    {
    }

    /** `precheck()`/`run()` 逐行处理完后各调用一次（按步骤汇总的报告条目在这里写）。默认无。 */
    protected function finish(Report $report): void
    {
    }

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(1, min(2000, $chunkSize));
    }

    public function precheck(Report $report): void
    {
        $this->guard($report);

        $cursor = null;
        while (($rows = $this->sourcePageAfter($cursor)) !== []) {
            foreach ($rows as $row) {
                $this->transform($row, $report);
            }
            $cursor = self::cursorOf($rows[array_key_last($rows)], $this->sourceKeyColumns());
        }
        $this->finish($report);
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report)) {
            return;
        }

        $ledger = new Ledger();
        $cursor = null;
        while (true) {
            $rows = $this->sourcePageAfter($cursor);
            if ($rows === []) {
                break;
            }
            $this->tickProgress(count($rows));
            $items = [];
            foreach ($rows as $row) {
                $attributes = $this->transform($row, $report);
                if ($attributes !== null) {
                    $items[] = $this->normalize($attributes);
                }
            }
            Db::transaction(function () use ($items, $ledger): void {
                $hashes = [];
                foreach ($items as $attributes) {
                    /** @var \think\db\Query $query */
                    $query = Db::name($this->targetTable());
                    $query->duplicate(array_values(array_diff(array_keys($attributes), $this->targetKeyColumns())))->insert($attributes);
                    $hashes[$this->targetKey($attributes)] = RowHash::compute($attributes);
                }
                $ledger->tablePutRows($this->name(), $hashes);
            });
            $cursor = self::cursorOf($rows[array_key_last($rows)], $this->sourceKeyColumns());
        }
        $this->finish($report);
    }

    /** @param array<string, mixed> $row */
    private function targetKey(array $row): string
    {
        return implode(':', array_map(static fn (string $c): string => (string) $row[$c], $this->targetKeyColumns()));
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $columns
     *
     * @return list<string>
     */
    private static function cursorOf(array $row, array $columns): array
    {
        return array_map(static fn (string $c): string => (string) $row[$c], $columns);
    }

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $sourceTable = 'mac_' . $this->sourceTable();
        $ledgerEmpty = $ledger->tableIsEmpty($this->name());
        /** @var \think\db\Query $scoped */
        $scoped = Db::name($this->targetTable());
        $this->targetScope($scoped);
        if (!ChunkedTargetGuard::checkEmptyLedgerButNonEmptyTarget($report, $this->name(), $sourceTable, $scoped->count() > 0, $ledgerEmpty)) {
            return false;
        }
        if ($ledgerEmpty) {
            return true;
        }

        $columns = $this->targetKeyColumns();
        $ok      = true;
        $cursor  = null;
        while (true) {
            /** @var \think\db\Query $query */
            $query = Db::name($this->targetTable());
            $this->targetScope($query);
            $page = self::after($query, $columns, $cursor)->order(array_fill_keys($columns, 'asc'))->limit($this->chunkSize)->select()->toArray();
            if ($page === []) {
                break;
            }
            $keys      = array_values(array_map(fn (array $row): string => $this->targetKey($row), $page));
            $guardPage = array_map(fn (array $row): array => ['key' => $this->targetKey($row), 'id' => $this->targetKey($row), 'attributes' => $this->normalize($row)], $page);
            $ok        = ChunkedTargetGuard::checkTargetPage($report, $this->name(), $sourceTable, $guardPage, $ledger->tableGetHashes($this->name(), $keys), $this->sourceKeys($keys)) && $ok;
            $cursor    = self::cursorOf($page[array_key_last($page)], $columns);
        }

        $afterKey = '';
        while (true) {
            $page = $ledger->tablePageAfter($this->name(), $afterKey, $this->chunkSize);
            if ($page === []) {
                break;
            }
            $keys = array_map('strval', array_column($page, 'rkey'));
            /** @var \think\db\Query $query */
            $query = Db::name($this->targetTable());
            $this->targetScope($query);
            $targetExists = [];
            foreach ($this->rowsForKeys($query, $columns, $keys) as $row) {
                $targetExists[$this->targetKey($row)] = true;
            }
            $ledgerPage = array_map(static fn (string $key): array => ['key' => $key, 'id' => $key], $keys);
            $ok         = ChunkedTargetGuard::checkLedgerPage($report, $this->name(), $sourceTable, $ledgerPage, $this->sourceKeys($keys), $targetExists) && $ok;
            $afterKey   = $keys[count($keys) - 1];
        }

        return $ok;
    }

    /**
     * @param list<string> $keys
     *
     * @return array<string, bool> 源库仍存在、且 `transform()` 会迁移的键
     */
    private function sourceKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query  = $connection->newQuery();
        $out    = [];
        $silent = new Report();
        foreach ($this->rowsForKeys($query->name($this->sourceTable()), $this->sourceKeyColumns(), $keys) as $row) {
            $attributes = $this->transform($row, $silent);
            if ($attributes !== null) {
                $out[$this->targetKey($attributes)] = true;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $columns
     * @param list<string> $keys    各列值用 `:` 连接
     *
     * @return array<int, array<string, mixed>>
     */
    private function rowsForKeys(BaseQuery $query, array $columns, array $keys): array
    {
        $count = count($columns);
        $query->where(static function (BaseQuery $where) use ($keys, $columns, $count): void {
            foreach ($keys as $key) {
                $values = explode(':', $key, $count);
                $where->whereOr(static function (BaseQuery $one) use ($columns, $values): void {
                    foreach ($columns as $i => $column) {
                        $one->where($column, $values[$i] ?? '');
                    }
                });
            }
        });

        return $query->select()->toArray();
    }

    /**
     * 键集翻页条件：`(c0 > v0) OR (c0 = v0 AND c1 > v1) OR …`。
     *
     * @param list<string>      $columns
     * @param list<string>|null $cursor  null = 第一页，不加条件
     */
    private static function after(BaseQuery $query, array $columns, ?array $cursor): BaseQuery
    {
        if ($cursor === null) {
            return $query;
        }

        return $query->where(static function (BaseQuery $where) use ($columns, $cursor): void {
            foreach ($columns as $i => $column) {
                $where->whereOr(static function (BaseQuery $branch) use ($columns, $cursor, $i, $column): void {
                    for ($j = 0; $j < $i; $j++) {
                        $branch->where($columns[$j], $cursor[$j]);
                    }
                    $branch->where($column, '>', $cursor[$i]);
                });
            }
        });
    }

    /**
     * @param list<string>|null $cursor
     *
     * @return array<int, array<string, mixed>>
     */
    private function sourcePageAfter(?array $cursor): array
    {
        $columns = $this->sourceKeyColumns();
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return self::after($query->name($this->sourceTable()), $columns, $cursor)->order(array_fill_keys($columns, 'asc'))->limit($this->chunkSize)->select()->toArray();
    }
}
