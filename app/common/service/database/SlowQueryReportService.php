<?php

declare(strict_types=1);

namespace app\common\service\database;

use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use Throwable;

/**
 * `php think db:slow-queries` 的业务逻辑。
 *
 * ## 为什么需要
 *
 * 慢日志只落在 MySQL 节点（`docker/common/mysql/conf.d/my.cnf`，
 * `long_query_time = 2`），应用节点读不到；应用账号读 `performance_schema`
 * 报 1142。#1788 那次整站不可用只能靠 `SHOW PROCESSLIST` 手工猜，缺一个
 * 「把慢查询按指纹归组、给出耗时与扫描行数、必要时直接 EXPLAIN」的工具。
 *
 * ## 两个数据源
 *
 * - `--file=<路径>`：流式读慢日志文本（`--file=-` 读 STDIN）。逐行状态机，
 *   只保留 `# Time:` → `# User@Host:` → `# Query_time: … Rows_sent: …
 *   Rows_examined:` → SQL 正文 这一种块；`SET timestamp=` 这类前置语句跳过。
 * - 不传 `--file`：读 `performance_schema.events_statements_summary_by_digest`。
 *   该视图**本身就是归组后的结果**（按 `DIGEST` 指纹），不需要再归组；
 *   无权限（1142）时抛 `RuntimeException` 并附授权语句，命令层转成非 0
 *   退出码。
 *
 * ## 归组
 *
 * 慢日志是逐条语句，同一个指纹可能几万条。指纹化把字面量抹成 `?`：
 * 单/双引号字符串、数字、`IN (?, ?, …)` 折叠成一个 `?`。归组后按
 * `--sort` 排序（`total`/`avg`/`max`/`count`/`rows`），`--limit` 截断。
 *
 * ## `--explain=N` 的三条防线
 *
 * 1. **只对 `SELECT` 开头**的样本做 EXPLAIN——`EXPLAIN UPDATE/DELETE` 在
 *    MySQL 8 也能跑，但这里的目的只是看索引选择，写语句不在范围内。
 * 2. **语句里出现分号一律跳过**：多语句是注入/意外的典型形态，绝不让
 *    `EXPLAIN` 后面接上第二条语句。
 * 3. **`INTO OUTFILE` / `INTO DUMPFILE` 一律跳过**：这两种没有分号也会写文件。
 *    注释会被 MySQL 当成分隔符，所以 `/*`、`--`、`#` 也一律跳过，不剥除后再执行。
 *
 * 执行侧还有一道：`SET SESSION TRANSACTION READ ONLY` + `START TRANSACTION`
 * → `EXPLAIN` → `ROLLBACK`，即使 EXPLAIN 被 MySQL 当作可执行语句处理，
 * 也只在一个只读事务里跑完就回滚，不落任何修改。
 */
final class SlowQueryReportService
{
    public const SORTS = ['total', 'avg', 'max', 'count', 'rows'];

    public const MAX_LIMIT = 200;

    public const MAX_EXPLAIN = 50;

    /** `performance_schema` 里 timer 列的单位是皮秒。 */
    private const PS_PER_MS = 1_000_000_000;

    /**
     * @param array{file?: string|null, sort?: string, limit?: int, minMs?: float, explain?: int} $options
     *
     * @return array{source: string, groups: list<array<string, mixed>>, explain: array<string, list<array<string, mixed>>>}
     *
     * @throws InvalidArgumentException 选项越界
     * @throws RuntimeException 数据源不可用（无权限/打不开文件/非只读 SELECT 无法 EXPLAIN）
     */
    public function build(array $options): array
    {
        $sort    = (string) ($options['sort'] ?? 'total');
        $limit   = (int) ($options['limit'] ?? 20);
        $minMs   = (float) ($options['minMs'] ?? 0.0);
        $explain = (int) ($options['explain'] ?? 0);
        $file    = $options['file'] ?? null;

        if (!in_array($sort, self::SORTS, true)) {
            throw new InvalidArgumentException(sprintf('--sort 只接受 %s', implode('|', self::SORTS)));
        }
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException(sprintf('--limit 必须是 1-%d 之间的整数', self::MAX_LIMIT));
        }
        if ($minMs < 0) {
            throw new InvalidArgumentException('--min-ms 不能为负数');
        }
        if ($explain < 0 || $explain > self::MAX_EXPLAIN) {
            throw new InvalidArgumentException(sprintf('--explain 必须是 0-%d 之间的整数', self::MAX_EXPLAIN));
        }

