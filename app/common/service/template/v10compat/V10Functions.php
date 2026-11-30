<?php

declare(strict_types=1);

namespace app\common\service\template\v10compat;

use app\common\service\ConfigService;

/**
 * v10 `application/common.php` 里与数据库、配置无关的模板函数，逐个照抄。唯一读配置的是分页分隔符 {@see pageSp()}。
 */
final class V10Functions
{
    /** v10 出厂 `path.page_sp`（`application/extra/maccms.php:699`）。 */
    public const PAGE_SP = '_';

    private function __construct()
    {
    }

    public static function str(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    /**
     * `mac_page_param()`（`common.php:1017`）。
     *
     * @return array<string, mixed>
     */
    public static function pageParam(int $total, int $size, int $current, string $url, int $half = 5): array
    {
        if ($total === 0) {
            return ['record_total' => 0];
        }
        if ($half === 0) {
            $half = 5;
        }
        $size      = max(1, $size);
        $pageTotal = (int) ceil($total / $size);
        $prev      = max(1, $current - 1);
        $next      = min($pageTotal, $current + 1);
        $nums      = [];
        if ($pageTotal <= $half) {
            for ($i = 1; $i <= $pageTotal; $i++) {
                $nums[$i] = $i;
            }
        } else {
            $left  = (int) floor($half / 2);
            $right = $pageTotal - $half;
            if ($current <= $left) {
                for ($i = 1; $i <= $half; $i++) {
                    $nums[$i] = $i;
                }
            } elseif ($current > $right) {
                for ($i = $right; $i <= $pageTotal; $i++) {
                    $nums[$i] = $i;
                }
            } else {
                for ($i = $current - $left; $i <= $current + $left; $i++) {
                    $nums[$i] = $i;
                }
            }
        }

        return [
            'record_total' => $total,
            'page_current' => $current,
            'page_total'   => $pageTotal,
            'page_sp'      => self::pageSp(),
            'page_prev'    => $prev,
            'page_next'    => $next,
            'page_num'     => $nums,
            'page_num_min' => $nums !== [] ? min($nums) : 1,
            'page_num_max' => $nums !== [] ? max($nums) : 1,
            'page_url'     => $url,
        ];
    }

    /**
     * `mac_list_to_tree()`（`common.php:942`）。
     *
     * @param array<int, array<string, mixed>> $list
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listToTree(array $list, string $pk = 'id', string $pid = 'pid', string $child = 'child', int $root = 0): array
    {
        $byId = [];
        foreach ($list as $row) {
            $byId[(int) $row[$pk]] = $row;
        }
        $children = [];
        foreach ($list as $row) {
            $children[(int) $row[$pid]][] = (int) $row[$pk];
        }
        $build = static function (int $id) use (&$build, $byId, $children, $child): array {
            $node = $byId[$id];
            foreach ($children[$id] ?? [] as $cid) {
                $node[$child][] = $build($cid);
            }

            return $node;
        };
        $tree = [];
        foreach ($list as $row) {
            $parent = (int) $row[$pid];
            if ($parent === $root) {
                $tree[] = $build((int) $row[$pk]);
            }
        }

        return $tree;
    }

    /**
     * `mac_substring()`（`common.php:1160`）：按 UTF-8 字符截取，四字节字符输出一个空格（v10 只认 1～3 字节）。
     */
    public static function substring(mixed $str, mixed $length, mixed $start = 0): string
    {
        $str    = self::str($str);
        $length = (int) $length;
        $start  = (int) $start;
        $len    = strlen($str);
        $r      = [];
        $n      = 0;
        $m      = 0;
        for ($i = 0; $i < $len; $i++) {
            $ord = ord($str[$i]);
            if ($n < $start) {
                if ($ord >= 0xE0 && $ord < 0xF0) {
                    $i += 2;
                } elseif ($ord >= 0xC0 && $ord < 0xE0) {
                    $i += 1;
                }
                $n++;
                continue;
            }
            if ($ord < 0x80) {
                $r[] = $str[$i];
            } elseif ($ord >= 0xC0 && $ord < 0xE0) {
                $r[] = substr($str, $i, 2);
                $i += 1;
            } elseif ($ord >= 0xE0 && $ord < 0xF0) {
                $r[] = substr($str, $i, 3);
                $i += 2;
            } else {
                $r[] = ' ';
            }
            if (++$m >= $length) {
                break;
            }
        }

        return implode('', $r);
    }

    /** `mac_default()`：PHP `empty()` 为真时取默认值。 */
    public static function defaultValue(mixed $s, mixed $def = ''): mixed
    {
        return self::isEmpty($s) ? $def : $s;
    }

    /** PHP `empty()`。 */
    public static function isEmpty(mixed $v): bool
    {
        return $v === null || $v === false || $v === '' || $v === '0' || $v === 0 || $v === 0.0 || $v === [] || ($v instanceof \Countable && count($v) === 0);
    }

    public static function filterHtml(mixed $str): string
    {
        return strip_tags(self::str($str));
    }

    /**
     * `mac_day()`（`common.php:655`）：今天的日期在 `$f='color'` 时包一层 `<font>`（返回 HTML）。
     */
    public static function day(mixed $t, mixed $f = '', mixed $c = '#FF0000'): string
    {
        if (self::isEmpty($t)) {
            return '';
        }
        $t = is_numeric($t) ? date('Y-m-d H:i:s', (int) $t) : self::str($t);
        if ($f === 'color' && strpos(',' . $t, date('Y-m-d')) > 0) {
            return '<font color="' . htmlspecialchars(self::str($c), ENT_QUOTES) . '">' . htmlspecialchars($t, ENT_QUOTES) . '</font>';
        }

        return htmlspecialchars($t, ENT_QUOTES);
    }

    /**
     * `mac_friend_date()`（`common.php:668`），`switch ($d)` 的「比较真值」写法照抄。
     */
    public static function friendDate(mixed $time, string $lang): string|false
    {
        if (self::isEmpty($time)) {
            return false;
        }
        $time = (int) $time;
        $l    = static fn (string $k): string => V10LangPack::get($k, $lang);
        $d    = time() - $time;
        $ld   = $time  - (int) mktime(0, 0, 0, 0, 0, (int) date('Y'));
        $md   = $time  - (int) mktime(0, 0, 0, (int) date('m'), 0, (int) date('Y'));
        $byd  = $time  - (int) mktime(0, 0, 0, (int) date('m'), (int) date('d') - 2, (int) date('Y'));
        $yd   = $time  - (int) mktime(0, 0, 0, (int) date('m'), (int) date('d') - 1, (int) date('Y'));
        $dd   = $time  - (int) mktime(0, 0, 0, (int) date('m'), (int) date('d'), (int) date('Y'));
        $td   = $time  - (int) mktime(0, 0, 0, (int) date('m'), (int) date('d') + 1, (int) date('Y'));
        $atd  = $time  - (int) mktime(0, 0, 0, (int) date('m'), (int) date('d') + 2, (int) date('Y'));
        if ($d === 0) {
            return $l('just');
        }

        // v10 `switch ($d) { case $d < $atd: … }`：拿 $d 与每个布尔值做宽松比较，逐条照抄。
        $cases = [
            [$d < $atd, static fn (): string => date('Y' . $l('year') . 'm' . $l('month') . 'd' . $l('day'), $time)],
            [$d < $td, static fn (): string => $l('day_after_tomorrow') . date('H:i', $time)],
            [$d < 0, static fn (): string => $l('tomorrow') . date('H:i', $time)],
            [$d < 60, static fn (): string => $d . $l('seconds_ago')],
            [$d < 3600, static fn (): string => floor($d / 60) . $l('minutes_ago')],
            [$d < $dd, static fn (): string => floor($d / 3600) . $l('hours_ago')],
            [$d < $yd, static fn (): string => $l('yesterday') . date('H:i', $time)],
            [$d < $byd, static fn (): string => $l('day_before_yesterday') . date('H:i', $time)],
            [$d < $md, static fn (): string => date('m' . $l('month') . 'd' . $l('day') . ' H:i', $time)],
            [$d < $ld, static fn (): string => date('m' . $l('month') . 'd' . $l('day'), $time)],
        ];
        foreach ($cases as [$cond, $fn]) {
            if ($d == $cond) {
                return $fn();
            }
        }

        return date('Y' . $l('year') . 'm' . $l('month') . 'd' . $l('day'), $time);
    }

    /**
     * `mac_em_replace()`（`common.php:1012`）：`[em:12]` → 表情图（返回 HTML；表情编号只认数字，其余文本转义后输出）。
     */
    public static function emReplace(mixed $s): string
    {
        return (string) preg_replace('/\[em:(\d{1,})?\]/', '<img src="/static/images/face/$1.gif" border=0/>', htmlspecialchars(self::str($s), ENT_QUOTES));
    }

    /**
     * v10 `MAC_PAGE_SP`（= `path.page_sp`， 迁入 `legacy.static_page_sp`）；取不到配置时用出厂 `_`。
     */
    public static function pageSp(): string
    {
        try {
            $sp = (string) (app(ConfigService::class)->get('legacy')['static_page_sp'] ?? self::PAGE_SP);
        } catch (\Throwable) {
            // 纯函数用例里没有库与缓存，按出厂值。
            $sp = self::PAGE_SP;
        }

        return $sp === '' ? self::PAGE_SP : $sp;
    }

    /** `mac_url_page()`（`common.php:3420`）。 */
    public static function urlPage(mixed $url, mixed $num): string
    {
        $url = self::str($url);
        $num = (int) $num;
        $sp  = self::pageSp();
        $url = str_replace($sp . 'PAGELINK', $num > 1 ? $sp . $num : '', $url);

        return str_replace('PAGELINK', (string) $num, $url);
    }
}
