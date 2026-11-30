<?php

declare(strict_types=1);

namespace migration\step;

use app\common\util\V10FactorySeed;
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
 * 「源表一行 → 目标表一行、保留源主键」的分块迁移骨架。
 *
 * 目标行 `id` 直接取源主键，账本业务键就是这个 id，所以覆盖保护（`ChunkedTargetGuard` 的 5 类判定）
 * 可以按 id 翻页：先翻目标表（目标行不在账本 → 迁移前就有的数据或迁移后站点新写的行，拒绝；在账本但源库
 * 已没有 → 拒绝；哈希对不上 → `target_modified`），再翻账本（源库还在但目标行没了 → `target_deleted`）。
 * 任一判定失败本步骤整体不写。与 `UlogStep` 同一套判定，区别只是业务键 = 主键。
 *
 * 写入与算哈希用的是同一份 {@see self::normalize()} 结果，从目标表读回时也先过 `normalize()`：只取迁移写入的那些列
 * （目标表以后新增列不会让重跑误报 `target_modified`），并按列类型归一（驱动若把整数列读成字符串也不误报）。
 */
abstract class IdKeyedCopyStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 1000;
    private int $chunkSize      = self::DEFAULT_CHUNK;

    /** v10 源表名（不含前缀），如 `plog`。 */
    abstract protected function sourceTable(): string;

    /** v10 源表主键列，如 `plog_id`。 */
    abstract protected function sourceIdColumn(): string;

    /** v11 目标表名，如 `points_log`。 */
    abstract protected function targetTable(): string;

    /**
     * 源行 → 目标行属性（含 `id`）。转换中需要提示站长的情况写进 `$report`（warn/info，不中止）。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, int|string|null>
     */
    abstract protected function transform(array $row, Report $report): array;

    /**
     * v10 `text NOT NULL` 列 → v11 JSON 列：空串写 NULL；合法 JSON 对象/数组原样写；其它文本存成 JSON 字符串（不丢原文）。
     *
     * @return array{0: string|null, 1: bool} [写入值, 是否是非法 JSON 被包成字符串]
     */
    protected static function legacyJson(string $text): array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return [null, false];
        }
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return [$trimmed, false];
        }

        return [(string) json_encode($text, JSON_UNESCAPED_UNICODE), true];
    }

    /**
     * 从目标表读回的 JSON 列 → 与写入时可比较的形式（MySQL 会重排 JSON 的空白与键序）：解码后按键排序再编码。
     */
    protected static function normalizeJson(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $decoded = json_decode((string) $value, true);
        if (is_array($decoded)) {
            self::ksortDeep($decoded);
        }

        return (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<mixed> $value */
    private static function ksortDeep(array &$value): void
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                self::ksortDeep($item);
            }
        }
    }

    /**
     * 目标行（写入前的属性或从目标表读回的行）→ 参与哈希的列，按列类型归一。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, int|string|null>
     */
    abstract protected function normalize(array $row): array;

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(1, min(2000, $chunkSize));
    }

    /**
     * 写入前的额外检查（如源库里违反目标唯一索引的重复值），返回 false 整步不写。默认无。
     */
    protected function sourceCheck(Report $report): bool
    {
        return true;
    }

    /**
     * 限定参与迁移的源行（如 `seo_ai_result` 只迁 status 1/2）。翻页与覆盖保护的「源库是否还在」用同一个范围，
     * 否则范围外的行会被当成「源库还在」或「目标被删」误判。默认不限定。
     */
    protected function sourceScope(\think\db\Query $query): void
    {
    }

    /**
     * 目标表有全新安装出厂行时返回表名：账本为空、目标表只有未改动的出厂行时
     * 预检视同空表，正式迁移先清掉出厂行再迁入。默认无。
     */
    protected function factorySeedTable(): ?string
    {
        return null;
    }

    /**
     * 每次 `run()` 开始时调用一次，给需要读目标库配置的步骤准备上下文。默认无。
     */
    protected function prepare(): void
    {
    }

    /**
     * 每个源分块 `transform()` 之前调用一次，给需要按块批量查询的步骤（如 `comment` 按块统计回复数）准备上下文。默认无。
     *
     * @param array<int, array<string, mixed>> $rows
     */
    protected function beforeChunk(array $rows): void
    {
    }

    /**
     * `precheck()`/`run()` 逐行处理完后各调用一次。只在实际处理了源行时调用。默认无。
     */
    protected function finish(Report $report): void
    {
    }

    /**
     * `precheck()` 里代替 {@see self::prepare()} 调用。默认就是 `prepare()`；`prepare()` 读目标库里上游步骤产出的
     * 子类改读 `PrecheckLookup`（预检时目标库可能还是空的）。
     */
    protected function preparePrecheck(): void
    {
        $this->prepare();
    }

    public function precheck(Report $report): void
    {
        $sourceOk = $this->sourceCheck($report);
        $this->guard($report, false);
        if (!$sourceOk) {
            return;
        }

        // ：与 run() 同一个逐行 transform()，只是不写库。
        $this->preparePrecheck();
        $cursor = 0;
        while (($rows = $this->sourcePageAfterId($cursor)) !== []) {
            $this->beforeChunk($rows);
            foreach ($rows as $row) {
                $this->transform($row, $report);
            }
            $cursor = (int) $rows[array_key_last($rows)][$this->sourceIdColumn()];
        }
        $this->finish($report);
    }

    public function run(Report $report): void
    {
        if (!$this->sourceCheck($report) || !$this->guard($report, true)) {
            return;
        }
        $this->prepare();

        $ledger = new Ledger();
        $cursor = 0;
        while (true) {
            $rows = $this->sourcePageAfterId($cursor);
            if ($rows === []) {
                break;
            }
            $this->tickProgress(count($rows));
            $this->beforeChunk($rows);
            $items = array_map(fn (array $row): array => $this->normalize($this->transform($row, $report)), $rows);
            Db::transaction(function () use ($items, $ledger): void {
                $hashes = [];
                foreach ($items as $attributes) {
                    /** @var \think\db\Query $query */
                    $query = Db::name($this->targetTable());
                    $query->duplicate(array_values(array_diff(array_keys($attributes), ['id'])))->insert($attributes);
                    $hashes[(string) $attributes['id']] = RowHash::compute($attributes);
                }
                $ledger->tablePutRows($this->name(), $hashes);
            });
            $cursor = (int) $rows[array_key_last($rows)][$this->sourceIdColumn()];
        }
        $this->finish($report);
    }

    /**
     * @param bool $purgeFactory 正式迁移时为 true：目标表只有全新安装的出厂行时先清掉（{@see self::factorySeedTable()}）；预检为 false，只视同空表
     */
    private function guard(Report $report, bool $purgeFactory): bool
    {
        $ledger         = new Ledger();
        $sourceTable    = 'mac_' . $this->sourceTable();
        $ledgerEmpty    = $ledger->tableIsEmpty($this->name());
        $targetNonEmpty = Db::name($this->targetTable())->count() > 0;
        $factoryTable   = $this->factorySeedTable();
        if ($targetNonEmpty && $ledgerEmpty && $factoryTable !== null) {
            $targetNonEmpty = !($purgeFactory ? V10FactorySeed::purgeIfPristine($factoryTable) : V10FactorySeed::isPristine($factoryTable));
        }
        if (!ChunkedTargetGuard::checkEmptyLedgerButNonEmptyTarget($report, $this->name(), $sourceTable, $targetNonEmpty, $ledgerEmpty)) {
            return false;
        }
        if ($ledgerEmpty) {
            return true;
        }

        $ok     = true;
        $cursor = 0;
        while (true) {
            /** @var \think\db\Query $query */
            $query = Db::name($this->targetTable());
            $page  = $query->where('id', '>', $cursor)->order('id', 'asc')->limit($this->chunkSize)->select()->toArray();
            if ($page === []) {
                break;
            }
            $ids       = array_map(static fn (array $row): int => (int) $row['id'], $page);
            $keys      = array_map('strval', $ids);
            $guardPage = array_map(fn (array $row): array => ['key' => (string) $row['id'], 'id' => (int) $row['id'], 'attributes' => $this->normalize($row)], $page);
            $ok        = ChunkedTargetGuard::checkTargetPage($report, $this->name(), $sourceTable, $guardPage, $ledger->tableGetHashes($this->name(), $keys), $this->sourceExists($ids)) && $ok;
            $cursor    = $ids[array_key_last($ids)];
        }

        $afterKey = '';
        while (true) {
            $page = $ledger->tablePageAfter($this->name(), $afterKey, $this->chunkSize);
            if ($page === []) {
                break;
            }
            $ids          = array_map(static fn (array $entry): int => (int) $entry['rkey'], $page);
            $sourceExists = $this->sourceExists($ids);
            /** @var array<int, int|string> $targetIds */
            $targetIds    = Db::name($this->targetTable())->whereIn('id', $ids)->column('id');
            $targetExists = array_fill_keys(array_map('strval', $targetIds), true);
            $ledgerPage   = array_map(static fn (int $id): array => ['key' => (string) $id, 'id' => $id], $ids);
            $ok           = ChunkedTargetGuard::checkLedgerPage($report, $this->name(), $sourceTable, $ledgerPage, $sourceExists, $targetExists) && $ok;
            $afterKey     = $page[array_key_last($page)]['rkey'];
        }

        return $ok;
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<string, bool> 源库仍存在的 id（字符串键）
     */
    private function sourceExists(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery()->name($this->sourceTable());
        $this->sourceScope($query);
        /** @var array<int, int|string> $found */
        $found = $query->whereIn($this->sourceIdColumn(), $ids)->column($this->sourceIdColumn());

        return array_fill_keys(array_map('strval', $found), true);
    }

    /** @return array<int, array<string, mixed>> */
    private function sourcePageAfterId(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery()->name($this->sourceTable());
        $this->sourceScope($query);

        return $query->where($this->sourceIdColumn(), '>', $afterId)->order($this->sourceIdColumn(), 'asc')->limit($this->chunkSize)->select()->toArray();
    }
}
