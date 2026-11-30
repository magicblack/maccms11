<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * v10 静态生成路径（`maccms.php` 的 `path.<页型>`，`view.<页型>=2`、播放/下载 `>=2` 时生效）的解析、匹配与生成。
 *
 * 照 v10 `mac_url()`（`application/common.php:2633-3418`）：路径以 `/` 结尾时补 `index`；带分页的页型追加
 * `page_sp + 页码`；占位符替换后，以 `/index` 结尾的去掉 `index`（输出目录形态 `/vodhtml/1/`），其余整条路径不含 `.` 的补
 * `.` + `path.suffix`。播放/下载/漫画章节：`view=2` 为 `路径.后缀?id-sid-nid`，`view=3` 为 `路径 + sp + sid + sp + nid`，
 * `view=4` 为 `路径 + sp + sid + sp + 1.后缀?id-sid-nid`。静态文件由 v10 生成到磁盘，Web 服务器对目录形态返回其中的
 * `index.<后缀>`，所以目录形态、文件形态都要认。
 *
 * 配置项形如 `页型键 => 路径`，播放类写成 `页型键@view => 路径`，写入与读取都过 {@see parseEntry()}。匹配是纯字符串加锚定正则，
 * 不 eval；路径超过 {@see MAX_PATH} 字节不匹配。
 */
final class LegacyStaticPath
{
    public const MAX_PATH = 512;

    /** 页型键 => 类别（v10 `view`/`path` 的键名）。 */
    public const KEYS = [
        'index'          => 'fixed',
        'map'            => 'fixed',
        'label'          => 'label',
        'vod_type'       => 'type',
        'art_type'       => 'type',
        'actor_type'     => 'type',
        'website_type'   => 'type',
        'topic_index'    => 'list',
        'actor_index'    => 'list',
        'role_index'     => 'list',
        'plot_index'     => 'list',
        'website_index'  => 'list',
        'vod_detail'     => 'detail',
        'art_detail'     => 'detail',
        'manga_detail'   => 'detail',
        'actor_detail'   => 'detail',
        'role_detail'    => 'detail',
        'topic_detail'   => 'detail',
        'website_detail' => 'detail',
        'plot_detail'    => 'detail',
        'vod_role'       => 'detail',
        'vod_plot'       => 'detail',
        'vod_play'       => 'episode',
        'vod_down'       => 'episode',
        'manga_play'     => 'episode',
    ];

    /** v10 `mac_url()` 里追加 `page_sp + 页码` 的页型。 */
    public const PAGED = [
        'vod_type', 'art_type', 'actor_type', 'website_type', 'topic_index', 'actor_index', 'role_index', 'plot_index', 'website_index',
        'art_detail', 'plot_detail', 'vod_plot',
    ];

    /** 占位符 => 取值正则。`id`/`en`/`md5`/`sid`/`nid`/`file` 必有值；其余在 v10 里可能替换成空串（顶级分类没有父分类等）。 */
    private const PLACEHOLDERS = [
        'id'       => '\d+',
        'en'       => '[A-Za-z0-9_\-]+',
        'md5'      => '[0-9a-f]{32}',
        'sid'      => '\d+',
        'nid'      => '\d+',
        'file'     => '[A-Za-z0-9_\-]+',
        'page'     => '\d*',
        'type_id'  => '\d*',
        'type_pid' => '\d*',
        'type_en'  => '[A-Za-z0-9_\-]*',
        'type_pen' => '[A-Za-z0-9_\-]*',
        'year'     => '\d*',
        'month'    => '\d{0,2}',
        'day'      => '\d{0,2}',
    ];

    private function __construct()
    {
    }

    /**
     * 解析一项 `页型键[@view] => 路径`。不合法返回 `null`。
     *
     * @return array{key: string, view: int, path: string}|null `path` 已去掉前导 `/`、以 `/` 结尾的已补 `index`
     */
    public static function parseEntry(string $line): ?array
    {
        if (substr_count($line, '=>') !== 1) {
            return null;
        }
        [$head, $path] = array_map('trim', explode('=>', $line));
        $view          = 2;
        if (str_contains($head, '@')) {
            [$head, $rawView] = explode('@', $head, 2);
            if (!in_array($rawView, ['2', '3', '4'], true)) {
                return null;
            }
            $view = (int) $rawView;
        }
        if (!isset(self::KEYS[$head]) || (self::KEYS[$head] !== 'episode' && $view !== 2)) {
            return null;
        }

        $path = ltrim($path, '/');
        if ($path === '' || strlen($path) > 200 || preg_match('#\A[A-Za-z0-9_.\-/{}]+\z#', $path) !== 1 || str_contains($path, '..') || str_contains($path, '//')) {
            return null;
        }
        if (preg_match_all('/\{([^{}]*)\}/', $path, $m) > 0) {
            foreach ($m[1] as $name) {
                if (!isset(self::PLACEHOLDERS[$name])) {
                    return null;
                }
            }
        }
        $rest = (string) preg_replace('/\{[a-z0-9_]+\}/', '', $path);
        if (str_contains($rest, '{') || str_contains($rest, '}')) {
            return null;
        }
        if (str_ends_with($path, '/')) {
            $path .= 'index';
        }

        return ['key' => $head, 'view' => $view, 'path' => $path];
    }

