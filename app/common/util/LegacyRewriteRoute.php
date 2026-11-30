<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * v10 `rewrite.route` 伪静态规则的解析与匹配。
 *
 * v10 后台把 `rewrite.route` 文本按行拆成 `规则 => 控制器/动作` 写进 `application/route.php`（`System.php:392-409`），
 * ThinkPHP 按规则反解请求。v11 不再执行这份路由表，只在兜底链里拿它**识别 v10 形态的旧地址**，转发到 v11 对应页面，
 * 保证升级后 URL 不变（作者 2026-10-08）。迁移把规则原文存进 `legacy.rewrite_routes`，写入与读取都过 {@see parse()}。
 *
 * **规则语法**（v10 出厂规则只用到这些）：字面量 `[A-Za-z0-9_.-/]`、变量 `<name>`、可选变量 `<name?>`、结尾 `$`（整段匹配，
 * 本类一律整段匹配，`$` 只是被接受）。变量名必须在 v10 `route.php` `__pattern__` 的名单里；规则必须含字面量（不接受
 * `<id>` 这种吞掉一切的规则）；目标必须形如 `控制器/动作`。
 *
 * **匹配**（纯字符串 + 锚定正则，不 eval）：先去掉 `.html/.htm/.shtml/.shtm/.xml` 后缀或结尾 `/`（v10 `suffix_hide`），再
 * 整段匹配。v10 `__pattern__` 里是 `\d+` 的变量只匹配数字；其余（文本）变量在同一 `/` 分段只有它一个文本变量时匹配
 * `[^/]+?`，同段有多个文本变量时匹配 `[^/-]+`（不跨 `-`，与 v10 懒惰匹配在取值不含 `-` 时结果相同，且不会灾难回溯）。
 * 可选变量连同它前面的一个分隔字符（`-` `_` `/`）整体可省（`topic-<page?>` 同时接受 `topic-2`、`topic`），也接受
 * 分隔符在、值为空（v10 筛选页 `vodshow/1-----` 的空位）。路径超过 512 字节不匹配。
 */
final class LegacyRewriteRoute
{
    public const MAX_PATH = 512;

    /** v10 `route.php` `__pattern__` 中取值为 `\d+` 的变量。 */
    private const DIGIT_VARS = ['page', 'ajax', 'tid', 'mid', 'rid', 'pid', 'sid', 'nid', 'uid', 'level', 'score', 'limit'];

    /** v10 `route.php` `__pattern__` 中的文本变量。 */
    private const TEXT_VARS = [
        'id', 'ids', 'wd', 'en', 'state', 'area', 'year', 'lang', 'letter', 'actor', 'director', 'tag', 'class', 'order', 'by',
        'file', 'name', 'url', 'type', 'sex', 'version', 'blood', 'starsign',
    ];

    private const SUFFIXES = ['.shtml', '.shtm', '.html', '.htm', '.xml'];

    private function __construct()
    {
    }

    /**
     * 解析一行 `规则 => 目标`。不合法返回 `null`。
     *
     * @return array{rule: string, target: string, regex: string, vars: list<string>}|null
     */
    public static function parse(string $line): ?array
    {
        if (substr_count($line, '=>') !== 1) {
            return null;
        }
        [$rule, $target] = array_map('trim', explode('=>', $line));
        if ($rule === '' || strlen($rule) > 300 || preg_match('#\A[a-z][a-z_]*/[a-z][a-z_]*\z#', $target) !== 1) {
            return null;
        }
        $rule = rtrim($rule, '$');
        if ($rule === '' || preg_match('#\A[A-Za-z0-9_.\-/<>?]+\z#', $rule) !== 1 || str_starts_with($rule, '/') || str_contains($rule, '//')) {
            return null;
        }

        $vars    = [];
        $regex   = '';
        $literal = false;
        foreach (explode('/', $rule) as $i => $segment) {
            $built = self::segmentRegex($segment, $vars, $literal);
            if ($built === null) {
                return null;
            }
            $regex .= ($i === 0 ? '' : '/') . $built;
        }
        if (!$literal) {
            return null;
        }
        $regex = '#\A' . $regex . '\z#u';

        return ['rule' => $rule, 'target' => $target, 'regex' => $regex, 'vars' => $vars];
    }

    /**
     * 用解析过的规则匹配请求路径（无前导 `/`）。命中返回变量表（未出现的可选变量不在表内），否则 `null`。
     *
     * @param array{rule: string, target: string, regex: string, vars: list<string>} $route
     *
     * @return array<string, string>|null
     */
    public static function match(array $route, string $path): ?array
    {
        $path = self::stripSuffix(ltrim($path, '/'));
        if ($path === '' || strlen($path) > self::MAX_PATH) {
            return null;
        }
        if (preg_match($route['regex'], $path, $m) !== 1) {
            return null;
        }

        $out = [];
        foreach ($route['vars'] as $var) {
            if (isset($m[$var]) && $m[$var] !== '') {
                $out[$var] = $m[$var];
            }
        }

        return $out;
    }

