<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 站点统计代码的写入文法校验。
 *
 * v10 把站长贴的任意内容包成 `document.write('…')` 写进本地静态 JS（无校验的脚本注入口、违反无状态铁律）；
 * v11 存进 `site.analytics_code`、经公开配置下发，写入时只接受「统计片段文法」，其余一律拒绝。整个值只能由下列部分和它们之间的空白构成：
 *
 * 1. HTML 注释 `<!-- … -->`；
 * 2. `<script …>…</script>`：有 `src` 时必须是绝对 http(s) 或 `//`；脚本体不限（统计代码本体就是脚本）；
 * 3. `<noscript>…</noscript>`，里面只能是 `<img …>`、`<iframe …></iframe>` 与空白；
 * 4. 单独的 `<img …>`（统计像素）；
 * 5. 单独的 `<iframe …></iframe>`（标签之间只能是空白；隐藏 iframe 统计/挂件写法，v10 照存。外链脚本与内联脚本本来就放行，iframe 不多给能力）。
 *
 * `<img>`/`<iframe>` 的 `src` 必须是绝对 http(s) 或 `//`（不接受 `data:`、`javascript:`、相对路径），且都不得带 `on*=` 事件属性。
 * 通过校验的值由默认主题 `|raw` 输出，所以文法必须保守：宁可拒绝奇怪写法，让站长拆成标准片段。
 */
final class AnalyticsCode
{
    private const TAG_ATTR = '(?:[^>"\']|"[^"]*"|\'[^\']*\')*';

    private const ABS_URL = '#^\s*(?:https?:)?//\S#i';

    private const IFRAME = '/^<iframe\b(' . self::TAG_ATTR . ')>\s*<\/iframe\s*>/i';

    public static function isValid(string $code): bool
    {
        $length = strlen($code);
        $offset = 0;

        while ($offset < $length) {
            $rest = substr($code, $offset);

            if (preg_match('/^\s+/', $rest, $m) === 1) {
                $offset += strlen($m[0]);

                continue;
            }

            if (preg_match('/^<!--.*?-->/s', $rest, $m) === 1) {
                $offset += strlen($m[0]);

                continue;
            }

            if (preg_match('/^<script\b(' . self::TAG_ATTR . ')>.*?<\/script\s*>/is', $rest, $m) === 1) {
                if (!self::attributesOk($m[1])) {
                    return false;
                }
                $offset += strlen($m[0]);

                continue;
            }

            if (preg_match('/^<noscript\s*>(.*?)<\/noscript\s*>/is', $rest, $m) === 1) {
                if (!self::noscriptBodyOk($m[1])) {
                    return false;
                }
                $offset += strlen($m[0]);

                continue;
            }

            if (preg_match('/^<img\b(' . self::TAG_ATTR . ')>/i', $rest, $m) === 1
                || preg_match(self::IFRAME, $rest, $m)                       === 1) {
                if (!self::attributesOk($m[1])) {
                    return false;
                }
                $offset += strlen($m[0]);

                continue;
            }

            return false;
        }

        return true;
    }

    /** `<noscript>` 里只允许 `<img>`、`<iframe …></iframe>` 与空白。 */
    private static function noscriptBodyOk(string $body): bool
    {
        $offset = 0;
        $length = strlen($body);
        while ($offset < $length) {
            $rest = substr($body, $offset);

            if (preg_match('/^\s+/', $rest, $m) === 1) {
                $offset += strlen($m[0]);

                continue;
            }

            if (preg_match('/^<img\b(' . self::TAG_ATTR . ')>/i', $rest, $m) === 1
                || preg_match(self::IFRAME, $rest, $m)                       === 1) {
                if (!self::attributesOk($m[1])) {
                    return false;
                }
                $offset += strlen($m[0]);

                continue;
            }

            return false;
        }

        return true;
    }

    /** 没有 `src` 放行（内联脚本）；有就必须是绝对 http(s) 或 `//`；任何 `on*=` 事件属性都拒绝。 */
    private static function attributesOk(string $attributes): bool
    {
        if (preg_match('/(?:^|[\s"\'\/])on[a-z]+\s*=/i', $attributes) === 1) {
            return false;
        }

        if (preg_match_all('/(?:^|[\s"\'\/])src\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attributes, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $url = ($match[1] ?? '') !== '' ? $match[1] : (($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? ''));
                if (preg_match(self::ABS_URL, $url) !== 1) {
                    return false;
                }
            }
        }

        return true;
    }
}
