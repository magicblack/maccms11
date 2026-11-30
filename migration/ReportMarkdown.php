<?php

declare(strict_types=1);

namespace migration;

/**
 * ：把迁移/预检报告渲染成中文 Markdown「需要你处理的事项」。
 *
 * 按严重程度分三组：error（必须处理）、warn（建议核对）、info（仅供参考）；每组内按报告码分节，
 * 每节写说明、处理办法、条数，以及前 `DETAIL_LIMIT` 条明细（步骤、源表、源 ID、详情），其余指向 JSON 报告。
 */
final class ReportMarkdown
{
    private const DETAIL_LIMIT = 50;

    private const SECTIONS = [
        Report::LEVEL_ERROR => '必须处理（error）',
        Report::LEVEL_WARN  => '建议核对（warn）',
        Report::LEVEL_INFO  => '仅供参考（info）',
    ];

    public static function render(Report $report, string $title, string $jsonPath): string
    {
        $errors = $report->countByLevel(Report::LEVEL_ERROR);
        $lines  = [
            '# ' . $title . '：需要你处理的事项',
            '',
            '- 生成时间：' . date('Y-m-d H:i:s'),
            '- 完整 JSON 报告：`' . $jsonPath . '`',
            sprintf('- 汇总：error %d 条，warn %d 条，info %d 条', $errors, $report->countByLevel(Report::LEVEL_WARN), $report->countByLevel(Report::LEVEL_INFO)),
            '',
            $errors > 0 ? "**有 {$errors} 条 error，处理完后重跑对应步骤（迁移可以重复执行）。**" : '**没有 error。**',
        ];

        foreach (self::SECTIONS as $level => $heading) {
            /** @var array<string, list<array{step: string, level: string, code: string, source_table: string, source_id: int|string, detail: string}>> $byCode */
            $byCode = [];
            foreach ($report->entries() as $entry) {
                if ($entry['level'] === $level) {
                    $byCode[$entry['code']][] = $entry;
                }
            }
            /** @var array<string, int> $extra 超出明细上限、只计数的条数 */
            $extra = [];
            foreach ($report->suppressed() as $row) {
                if ($row['level'] === $level) {
                    $extra[$row['code']] = ($extra[$row['code']] ?? 0) + $row['count'];
                    $byCode[$row['code']] ??= [];
                }
            }
            if ($byCode === []) {
                continue;
            }

            $count   = array_sum(array_map('count', $byCode)) + array_sum($extra);
            $lines[] = '';
            $lines[] = "## {$heading}，{$count} 条";
            foreach ($byCode as $code => $entries) {
                [$description, $action] = ReportCodeDoc::describe($code);
                $lines[]                = '';
                $total                  = count($entries) + ($extra[$code] ?? 0);
                $lines[]                = sprintf('### `%s`（%d 条）', $code, $total);
                $lines[]                = '';
                $lines[]                = '- 说明：' . $description;
                $lines[]                = '- 处理办法：' . $action;
                $lines[]                = '';
                $lines[]                = '| 步骤 | 源表 | 源 ID | 详情 |';
                $lines[]                = '|---|---|---|---|';
                foreach (array_slice($entries, 0, self::DETAIL_LIMIT) as $entry) {
                    $lines[] = sprintf('| %s | %s | %s | %s |', self::cell($entry['step']), self::cell($entry['source_table']), self::cell((string) $entry['source_id']), self::cell($entry['detail']));
                }
                if (count($entries) > self::DETAIL_LIMIT) {
                    $lines[] = '';
                    $lines[] = sprintf('其余 %d 条见 JSON 报告。', count($entries) - self::DETAIL_LIMIT);
                }
                if (($extra[$code] ?? 0) > 0) {
                    $lines[] = '';
                    $lines[] = sprintf('另有 %d 条只计数、未保留明细（每个步骤每个报告码最多保留 %d 条明细）。', $extra[$code], Report::DETAIL_CAP);
                }
            }
        }

        return implode("\n", $lines) . "\n";
    }

    private static function cell(string $value): string
    {
        return str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], $value);
    }
}
