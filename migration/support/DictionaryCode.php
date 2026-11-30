<?php

declare(strict_types=1);

namespace migration\support;

use migration\Report;
use migration\ReportCode;

/**
 * 字典 code 规范化（阶段 2E1 计划「做法」第 3 条：「code 规则与 2A 一致——纯数字
 * 补 `_`、`^[A-Za-z0-9_-]{1,30}$`」）。与 HTTP 侧
 * `app\common\service\ConcernsCodeDictionary::CODE_PATTERN`/`normalizeCodeLenient()`
 * 保持同一口径，但迁移 CLI 不合规时要写迁移报告（`dict_code_invalid`）而不是
 * 抛 `ApiException`，两边的错误处理方式不同，因此这里单独维护一份纯函数
 * 实现（无框架依赖，不接触数据库），不复用 trait 里那份需要 `$this` 的私有方法。
 */
final class DictionaryCode
{
    private const PATTERN = '/^[A-Za-z0-9_-]{1,30}$/';

    /**
     * 纯数字自动追加 `_`（与 v10/2A 同口径），不做格式校验。
     */
    public static function normalizeLenient(string $raw): string
    {
        $code = trim($raw);
        if ($code !== '' && ctype_digit($code)) {
            $code .= '_';
        }

        return $code;
    }

    public static function isValid(string $code): bool
    {
        return preg_match(self::PATTERN, $code) === 1;
    }

    /**
     * 独立审核 P1-1：`normalizeLenient()` 只对纯数字追加 `_`，v10 同一份配置
     * 文件里 `from='5'` 与 `from='5_'` 规范化后都是 `code='5_'`——
     * `migration\support\TargetGuard` 只管「目标表 vs 账本」，不检查「本批
     * incoming 内部互相重复」，upsert 靠 `uk_code` 唯一键 ON DUPLICATE KEY
     * UPDATE，第二条会静默覆盖第一条、报告 error=0、退出码 0。`PlayerStep`/
     * `PlayServerStep`/`DownloaderStep` 三个步骤在 transform() 收尾、写入前
     * 都要调用本方法；发现任何 code 对应超过一条来源，整步不写入任何行（与
     * `TargetGuard` 的 `target_conflict` 同一处理原则：宁可整步失败，也不
     * 静默覆盖数据）。
     *
     * @param array<string, array<int, int|string>> $sourceIdsByCode 已通过
     *        `isValid()` 校验的规范化 code => 产生它的各条来源标识（如 v10
     *        的原始 `from` 值/数组键）列表；只有一条来源的 code 不受影响
     */
    public static function guardNoCollisions(Report $report, string $step, string $sourceTable, array $sourceIdsByCode): bool
    {
        $ok = true;

        foreach ($sourceIdsByCode as $code => $sourceIds) {
            if (count($sourceIds) <= 1) {
                continue;
            }

            $report->error(
                $step,
                ReportCode::DICT_CODE_COLLISION,
                $sourceTable,
                $code,
                sprintf(
                    '规范化后的 code=%s 由本批 %d 条来源共同产生（原始标识：%s），upsert 会静默互相覆盖，本步骤整体不写入任何行',
                    $code,
                    count($sourceIds),
                    implode('、', array_map(static fn (int|string $id): string => (string) $id, $sourceIds)),
                ),
            );
            $ok = false;
        }

        return $ok;
    }
}