    /**
     * 照 ThinkPHP `url()` 反向生成 + v10 `mac_url()` 收尾：必填变量缺任一个返回
     * `null`（调用方换下一条规则）；可选变量缺省替换成空串；规则之外的非空变量拼查询串；补 `.html`。`suffix_hide` 时 `.html` 换成
     * `/`，且非筛选/搜索页把 `-/` `_/` `-.` `_.` 收成 `/`；否则非筛选/搜索页把 `-.` `/.` 收成 `.`。
     *
     * @param array{rule: string, target: string, regex: string, vars: list<string>} $route
     * @param array<string, string>                                                   $vars
     */
    public static function build(array $route, array $vars, bool $suffixHide): ?string
    {
        if (preg_match_all('/<([a-z_]+)>/', $route['rule'], $required) > 0) {
            foreach ($required[1] as $name) {
                if (!array_key_exists($name, $vars)) {
                    return null;
                }
            }
        }

        $url   = '/' . preg_replace_callback('/<([a-z_]+)\??>/', static fn (array $m): string => rawurlencode($vars[$m[1]] ?? ''), $route['rule']) . '.html';
        $extra = array_filter(array_diff_key($vars, array_flip($route['vars'])), static fn (string $v): bool => $v !== '');

        [, $action] = explode('/', $route['target'], 2);
        $listPage   = in_array($action, ['show', 'search'], true);
        if ($suffixHide) {
            $url = str_replace('.html', '/', $url);
            if (!$listPage) {
                $url = str_replace(['-/', '_/', '-.', '_.'], '/', $url);
            }
        } elseif (!$listPage) {
            $url = str_replace(['-.', '/.'], '.', $url);
        }

        if ($extra !== []) {
            ksort($extra);
            $url .= '?' . http_build_query($extra);
        }

        return $url;
    }

    /** 去掉 v10 URL 后缀（`url_html_suffix` 出厂 `html|htm|shtm|shtml|xml`）或 `suffix_hide` 的结尾 `/`。 */
    public static function stripSuffix(string $path): string
    {
        if (str_ends_with($path, '/')) {
            return rtrim($path, '/');
        }
        foreach (self::SUFFIXES as $suffix) {
            if (str_ends_with($path, $suffix)) {
                return substr($path, 0, -strlen($suffix));
            }
        }

        return $path;
    }

    /**
     * @param list<string> $vars
     */
    private static function segmentRegex(string $segment, array &$vars, bool &$literal): ?string
    {
        if ($segment === '') {
            return null;
        }
        if (preg_match_all('/<([a-z_]+)(\??)>/', $segment, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        $textVars = 0;
        foreach ($m as $match) {
            if (in_array($match[1][0], self::TEXT_VARS, true)) {
                ++$textVars;
            }
        }

        $out    = '';
        $cursor = 0;
        foreach ($m as $match) {
            [$whole, $offset] = $match[0];
            $name             = $match[1][0];
            $optional         = $match[2][0] === '?';
            if (in_array($name, $vars, true) || (!in_array($name, self::DIGIT_VARS, true) && !in_array($name, self::TEXT_VARS, true))) {
                return null;
            }
            $vars[] = $name;

            $before = substr($segment, $cursor, $offset - $cursor);
            if (str_contains($before, '<') || str_contains($before, '>') || str_contains($before, '?')) {
                return null;
            }

            $value = in_array($name, self::DIGIT_VARS, true)
                ? '\d' . ($optional ? '*' : '+')
                : ($textVars > 1 ? '[^/\-]' . ($optional ? '*' : '+') : '[^/]' . ($optional ? '*?' : '+?'));
            $group = '(?<' . $name . '>' . $value . ')';

            if ($optional && $before !== '' && in_array(substr($before, -1), ['-', '_'], true)) {
                // 可选变量连同它前面的一个分隔字符整体可省。
                $literal = $literal || self::hasWordChar(substr($before, 0, -1));
                $out .= preg_quote(substr($before, 0, -1), '#') . '(?:' . preg_quote(substr($before, -1), '#') . $group . ')?';
            } else {
                $literal = $literal || self::hasWordChar($before);
                $out .= preg_quote($before, '#') . $group;
            }
            $cursor = $offset + strlen($whole);
        }

        $rest = substr($segment, $cursor);
        if (str_contains($rest, '<') || str_contains($rest, '>') || str_contains($rest, '?')) {
            return null;
        }
        $literal = $literal || self::hasWordChar($rest);

        return $out . preg_quote($rest, '#');
    }

    /** 规则里「字面量」指字母或数字：只有分隔符的 `<id>-<sid>` 与只有变量的 `<id>` 一样会吞掉任意地址，拒绝。 */
    private static function hasWordChar(string $literal): bool
    {
        return preg_match('/[A-Za-z0-9]/', $literal) === 1;
    }
}
