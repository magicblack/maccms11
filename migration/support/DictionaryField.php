<?php

declare(strict_types=1);

namespace migration\support;

use app\common\util\FormatCharGuard;
use migration\Report;
use migration\ReportCode;

/**
 * `player`/`play_server`/`downloader`/`vod_audit_rule` 迁移步骤共用的字段
 * 处理（阶段 2E1 计划「做法」第 3 条）：
 * - 文本字段：`trim()` 后过 `FormatCharGuard`（与 2A `ConcernsCodeDictionary::assertText()`
 *   同一口径），不合规 → `dict_text_invalid`（error，行不写，detail 带字段名）；
 * - `sort`：v10 降序换算为 v11 升序，`v11.sort = max(本文件全部 sort) - v10.sort`，
 *   保持相对次序与间距。
 */
final class DictionaryField
{
    /**
     * @return string|null `null` 表示不合规，已经写入报告，调用方应当跳过整行
     */
    public static function text(Report $report, string $step, string $sourceTable, int|string $sourceId, string $field, string $value, int $maxLength): ?string
    {
        $value = trim($value);

        if (mb_strlen($value) > $maxLength) {
            $report->error($step, ReportCode::DICT_TEXT_INVALID, $sourceTable, $sourceId, "字段 {$field} 超过长度上限 {$maxLength}（trim 后 " . mb_strlen($value) . ' 个字符）');

            return null;
        }

        if (FormatCharGuard::hasDisallowedChar($value)) {
            $report->error($step, ReportCode::DICT_TEXT_INVALID, $sourceTable, $sourceId, "字段 {$field} 含不允许的控制/格式字符");

            return null;
        }

        return $value;
    }

    /**
     * `options.i18n` 译文逐项过 {@see self::text()}，
     * 子键上限同 Service 的 `OPTIONS_I18N_FIELDS`。任一译文不合规 → `null`（已写报告，调用方跳过整行，
     * 与其它文本字段同口径）；没有译文时返回空对象，JSON 编码为 `{}`。
     *
     * @param array<string, mixed> $i18n
     * @param array<string, int>   $limits 子键 => 长度上限
     *
     * @return array<string, array<string, string>>|\stdClass|null
     */
    public static function i18n(Report $report, string $step, string $sourceTable, int|string $sourceId, array $i18n, array $limits): array|\stdClass|null
    {
        $result = [];
        foreach ($i18n as $lang => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            foreach ($limits as $field => $maxLength) {
                if (!isset($entry[$field]) || !is_string($entry[$field])) {
                    continue;
                }
                $value = self::text($report, $step, $sourceTable, $sourceId, "options.i18n.{$lang}.{$field}", $entry[$field], $maxLength);
                if ($value === null) {
                    return null;
                }
                $result[(string) $lang][$field] = $value;
            }
        }

        return $result === [] ? new \stdClass() : $result;
    }

    /**
     * v10 `extra/*.php` 按 `sort` 降序展示，v11 按 `sort` 升序展示——阶段 2E1
     * 计划「做法」第 3 条：`v11.sort = max(本文件全部 sort) - v10.sort`，保持
     * 相对次序与间距不变，结果 clamp 到 `player`/`play_server`/`downloader`
     * 三张表 `sort` 列的类型范围（smallint unsigned，0-65535）。
     */
    public static function ascendingSort(int $maxSort, int $v10Sort): int
    {
        $sort = $maxSort - $v10Sort;

        return max(0, min($sort, 65535));
    }

    /**
     * 同 `ascendingSort()`，但结果被 clamp 到 `[0, 65535]` 改变了原值时写一条 `dict_sort_clamped` warn
     * ：被压到同一个上限的线路会从「不并列」变成「并列」，排序先后随之改变，不能静默。
     * 换算公式与并列行为不变。
     */
    public static function ascendingSortReported(Report $report, string $step, string $sourceTable, int|string $sourceId, int $maxSort, int $v10Sort): int
    {
        $raw    = $maxSort - $v10Sort;
        $result = self::ascendingSort($maxSort, $v10Sort);

        if ($result !== $raw) {
            $report->warn($step, ReportCode::DICT_SORT_CLAMPED, $sourceTable, $sourceId, "sort 换算值 {$raw}（max {$maxSort} - v10 sort {$v10Sort}）超出 smallint unsigned 范围，已钳制为 {$result}，与同样被钳制的条目会变成并列");
        }

        return $result;
    }
}
