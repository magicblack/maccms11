<?php

declare(strict_types=1);

namespace app\common\service\collect;

/**
 * 采集入库「伪原创」加工的纯函数（，对齐总表 P2-5；v10 `application/common.php:1419-1494`
 * `mac_rep_pse_rnd()` / `mac_txt_explain()` / `mac_rep_pse_syn()` 与 `:2012-2027` `mac_txt_merge()`）。无状态、不连库，可整体单测。
 *
 * - **词表**：同义词表 / 名称替换表 / 播放器 / 地区 / 语言替换表是 `旧=新#旧2=新2` 形式（{@see self::explainPairs()}，HTML 实体里的 `#` 不当分隔符，
 *   按 v10 `mac_txt_explain($txt, true)` 解码实体）；随机词表是 `词1#词2#…`（{@see self::explainWords()}）。
 * - **替换**（{@see self::replace()}）：`str_replace($from[], $to[], $txt)` 数组语义，逐对顺序替换。
 * - **随机插入**（{@see self::insertRandom()}）：正文为空时直接用一个随机词；否则在第一个「断句位置」（依次找 `<br>` `<br/>` `<br />` `</p>` `。` `！` `!` `？` `?`，
 *   位置为 0 视为没找到，v10 用 `== 0` 判定）前一个字符之前插入一个词；一个断句位置都没有时前置。词的选取是 `crc32(正文) % 词数`，**同一段正文结果稳定**
 *   （只有正文为空时才随机，随机源由调用方注入）。
 *
 * **与 v10 的两处差异**（不改变正常输入的结果）：
 * 1. v10 `array_filter(explode('#', $words))` 保留原数组键，词表里有空段（`a##b`）时 `$psearr[$id % $i]` 会取到不存在的键；这里 `array_values` 重新编号。
 * 2. v10 `mac_substring()` 按 UTF-8 字节头判断字符边界，4 字节字符（emoji）会被拆成空格；这里用 `mb_substr` 按字符截取。
 */
final class PseudoOriginalFilter
{
    private const ENTITY_PLACEHOLDER = '___HTML_ENTITY_HASH___';

    /** 断句位置的查找顺序（v10 `mac_rep_pse_rnd()`）。 */
    private const BREAKERS = ['<br>', '<br/>', '<br />', '</p>', '。', '！', '!', '？', '?'];

    private function __construct()
    {
    }

    /**
     * `旧=新#旧2=新2` → `{from: [...], to: [...]}`。没有 `=` 的段跳过；`=` 只拆第一个。
     *
     * @return array{from: list<string>, to: list<string>}
     */
    public static function explainPairs(string $txt): array
    {
        $txt = (string) preg_replace('/&#(\d+);/', self::ENTITY_PLACEHOLDER . '$1;', $txt);
        $txt = (string) preg_replace('/&#x([0-9a-fA-F]+);/', self::ENTITY_PLACEHOLDER . 'x$1;', $txt);

        $from = [];
        $to   = [];
        foreach (explode('#', $txt) as $segment) {
            $segment = str_replace(self::ENTITY_PLACEHOLDER, '&#', $segment);
            if (!str_contains($segment, '=')) {
                continue;
            }

            [$left, $right] = explode('=', $segment, 2);
            if (str_contains($left, '&') && str_contains($left, ';')) {
                $left = html_entity_decode($left, ENT_QUOTES, 'UTF-8');
            }
            if (str_contains($right, '&') && str_contains($right, ';')) {
                $right = html_entity_decode($right, ENT_QUOTES, 'UTF-8');
            }

            $from[] = $left;
            $to[]   = $right;
        }

        return ['from' => $from, 'to' => $to];
    }

    /**
     * `词1#词2#…` → 去空段后的词表。
     *
     * @return list<string>
     */
    public static function explainWords(string $txt): array
    {
        return array_values(array_filter(explode('#', $txt), static fn (string $w): bool => $w !== ''));
    }

    /**
     * @param array{from: list<string>, to: list<string>} $pairs
     */
    public static function replace(array $pairs, string $txt): string
    {
        return str_replace($pairs['from'], $pairs['to'], $txt);
    }

    /**
     * @param list<string>                $words
     * @param callable(int, int): int|null $rand 正文为空时选词用的随机源（缺省 `mt_rand`）
     */
    public static function insertRandom(array $words, string $txt, ?callable $rand = null): string
    {
        $count = count($words);
        if ($count === 0) {
            return $txt;
        }

        if ($txt === '' || $txt === '0') {
            return $words[($rand ?? 'mt_rand')(0, $count - 1)];
        }

        $word = $words[crc32($txt) % $count];
        $pos  = 0;
        foreach (self::BREAKERS as $breaker) {
            $found = mb_strpos($txt, $breaker);
            $pos   = $found === false ? 0 : $found;
            if ($pos > 0) {
                break;
            }
        }

        if ($pos <= 0) {
            return $word . $txt;
        }

        // v10 `mac_substring($txt, $pos - 1)`：长度 0 时仍返回 1 个字符（其循环先取字再判断长度），所以 pos=1 时前缀是 1 个字符而不是空串。
        $prefixLength = max(1, $pos - 1);

        return mb_substr($txt, 0, $prefixLength) . $word . mb_substr($txt, $pos);
    }

    /**
     * v10 `mac_txt_merge()`：把 `$extra`（采集源的分类名）并进 `$txt`（扩展分类，逗号串）。`$classFilter` 为真且 `$extra` 长度 > 2 时去掉「片」，
     * 去掉后长度仍 > 2 再去掉「剧」。两侧都先把 `/ ， | 、` 与空格规整成英文逗号，去空去重，保持首次出现的顺序。
     */
    public static function mergeClass(string $txt, string $extra, bool $classFilter): string
    {
        if ($extra === '' || $extra === '0') {
            return $txt;
        }

        if ($classFilter) {
            if (mb_strlen($extra) > 2) {
                $extra = str_replace('片', '', $extra);
            }
            if (mb_strlen($extra) > 2) {
                $extra = str_replace('剧', '', $extra);
            }
        }

        $format = static fn (string $s): string => str_replace(['/', '，', '|', '、', ',,', ',,,', ' '], ',', $s);
        $parts  = array_merge(explode(',', $format($txt)), explode(',', $format($extra)));

        return implode(',', array_values(array_unique(array_filter($parts, static fn (string $p): bool => $p !== '' && $p !== '0'))));
    }
}
