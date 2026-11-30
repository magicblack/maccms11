<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 繁简互通（，v10 `OpenccConverter` / `mac_search_wd_like()` / Meilisearch 文档的 `*_t2s`/`*_s2t` 字段）。
 *
 * v10 依赖 PHP 扩展 `ext-opencc` 或系统 `opencc` 命令（都不可用时静默退回原文）。v11 容器两者都没有，也不往部署里加
 * 外部依赖，改用 OpenCC 字典生成的纯 PHP 字表（`resources/opencc/{s2t,t2s}.php`，许可见同目录 `NOTICE.md`），
 * 用 `strtr()` 的「最长键优先」做转换。能力边界：
 *
 * - 繁 -> 简（`t2s`）：单字 + OpenCC `TSPhrases` 词组，能消歧的常见词（如「乾坤」留「乾」）已带上；
 * - 简 -> 繁（`s2t`）：只有单字映射，每个字取 OpenCC 的第一个结果，**不做词组级消歧**（「头发」会得到「頭發」而不是「頭髮」）。
 *   搜索用途下这是可接受的：繁体关键词也会被转成简体去匹配简体库，两个方向合起来命中率与 v10 的单字转换同级。
 * - 只对含汉字的文本转换（`\p{Han}`），纯英文/数字原样返回，不付任何开销。
 *
 * 字表按进程懒加载一次（`require` 的数组由 opcache 常驻）。无状态，不写磁盘。
 */
final class ChineseVariants
{
    /** @var array<string, array<string, string>> */
    private static array $tables = [];

    private function __construct()
    {
    }

    public static function s2t(string $text): string
    {
        return self::convert($text, 's2t');
    }

    public static function t2s(string $text): string
    {
        return self::convert($text, 't2s');
    }

    /**
     * 搜索用词变体（v10 `OpenccConverter::searchVariants()`，去掉与 MySQL `utf8mb4_0900_ai_ci` 重复的「小写」一项）：
     * 原词、去空白、繁转简、简转繁，去重，保持这个顺序。
     *
     * @return array<int, string>
     */
    public static function variants(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        $variants = [$text];
        $compact  = preg_replace('/\s+/u', '', $text);
        if (is_string($compact) && $compact !== '') {
            $variants[] = $compact;
        }
        foreach ([self::t2s($text), self::s2t($text)] as $converted) {
            if ($converted !== '') {
                $variants[] = $converted;
            }
        }

        return array_values(array_unique($variants));
    }

    /**
     * `(col1 LIKE ? OR col2 LIKE ? ...)` 对每个变体各展开一遍，通配符转义，给 `whereRaw()` 用。
     *
     * @param array<int, string> $columns 已由调用方写死的列名/表达式（不接受用户输入）
     *
     * @return array{0: string, 1: array<int, string>}
     */
    public static function likeCondition(array $columns, string $wd): array
    {
        $conds = [];
        $binds = [];
        foreach (self::variants($wd) as $variant) {
            $like = '%' . addcslashes($variant, "%_\\") . '%';
            foreach ($columns as $column) {
                $conds[] = $column . ' LIKE ?';
                $binds[] = $like;
            }
        }

        return ['(' . implode(' OR ', $conds) . ')', $binds];
    }

    private static function convert(string $text, string $table): string
    {
        if ($text === '' || preg_match('/\p{Han}/u', $text) !== 1) {
            return $text;
        }

        self::$tables[$table] ??= require dirname(__DIR__, 3) . '/resources/opencc/' . $table . '.php';

        return strtr($text, self::$tables[$table]);
    }
}
