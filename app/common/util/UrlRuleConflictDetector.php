<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 跨页型模板歧义检测（阶段 19 伪静态路由引擎设计批次一，设计文档 §4.2）。
 * 供 `ConfigService::assertUrlRuleConsistent()` 在保存 `url_rule` 组时，对
 * 12 个页型模板键做 `C(12,2)=66` 次两两比较——判定两个**合法**模板（调用前
 * 已各自过 `UrlRuleTemplate::isValidTemplate()`）是否存在"同一个真实请求
 * 路径可能同时匹配两者"的歧义。
 *
 * **判定算法（保守，不做近似）**：两个模板存在歧义当且仅当分段数相同，且
 * 每一个分段位置的两个分段"可能同时匹配同一个字符串"：
 * - 两边都是纯字面量：当且仅当字符串完全相等。
 * - 一边字面量、一边占位符分段（`prefix{name}suffix`）：当且仅当字面量以
 *   `prefix` 开头、以 `suffix` 结尾，且去掉前后缀后剩余部分非空（占位符
 *   捕获组要求至少 1 个字符）。
 * - 两边都是占位符分段：当且仅当两边的 `prefix` 互为前缀关系、且两边的
 *   `suffix` 互为后缀关系。这是保守判定——只要有一个方向不构成包含关系，
 *   就一定能找到"两边都不可能同时匹配"的具体取值，从而判定安全；反过来
 *   "互为前后缀关系"不保证一定能构造出双方取值都合法的具体字符串，因此
 *   这条规则可能把极少数实际不冲突的模板对也判成冲突——**保存时拒绝的
 *   代价远小于线上出现无法确定归属的请求**，故意选保守而不是精确穷举。
 *
 * **可选分页尾段参与判定**：若某模板最后一段恰好是纯 `{page}`
 * （`UrlRuleTemplate` §3.5 的可选分页尾段规则），该模板对应两种可能的真实
 * 分段数（含尾段 / 省略尾段）。本类对每个模板求出全部候选"形态"
 * （1 或 2 种），再让双方的候选形态两两比较，任一组合命中冲突即判定整体
 * 冲突。
 *
 * 本类不依赖 `ConfigService`/数据库，纯字符串运算，可独立单测。
 */
final class UrlRuleConflictDetector
{
    private function __construct()
    {
    }

    /**
     * @param string $templateA 调用前必须已经过 `UrlRuleTemplate::isValidTemplate()`
     * @param string $templateB 同上
     */
    public static function conflicts(string $templateA, string $templateB): bool
    {
        foreach (self::shapes($templateA) as $shapeA) {
            foreach (self::shapes($templateB) as $shapeB) {
                if (count($shapeA) !== count($shapeB)) {
                    continue;
                }

                if (self::allSegmentsCompatible($shapeA, $shapeB)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, array<int, string>> 1 或 2 个候选分段数组（含可选
     *                                          分页尾段的省略形态）
     */
    private static function shapes(string $template): array
    {
        $segments = explode('/', $template);
        $shapes   = [$segments];

        if (end($segments) === '{page}') {
            $reduced = $segments;
            array_pop($reduced);
            $shapes[] = $reduced;
        }

        return $shapes;
    }

    /**
     * @param array<int, string> $segmentsA
     * @param array<int, string> $segmentsB 与 `$segmentsA` 元素个数相同
     */
    private static function allSegmentsCompatible(array $segmentsA, array $segmentsB): bool
    {
        foreach ($segmentsA as $index => $segmentA) {
            if (!self::segmentsCompatible($segmentA, $segmentsB[$index])) {
                return false;
            }
        }

        return true;
    }

    private static function segmentsCompatible(string $a, string $b): bool
    {
        $placeholderA = self::placeholderParts($a);
        $placeholderB = self::placeholderParts($b);

        if ($placeholderA === null && $placeholderB === null) {
            return $a === $b;
        }

        if ($placeholderA === null) {
            /** @var array{0: string, 1: string} $placeholderB */
            return self::literalMatchesPlaceholder($a, $placeholderB);
        }

        if ($placeholderB === null) {
            /** @var array{0: string, 1: string} $placeholderA */
            return self::literalMatchesPlaceholder($b, $placeholderA);
        }

        [$prefixA, $suffixA] = $placeholderA;
        [$prefixB, $suffixB] = $placeholderB;

        return self::eitherIsPrefixOfOther($prefixA, $prefixB)
            && self::eitherIsSuffixOfOther($suffixA, $suffixB);
    }

    /**
     * @return array{0: string, 1: string}|null `null` 表示纯字面量分段（不含
     *                                            占位符），否则 `[prefix, suffix]`
     */
    private static function placeholderParts(string $segment): ?array
    {
        if (preg_match_all('/\{([^{}]*)\}/', $segment, $m, PREG_OFFSET_CAPTURE) < 1) {
            return null;
        }

        // ：一段多占位符时取「第一个占位符之前」与「最后一个占位符之后」作前后缀，中间整体当成一个占位符
        // 比较——只会把更多模板对判成冲突（保守），不会漏判。
        $first  = $m[0][0];
        $last   = $m[0][count($m[0]) - 1];
        $prefix = substr($segment, 0, $first[1]);
        $suffix = substr($segment, $last[1] + strlen($last[0]));

        return [$prefix, $suffix];
    }

    /**
     * @param array{0: string, 1: string} $placeholder `[prefix, suffix]`
     */
    private static function literalMatchesPlaceholder(string $literal, array $placeholder): bool
    {
        [$prefix, $suffix] = $placeholder;

        // 捕获组至少要能匹配 1 个字符，否则 prefix/suffix 即使各自匹配也会
        // 因为互相重叠而不构成一次真实的 (.+) 匹配。
        if (strlen($literal) < strlen($prefix) + strlen($suffix) + 1) {
            return false;
        }

        return str_starts_with($literal, $prefix) && str_ends_with($literal, $suffix);
    }

    private static function eitherIsPrefixOfOther(string $a, string $b): bool
    {
        return str_starts_with($a, $b) || str_starts_with($b, $a);
    }

    private static function eitherIsSuffixOfOther(string $a, string $b): bool
    {
        return str_ends_with($a, $b) || str_ends_with($b, $a);
    }
}
