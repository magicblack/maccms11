<?php

declare(strict_types=1);

namespace migration;

/**
 * 迁移报告：统一结构 {step, level, code, source_table, source_id, detail}
 * （计划「做法」一节「报告」）。预检与迁移共用同一份结构。
 *
 * ：同一步骤同一 code 的 warn/info 明细最多留 {@see self::DETAIL_CAP} 条，超出的只计数（`suppressed()`，
 * 计入 `countByLevel()` 与 JSON 的 `summary`）。逐行报告的脏数据条数随源表行数增长，十几万条明细全留在内存里会让
 * 预检与迁移超出 CLI 内存上限、报告也写不出来；Markdown 本来每个 code 只列 50 条，留 1000 条样例足够看出规律。
 * error 不受限制：每条 error 都要站长处理，整步拒绝类 error 每步至多一条。
 */
final class Report
{
    public const DETAIL_CAP = 1000;

    public const LEVEL_INFO  = 'info';
    public const LEVEL_WARN  = 'warn';
    public const LEVEL_ERROR = 'error';

    private const LEVELS = [self::LEVEL_INFO, self::LEVEL_WARN, self::LEVEL_ERROR];

    /** @var array<int, array{step: string, level: string, code: string, source_table: string, source_id: int|string, detail: string}> */
    private array $entries = [];

    /** @var array<string, int> `step|level|code` => 已留明细条数 */
    private array $kept = [];

    /** @var array<string, array{step: string, level: string, code: string, count: int}> `step|level|code` => 只计数未留明细的条数 */
    private array $suppressed = [];

    public function add(string $step, string $level, string $code, string $sourceTable, int|string $sourceId, string $detail = ''): void
    {
        if (!in_array($level, self::LEVELS, true)) {
            throw new \InvalidArgumentException('invalid report level: ' . $level);
        }

        if ($level !== self::LEVEL_ERROR) {
            $key = $step . '|' . $level . '|' . $code;
            if (($this->kept[$key] ?? 0) >= self::DETAIL_CAP) {
                $this->suppressed[$key] ??= ['step' => $step, 'level' => $level, 'code' => $code, 'count' => 0];
                ++$this->suppressed[$key]['count'];

                return;
            }
            $this->kept[$key] = ($this->kept[$key] ?? 0) + 1;
        }

        $this->entries[] = [
            'step'         => $step,
            'level'        => $level,
            'code'         => $code,
            'source_table' => $sourceTable,
            'source_id'    => $sourceId,
            'detail'       => $detail,
        ];
    }

    public function info(string $step, string $code, string $sourceTable, int|string $sourceId, string $detail = ''): void
    {
        $this->add($step, self::LEVEL_INFO, $code, $sourceTable, $sourceId, $detail);
    }

    public function warn(string $step, string $code, string $sourceTable, int|string $sourceId, string $detail = ''): void
    {
        $this->add($step, self::LEVEL_WARN, $code, $sourceTable, $sourceId, $detail);
    }

    public function error(string $step, string $code, string $sourceTable, int|string $sourceId, string $detail = ''): void
    {
        $this->add($step, self::LEVEL_ERROR, $code, $sourceTable, $sourceId, $detail);
    }

    /** @return array<int, array{step: string, level: string, code: string, source_table: string, source_id: int|string, detail: string}> */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @return list<array{step: string, level: string, code: string, count: int}> 超出明细上限、只计数的条目 */
    public function suppressed(): array
    {
        return array_values($this->suppressed);
    }

    public function countByLevel(string $level): int
    {
        $count = count(array_filter($this->entries, static fn (array $entry): bool => $entry['level'] === $level));
        foreach ($this->suppressed as $row) {
            if ($row['level'] === $level) {
                $count += $row['count'];
            }
        }

        return $count;
    }

    public function hasErrors(): bool
    {
        return $this->countByLevel(self::LEVEL_ERROR) > 0;
    }

    public function toJson(): string
    {
        $payload = [
            'entries'    => $this->entries,
            'suppressed' => $this->suppressed(),
            'summary'    => [
                self::LEVEL_INFO  => $this->countByLevel(self::LEVEL_INFO),
                self::LEVEL_WARN  => $this->countByLevel(self::LEVEL_WARN),
                self::LEVEL_ERROR => $this->countByLevel(self::LEVEL_ERROR),
            ],
        ];

        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    public function writeTo(string $path): void
    {
        file_put_contents($path, $this->toJson());
    }
}