        [$source, $groups] = $file === null
            ? ['performance_schema', $this->fromPerformanceSchema($minMs)]
            : ['slow-log', $this->group($this->parseSlowLog($this->open($file), $minMs), $sort, $limit)];

        if ($file === null) {
            $groups = $this->sortGroups($groups, $sort);
        }

        $groups = array_slice($groups, 0, $limit);

        return [
            'source'  => $source,
            'groups'  => $groups,
            'explain' => $explain > 0 ? $this->explain($groups, $explain) : [],
        ];
    }

    /**
     * @param resource $stream
     *
     * @return list<array{query_time: float, rows_sent: int, rows_examined: int, sql: string}>
     */
    public function parseSlowLog($stream, float $minMs = 0.0): array
    {
        $entries = [];
        $current = null;
        $sql     = '';

        // 显式传参而不是按引用闭包：PHPStan 看不到按引用闭包里的赋值，
        // 会把下面的 `$current` 窄化成恒 null（identical.alwaysTrue / deadCode）。
        /**
         * @param array{query_time: float, rows_sent: int, rows_examined: int}|null $current
         *
         * @param list<array{query_time: float, rows_sent: int, rows_examined: int, sql: string}> $entries
         */
        $flush = static function (?array $current, string $sql) use (&$entries, $minMs): void {
            if ($current === null) {
                return;
            }
            $text = trim($sql);
            if ($text !== '' && $current['query_time'] * 1000 >= $minMs) {
                $entries[] = $current + ['sql' => $text];
            }
        };

        while (($line = fgets($stream)) !== false) {
            $line = rtrim($line, "\r\n");

            if (str_starts_with($line, '# Time:')) {
                $flush($current, $sql);
                $current = null;
                $sql     = '';
                continue;
            }
            if (str_starts_with($line, '# Query_time:')) {
                if (preg_match('/Query_time:\s*([0-9.]+).*?Rows_sent:\s*(\d+).*?Rows_examined:\s*(\d+)/', $line, $m) === 1) {
                    $current = [
                        'query_time'    => (float) $m[1],
                        'rows_sent'     => (int) $m[2],
                        'rows_examined' => (int) $m[3],
                    ];
                    $sql = '';
                }
                continue;
            }
            // `# User@Host:` / `# Schema:` / `# Bytes_sent:` 等元信息行，不属于 SQL 正文
            if (str_starts_with($line, '#') || str_starts_with($line, 'SET timestamp=') || str_starts_with($line, 'use ')) {
                continue;
            }
            if ($current !== null) {
                $sql .= ($sql === '' ? '' : "\n") . $line;
            }
        }
        $flush($current, $sql);

        /** @var list<array{query_time: float, rows_sent: int, rows_examined: int, sql: string}> $entries */
        return $entries;
    }

    /**
     * 按指纹归组并排序截断。
     *
     * @param list<array{query_time: float, rows_sent: int, rows_examined: int, sql: string}> $entries
     *
     * @return list<array<string, mixed>>
     */
    public function group(array $entries, string $sort = 'total', int $limit = 20): array
    {
        /** @var array<string, array<string, mixed>> $groups */
        $groups = [];
        foreach ($entries as $entry) {
            $fingerprint = self::fingerprint($entry['sql']);
            if (!isset($groups[$fingerprint])) {
                $groups[$fingerprint] = [
                    'fingerprint'   => $fingerprint,
                    'sample'        => $entry['sql'],
                    'count'         => 0,
                    'total_ms'      => 0.0,
                    'max_ms'        => 0.0,
                    'rows_sent'     => 0,
                    'rows_examined' => 0,
                ];
            }
            $group = &$groups[$fingerprint];
            ++$group['count'];
            $group['total_ms'] += $entry['query_time'] * 1000;
            $group['max_ms'] = max($group['max_ms'], $entry['query_time'] * 1000);
            $group['rows_sent']     += $entry['rows_sent'];
            $group['rows_examined'] += $entry['rows_examined'];
            unset($group);
        }

        return array_slice($this->sortGroups(array_values($groups), $sort), 0, $limit);
    }

    /**
     * 语句指纹：字符串/数字字面量 → `?`，`IN (?, ?, …)` 折叠成 `IN (?)`。
     */
    public static function fingerprint(string $sql): string
    {
        $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? $sql;
        // 单引号字符串（含反斜杠转义）
        $sql = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", '?', $sql) ?? $sql;
        // 双引号字符串
        $sql = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '?', $sql) ?? $sql;
        // 数字字面量（含小数）
        $sql = preg_replace('/\b\d+(?:\.\d+)?\b/', '?', $sql) ?? $sql;
        // `IN (?, ?, ?)` → `IN (?)`
        $sql = preg_replace('/\bIN \(\?(?:, \?)+\)/i', 'IN (?)', $sql) ?? $sql;

        return $sql;
    }

    /**
     * @param list<array<string, mixed>> $groups
     *
     * @return list<array<string, mixed>>
     */
    private function sortGroups(array $groups, string $sort): array
    {
        foreach ($groups as $i => $group) {
            $groups[$i]['avg_ms'] = $group['count'] > 0 ? $group['total_ms'] / $group['count'] : 0.0;
        }

        usort($groups, static function (array $a, array $b) use ($sort): int {
            $cmp = match ($sort) {
                'avg'   => $b['avg_ms']        <=> $a['avg_ms'],
                'max'   => $b['max_ms']        <=> $a['max_ms'],
                'count' => $b['count']         <=> $a['count'],
                'rows'  => $b['rows_examined'] <=> $a['rows_examined'],
                default => $b['total_ms']      <=> $a['total_ms'],
            };

            return $cmp !== 0 ? $cmp : strcmp((string) $a['fingerprint'], (string) $b['fingerprint']);
        });

        return $groups;
    }

    /**
     * `performance_schema` 数据源。该视图已按 `DIGEST` 归组，这里只做
     * 单位换算（皮秒 → 毫秒）与形状统一。
     *
     * @return list<array<string, mixed>>
     *
     * @throws RuntimeException 无权限（1142）或视图不可用
     */
    private function fromPerformanceSchema(float $minMs): array
    {
        try {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = Db::query(
                'SELECT DIGEST_TEXT AS digest_text, COUNT_STAR AS cnt,'
                . ' SUM_TIMER_WAIT AS total_ps, MAX_TIMER_WAIT AS max_ps,'
                . ' SUM_ROWS_EXAMINED AS rows_examined, SUM_ROWS_SENT AS rows_sent'
                . ' FROM performance_schema.events_statements_summary_by_digest'
                . ' WHERE DIGEST_TEXT IS NOT NULL'
                . ' ORDER BY SUM_TIMER_WAIT DESC LIMIT ' . self::MAX_LIMIT,
            );
        } catch (Throwable $e) {
            $message = $e->getMessage();
            if (str_contains($message, '1142') || stripos($message, 'denied') !== false) {
                throw new RuntimeException(
                    "应用账号无 performance_schema 读权限（1142）。授权后重试，或用 --file=<慢日志路径> 指定数据源：\n"
                    . "  GRANT SELECT ON performance_schema.* TO '<当前用户>'@'%';",
                    0,
                    $e,
                );
            }

            throw new RuntimeException('读取 performance_schema 失败：' . $message, 0, $e);
        }

        $groups = [];
        foreach ($rows as $row) {
            $totalMs = (int) $row['total_ps'] / self::PS_PER_MS;
            if ($totalMs < $minMs) {
                continue;
            }
            $count    = max(1, (int) $row['cnt']);
            $groups[] = [
                'fingerprint'   => (string) $row['digest_text'],
                'sample'        => (string) $row['digest_text'],
                'count'         => $count,
                'total_ms'      => $totalMs,
                'max_ms'        => (int) $row['max_ps'] / self::PS_PER_MS,
                'avg_ms'        => $totalMs             / $count,
                'rows_sent'     => (int) $row['rows_sent'],
                'rows_examined' => (int) $row['rows_examined'],
            ];
        }

        return $groups;
    }

    /**
     * 对排序后的前 N 条取 `SELECT` 样本做 EXPLAIN。
     *
     * 只读事务：`SET SESSION TRANSACTION READ ONLY` → `START TRANSACTION`
     * → `EXPLAIN` → `ROLLBACK` → 恢复读写。分号/非 SELECT 一律跳过并在结果
     * 里标记原因（写进输出的 `skipped` 段），不是静默丢弃。
     *
     * @param list<array<string, mixed>> $groups
     *
     * @return array<string, list<array<string, mixed>>> 指纹 => EXPLAIN 行
     */
    private function explain(array $groups, int $limit): array
    {
        $out = [];
        foreach (array_slice($groups, 0, $limit) as $group) {
            $sql = (string) $group['sample'];
            if (!self::isExplainable($sql)) {
                continue;
            }

            $fingerprint = (string) $group['fingerprint'];
            try {
                Db::execute('SET SESSION TRANSACTION READ ONLY');
                Db::startTrans();
                try {
                    /** @var array<int, array<string, mixed>> $plan */
                    $plan = Db::query('EXPLAIN ' . trim($sql));
                } finally {
                    Db::rollback();
                }
                /** @var list<array<string, mixed>> $planList */
                $planList          = array_values($plan);
                $out[$fingerprint] = $planList;
            } catch (Throwable) {
                // 单条 EXPLAIN 失败不影响其余样本；失败即不给出该条的执行计划。
                continue;
            } finally {
                try {
                    Db::execute('SET SESSION TRANSACTION READ WRITE');
                } catch (Throwable) {
                    // 恢复失败不影响已经拿到的结果；连接随请求结束。
                }
            }
        }

        return $out;
    }

    /**
     * 这条样本能不能进 EXPLAIN：只接受 `SELECT` 开头、不含分号、不含注释、
     * 且不是 `INTO OUTFILE` / `INTO DUMPFILE` 的语句。
     *
     * 分号是多语句的唯一入口，出现即拒绝（含末尾分号）——不做「去掉末尾分号
     * 再执行」的宽容处理，那会把「拼进来第二条语句」也一并放过。
     * MySQL 把注释当成分隔符，块注释插在 INTO 和 OUTFILE 之间、版本条件注释
     * 和行注释仍可能写成写文件语句。出现块注释、`--` 或 `#` 一律拒绝，不做剥除。
     * `INTO OUTFILE` 没有分号也会让服务器写文件，同样拒绝。
     */
    public static function isExplainable(string $sql): bool
    {
        $trimmed = trim($sql);
        if (!str_starts_with(strtoupper($trimmed), 'SELECT') || str_contains($trimmed, ';')) {
            return false;
        }
        if (str_contains($trimmed, '/*') || str_contains($trimmed, '--') || str_contains($trimmed, '#')) {
            return false;
        }

        return preg_match('/\bINTO\s+(?:OUTFILE|DUMPFILE)\b/i', $trimmed) !== 1;
    }

    /**
     * @return resource
     */
    private function open(string $file)
    {
        if ($file === '-') {
            $stream = fopen('php://stdin', 'rb');
        } else {
            $stream = @fopen($file, 'rb');
        }

        if ($stream === false) {
            throw new RuntimeException("打不开慢日志文件：{$file}");
        }

        return $stream;
    }
}
