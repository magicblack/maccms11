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
use think\facade\Db;

/**
 * 「两列复合主键、源表一行 → 目标表一行」的分块迁移骨架（ 第 3b 批：`user_follow`、`notify_read`；第 4 批：`sign_log`
 * 的第二列是日期、`sign_milestone_log`）。键值按字符串处理（整数列与 `Y-m-d` 日期列的字符串序与 MySQL 排序一致）。
 *
 * 与 {@see IdKeyedCopyStep} 同一套覆盖保护（`ChunkedTargetGuard` 的 5 类判定），区别只在主键形态：账本业务键是 `"a:b"`，
 * 源表与目标表都按 `(a, b)` 键集翻页（`a > x OR (a = x AND b > y)`）。`transform()` 返回 `null` 表示该源行不迁移（不进账本，
 * 子类负责记报告）；判断「源库是否还在」时也按 `transform()` 是否会迁它来算（{@see self::sourceKeys()}），否则被跳过的行会让
 * 覆盖保护误判。写入与哈希用同一份 `normalize()` 结果，从目标表读回时同样先过 `normalize()`。
 */
abstract class PairKeyedCopyStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 1000;
    private int $chunkSize      = self::DEFAULT_CHUNK;

    /** v10 源表名（不含前缀）。 */
    abstract protected function sourceTable(): string;

    /** @return array{0: string, 1: string} v10 源表复合主键两列，如 `['user_id', 'follow_uid']` */
    abstract protected function sourceKeyColumns(): array;

    /** v11 目标表名。 */
    abstract protected function targetTable(): string;

    /** @return array{0: string, 1: string} v11 目标表复合主键两列 */
    abstract protected function targetKeyColumns(): array;

    /**
     * 源行 → 目标行属性（含两列主键）；返回 null 表示不迁移该行。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, int|string|null>|null
     */
    abstract protected function transform(array $row, Report $report): ?array;

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, int|string|null>
     */
    abstract protected function normalize(array $row): array;

    /**
     * 全部分块写完后调用一次（如 `user_follow` 回填会员关注/粉丝计数）。只在覆盖保护通过、确实执行了写入的运行里调用。默认无。
     */
    protected function afterRun(Report $report): void
    {
    }

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(1, min(2000, $chunkSize));
    }

    public function precheck(Report $report): void
    {
        $this->guard($report);

        // ：与 run() 同一个逐行 transform()，只是不写库。
        $cursor = null;
        while (($rows = $this->sourcePageAfter($cursor)) !== []) {
            foreach ($rows as $row) {
                $this->transform($row, $report);
            }
            [$a, $b] = $this->sourceKeyColumns();
            $last    = $rows[array_key_last($rows)];
            $cursor  = [(string) $last[$a], (string) $last[$b]];
        }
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
            [$a, $b] = $this->sourceKeyColumns();
            $last    = $rows[array_key_last($rows)];
            $cursor  = [(string) $last[$a], (string) $last[$b]];
        }

        $this->afterRun($report);
    }

    /** @param array<string, mixed> $row */
    private function targetKey(array $row): string
    {
        [$a, $b] = $this->targetKeyColumns();

        return (string) $row[$a] . ':' . (string) $row[$b];
    }

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $sourceTable = 'mac_' . $this->sourceTable();
        $ledgerEmpty = $ledger->tableIsEmpty($this->name());
        if (!ChunkedTargetGuard::checkEmptyLedgerButNonEmptyTarget($report, $this->name(), $sourceTable, Db::name($this->targetTable())->count() > 0, $ledgerEmpty)) {
            return false;
        }
        if ($ledgerEmpty) {
            return true;
        }

        [$ta, $tb] = $this->targetKeyColumns();
        $ok        = true;
        $cursor    = null;
        while (true) {
            /** @var \think\db\Query $query */
            $query = Db::name($this->targetTable());
            $page  = $this->afterPair($query, $ta, $tb, $cursor)->order([$ta => 'asc', $tb => 'asc'])->limit($this->chunkSize)->select()->toArray();
            if ($page === []) {
                break;
            }
            $keys      = array_values(array_map(fn (array $row): string => $this->targetKey($row), $page));
            $guardPage = array_map(fn (array $row): array => ['key' => $this->targetKey($row), 'id' => $this->targetKey($row), 'attributes' => $this->normalize($row)], $page);
            $ok        = ChunkedTargetGuard::checkTargetPage($report, $this->name(), $sourceTable, $guardPage, $ledger->tableGetHashes($this->name(), $keys), $this->sourceKeys($keys)) && $ok;
            $last      = $page[array_key_last($page)];
            $cursor    = [(string) $last[$ta], (string) $last[$tb]];
        }

        $afterKey = '';
        while (true) {
            $page = $ledger->tablePageAfter($this->name(), $afterKey, $this->chunkSize);
            if ($page === []) {
                break;
            }
            $keys         = array_map('strval', array_column($page, 'rkey'));
            $targetExists = [];
            foreach ($this->rowsForKeys(Db::name($this->targetTable()), $ta, $tb, $keys) as $row) {
                $targetExists[$this->targetKey($row)] = true;
            }
            $ledgerPage = array_map(static fn (string $key): array => ['key' => $key, 'id' => $key], $keys);
            $ok         = ChunkedTargetGuard::checkLedgerPage($report, $this->name(), $sourceTable, $ledgerPage, $this->sourceKeys($keys), $targetExists) && $ok;
            $afterKey   = $keys[count($keys) - 1];
        }

        return $ok;
    }

    /**
     * @param list<string> $keys `"a:b"`
     *
     * @return array<string, bool> 源库仍存在、且 `transform()` 会迁移的键
     */
    private function sourceKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        [$sa, $sb] = $this->sourceKeyColumns();
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query  = $connection->newQuery();
        $out    = [];
        $silent = new Report();
        foreach ($this->rowsForKeys($query->name($this->sourceTable()), $sa, $sb, $keys) as $row) {
            $attributes = $this->transform($row, $silent);
            if ($attributes !== null) {
                $out[$this->targetKey($attributes)] = true;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $keys `"a:b"`
     *
     * @return array<int, array<string, mixed>>
     */
    private function rowsForKeys(\think\db\BaseQuery $query, string $a, string $b, array $keys): array
    {
        $byFirst = [];
        foreach ($keys as $key) {
            [$x, $y]       = explode(':', $key, 2);
            $byFirst[$x][] = $y;
        }
        $query->where(function (\think\db\BaseQuery $where) use ($byFirst, $a, $b): void {
            foreach ($byFirst as $x => $ys) {
                $where->whereOr(static function (\think\db\BaseQuery $pair) use ($a, $b, $x, $ys): void {
                    $pair->where($a, $x)->whereIn($b, $ys);
                });
            }
        });

        return $query->select()->toArray();
    }

    /** @param array{0: string, 1: string}|null $cursor null = 第一页，不加条件 */
    private function afterPair(\think\db\BaseQuery $query, string $a, string $b, ?array $cursor): \think\db\BaseQuery
    {
        if ($cursor === null) {
            return $query;
        }
        [$x, $y] = $cursor;

        return $query->where(static function (\think\db\BaseQuery $where) use ($a, $b, $x, $y): void {
            $where->where($a, '>', $x)->whereOr(static function (\think\db\BaseQuery $same) use ($a, $b, $x, $y): void {
                $same->where($a, $x)->where($b, '>', $y);
            });
        });
    }

    /**
     * @param array{0: string, 1: string}|null $cursor
     *
     * @return array<int, array<string, mixed>>
     */
    private function sourcePageAfter(?array $cursor): array
    {
        [$a, $b] = $this->sourceKeyColumns();
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $this->afterPair($query->name($this->sourceTable()), $a, $b, $cursor)->order([$a => 'asc', $b => 'asc'])->limit($this->chunkSize)->select()->toArray();
    }
}
