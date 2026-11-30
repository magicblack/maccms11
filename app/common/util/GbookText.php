<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 留言板文本的写入转义与读出还原，照搬 v10 的结果（平滑迁移：v10 迁移来的行
 * 与 v11 新写入的行必须是同一种存储形态，前台模板才能照 v10 原样输出）。
 * 评论（任务包 PS D38）与留言用同一套 v10 函数（`Comment::saveData()` 同样
 * `htmlentities` + `mac_filter_xss` 入库、`mac_restore_htmlfilter` 读出），共用本类。
 *
 * - 前台留言 `content`/`name`：v10 `Gbook::saveData()`/`api\Gbook::submit()` 先
 *   `htmlentities()`（不带参数，编码取 `default_charset`=UTF-8，flags 取当前 PHP
 *   版本的内置默认值），再由 `common\model\Gbook::saveData()` 过 `mac_filter_xss()`
 *   入库，所以库里是「二次转义」形态。见 {@see self::encode()}、{@see self::filterXss()}。
 * - 后台回复 `reply`：只过 `mac_filter_xss()`（一次转义）。
 * - 读出：`common\model\Gbook::listData()` 对 `content`/`reply` 调
 *   `mac_restore_htmlfilter()`，见 {@see self::restore()}；`name` 不还原。
 */
final class GbookText
{
    /**
     * v10 前台留言写入的第一步：`htmlentities()`，参数与 v10 一致（不传 flags/编码）。
     */
    public static function encode(string $text): string
    {
        return htmlentities($text);
    }

    /**
     * v10 `mac_filter_xss()` 逐行移植：URL 形态只 `strip_tags`，其余
     * `htmlspecialchars(strip_tags(...), ENT_QUOTES)`，均 trim。
     */
    public static function filterXss(string $text): string
    {
        $trimmed = trim($text);
        if (!empty($trimmed)) {
            $isUrl = false;

            if (preg_match('/^(https?:\/\/|ftp:\/\/|\/\/|mac:)/i', $trimmed)) {
                $isUrl = true;
            } elseif (strpos($trimmed, '://') !== false) {
                $isUrl = true;
            } elseif (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9\-\.]*\.[a-zA-Z]{2,}(\/|\?|&|=|$)/', $trimmed)) {
                $isUrl = true;
            }

            if ($isUrl) {
                return trim(strip_tags($trimmed));
            }
        }

        return trim(htmlspecialchars(strip_tags($trimmed), ENT_QUOTES));
    }

    /**
     * v10 `mac_restore_htmlfilter()`：含 `&amp;`（不分大小写）才 `htmlspecialchars_decode`。
     *
     * ：在 v10 之上多一步——结果里若有原始 `<`，再整体转义一次（`double_encode=false`，已有实体不动）。
     * 正常入库形态（二次转义）解码后本来就没有原始 `<`，显示不变；但 {@see self::filterXss()} 的「URL 形态」分支只
     * `strip_tags` 不转义，`forStorage()` 后库里只剩 `htmlentities()` 一层，正文再含一个 `&`（入库为 `&amp;`）就会触发
     * 解码，把 `&lt;img onerror=…&gt;` 还原成可执行标签（游客可提交，前台 `|raw` / `innerHTML` 输出）。v10 原函数同样
     * 有这个洞，所以这里不照 v10。不解码的分支同样检查（库里本就含原始 `<` 的行，如绕过入库过滤的数据），
     * 所以调用方拿到的结果一律不含可执行标签；库里已有的这类行（含 v10 迁移数据）读出时一并失效。
     */
    public static function restore(string $text): string
    {
        if (stripos($text, '&amp;') !== false) {
            $text = htmlspecialchars_decode($text, ENT_QUOTES);
        }

        return str_contains($text, '<') ? htmlspecialchars($text, ENT_QUOTES, 'UTF-8', false) : $text;
    }

    /** 前台留言 content/name 的入库形态：`filterXss(htmlentities(x))`。 */
    public static function forStorage(string $text): string
    {
        return self::filterXss(self::encode($text));
    }

    /**
     * v10 `mac_em_replace()`（`common.php:1012-1015`）：`[em:数字]` 表情码转 `<img>`。
     * `MAC_PATH` 取站点根 `/`；模式与替换串逐字同 v10（含 `border=0/` 的写法）。
     * v10 只在 `api.php` 的评论输出里调用（`api\Comment::commentRowForApi()`），
     * 站内页面由模板过滤器调用。
     */
    public static function emReplace(string $text): string
    {
        return (string) preg_replace('/\[em:(\d{1,})?\]/', '<img src="/static/images/face/$1.gif" border=0/>', $text);
    }
}