    /**
     * 用一项匹配请求路径（无前导 `/`）。命中返回占位符取值、页码与集数，否则 `null`。
     *
     * @param array{key: string, view: int, path: string} $entry
     * @param string                                       $query 原始查询串（播放类 `view=2/4` 的 `id-sid-nid`）
     *
     * @return array{vars: array<string, string>, page: ?int, sid: ?int, nid: ?int}|null
     */
    public static function match(array $entry, string $path, string $sp, string $suffix, string $query = ''): ?array
    {
        $path = ltrim($path, '/');
        if ($path === '' || strlen($path) > self::MAX_PATH) {
            return null;
        }

        foreach (self::regexes($entry, $sp, $suffix) as $regex) {
            if (preg_match($regex, $path, $m) !== 1) {
                continue;
            }
            $vars = [];
            foreach (array_keys(self::PLACEHOLDERS) as $name) {
                if (isset($m[$name]) && $m[$name] !== '') {
                    $vars[$name] = $m[$name];
                }
            }
            $page = isset($m['__page']) && $m['__page'] !== '' ? (int) $m['__page'] : null;
            $sid  = isset($m['__sid']) ? (int) $m['__sid'] : (isset($vars['sid']) ? (int) $vars['sid'] : null);
            $nid  = isset($m['__nid']) ? (int) $m['__nid'] : (isset($vars['nid']) ? (int) $vars['nid'] : null);
            if (self::KEYS[$entry['key']] === 'episode' && in_array($entry['view'], [2, 4], true)) {
                // 集数在查询串 `?id-sid-nid` 里；没有查询串时（目录形态直接打开）给第 1 组第 1 集。
                if (preg_match('/\A\d+-(\d+)-(\d+)\z/', $query, $q) === 1) {
                    [$sid, $nid] = [(int) $q[1], (int) $q[2]];
                } else {
                    $sid ??= 1;
                    $nid = 1;
                }
            }

            return ['vars' => $vars, 'page' => $page, 'sid' => $sid, 'nid' => $nid];
        }

        return null;
    }

    /**
     * 照 v10 `mac_url()` 生成地址（v10 兼容模板的地址函数用）。`$values` 缺的占位符替换成空串；`$page` 为空串或 `1` 时不带页码，
     * 可以是 `PAGELINK`（分页占位，`mac_url_page()` 再替换）。
     *
     * @param array{key: string, view: int, path: string} $entry
     * @param array<string, int|string>                    $values
     */
    public static function build(array $entry, array $values, string $sp, string $suffix, string $page = '', int $sid = 1, int $nid = 1): string
    {
        $path = $entry['path'];
        $view = $entry['view'];
        if (self::KEYS[$entry['key']] === 'episode') {
            $path = match ($view) {
                3       => $path . $sp . $sid . $sp . $nid,
                4       => $path . $sp . $sid . $sp . '1.' . $suffix . '?' . ($values['id'] ?? '') . '-' . $sid . '-' . $nid,
                default => $path . '.' . $suffix . '?' . ($values['id'] ?? '') . '-' . $sid . '-' . $nid,
            };
        } elseif ($page !== '' && $page !== '1' && in_array($entry['key'], self::PAGED, true)) {
            $path .= $sp . $page;
        }

        $values += ['sid' => $sid, 'nid' => $nid];
        $path = (string) preg_replace_callback('/\{([a-z0-9_]+)\}/', static fn (array $m): string => (string) ($values[$m[1]] ?? ''), $path);
        $path = str_replace('//', '/', $path);
        if (str_ends_with($path, '/index')) {
            $path = substr($path, 0, -5);
        } elseif (!str_contains($path, '.')) {
            $path .= '.' . $suffix;
        }

        return '/' . ltrim($path, '/');
    }

    /**
     * 一项可识别的全部形态（分页形态在前：`{en}` 这类宽占位符在主形态里也能吞下 `_2`，先试分页才取对页码）。
     *
     * @param array{key: string, view: int, path: string} $entry
     *
     * @return list<string>
     */
    private static function regexes(array $entry, string $sp, string $suffix): array
    {
        $path    = $entry['path'];
        $hasDot  = str_contains($path, '.');
        $suffixR = '\.' . preg_quote($suffix, '#');
        $spR     = preg_quote($sp, '#');
        $body    = self::bodyRegex($path);
        $out     = [];

        if (self::KEYS[$entry['key']] === 'episode') {
            $out[] = match ($entry['view']) {
                3       => $body . $spR . '(?<__sid>\d+)' . $spR . '(?<__nid>\d+)' . ($hasDot ? '' : $suffixR),
                4       => $body . $spR . '(?<__sid>\d+)' . $spR . '1' . $suffixR,
                default => $body . $suffixR,
            };
            if ($entry['view'] !== 3 && str_ends_with($path, '/index')) {
                $out[] = self::bodyRegex(substr($path, 0, -6)) . '/?';
            }
        } else {
            if (in_array($entry['key'], self::PAGED, true)) {
                $out[] = $body . $spR . '(?<__page>\d+)' . ($hasDot ? '' : $suffixR);
            }
            if (str_ends_with($path, '/index')) {
                $out[] = self::bodyRegex(substr($path, 0, -6)) . '/?';
                $out[] = $body . $suffixR;
            } else {
                $out[] = $body . ($hasDot ? '' : $suffixR);
            }
        }

        return array_map(static fn (string $r): string => '#\A' . $r . '\z#u', $out);
    }

    /** 路径 → 正则：字面量转义，占位符换成命名分组；同名占位符第二次出现用反向引用。 */
    private static function bodyRegex(string $path): string
    {
        $seen  = [];
        $parts = preg_split('/(\{[a-z0-9_]+\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $out   = '';
        foreach ($parts as $part) {
            if (preg_match('/\A\{([a-z0-9_]+)\}\z/', $part, $m) === 1 && isset(self::PLACEHOLDERS[$m[1]])) {
                $name = $m[1];
                $out .= isset($seen[$name]) ? '(?P=' . $name . ')' : '(?<' . $name . '>' . self::PLACEHOLDERS[$name] . ')';
                $seen[$name] = true;
            } else {
                $out .= preg_quote($part, '#');
            }
        }

        return $out;
    }
}
