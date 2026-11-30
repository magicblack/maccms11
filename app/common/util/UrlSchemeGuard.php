<?php

declare(strict_types=1);

namespace app\common\util;

use Normalizer;

/**
 * url 字段的协议（scheme）白名单判定——影片播放/下载地址
 * （`VodService::normalizeSourceList()`）与站内其它裸 url 字段
 * （`reurl`/`pwd_url`/`pwd_play_url`/`pwd_down_url`）共用同一套工具，
 * 参照 `FormatCharGuard` 的写法：本类只做纯判定（不抛异常），由调用方
 * 决定命中时的错误码。
 *
 * 独立审核 QA 修复 P1：不带协议头的值（解析型播放器视频 id、`//host/path`
 * 协议相对地址、相对路径等）一律放行；带协议头时 scheme 小写后必须落在
 * 调用方传入的白名单内，否则判定为不允许——用来拦截 `javascript:`/
 * `data:`/`vbscript:`/`file:` 等危险协议。
 *
 * 独立审核 QA 修复第二轮 P1：第一版判定直接用原始字符串做正则匹配，被
 * 三种编码变体绕过——`javascript&#58;alert(1)`（HTML 实体）、
 * `javascript%3Aalert(1)`（百分号编码）、`javascript：alert(1)`
 * （全角冒号 U+FF1A，浏览器/部分 URL 解析器会把它当西文冒号处理）都能
 * 通过判定。判定前先对值做「归一化」：
 * - 手工解码 `&#(\d+);?`/`&#[xX]([0-9a-fA-F]+);?`（见下方针对性复核
 *   P1-a 的补充说明）；
 * - `html_entity_decode(ENT_QUOTES|ENT_HTML5, 'UTF-8')` 解出
 *   `&#58;`/`&#x3a;`/`&colon;` 这类字符引用；
 * - `rawurldecode()` 解出 `%3A` 这类百分号编码，也顺带处理了双重编码
 *   `%253A`（第一轮 urldecode 出 `%3A`，第二轮再解出 `:`）；
 * - 上面三步循环做，直到结果不再变化或达到 3 次上限（防止刻意构造的
 *   超长编码链拖慢请求，3 次足够盖住两三层编码嵌套）；
 * - 做 Unicode 兼容分解+规范组合（`Normalizer::FORM_KC`），把全角冒号
 *   `U+FF1A`、全角字母（`ｊａｖａｓｃｒｉｐｔ`）等兼容字符一并折叠成
 *   对应的半角/标准形态；
 * - 去掉归一化结果的前导空白（拦 ` javascript:` 这种带空白的变体），
 *   再按原来的「带协议头」正则判断。
 *
 * 独立审核 QA 修复针对性复核 P1-a：第二轮判定用 `html_entity_decode()`
 * 解字符引用，要求分号结尾（`&#58;`），但 HTML5 的字符引用解析规则允许
 * 数字字符引用省略结尾分号（浏览器仍会把 `&#58alert(1)` 解成
 * `:alert(1)`），`javascript&#58alert(1)`/`javascript&#x3aalert(1)` 这类
 * 缺分号写法能绕过——本类在每轮 `html_entity_decode()` 之前先手工解码
 * `&#(\d+);?`/`&#[xX]([0-9a-fA-F]+);?`（分号可选），命中非法/越界码点
 * （超出 Unicode 范围、落在代理区）时原样保留，不强行解码。
 *
 * 判定只影响「是否允许保存」，入库/落库的值仍然是调用方传入的原始
 * 字符串（不做任何改写）——归一化结果只在本类内部用于判定，绝不回传。
 * 因此这些字段哪怕通过了协议判定，前台渲染时仍必须做常规的 HTML 转义
 * 输出（不能假设「协议合法 = 值本身安全」，参数部分仍可能含引号、尖括
 * 号等需要转义的字符）。
 */
final class UrlSchemeGuard
{
    /** 播放地址协议白名单（`VodService::normalizeSourceList()` 的 play_sources）。 */
    public const PLAY_URL_SCHEMES = ['http', 'https', 'rtmp', 'rtmps', 'rtsp'];

    /** 下载地址协议白名单（`VodService::normalizeSourceList()` 的 down_sources）。 */
    public const DOWN_URL_SCHEMES = ['http', 'https', 'ftp', 'magnet', 'ed2k', 'thunder'];

    /**
     * 通用裸 url 字段协议白名单（`reurl`/`pwd_url`/`pwd_play_url`/
     * `pwd_down_url`）——这些字段语义上就是普通网页地址，不像播放/下载
     * 地址那样需要 `rtmp`/`magnet` 等特殊协议。
     */
    public const GENERIC_URL_SCHEMES = ['http', 'https'];

    /**
     * 图片字段（`pic`/`pic_thumb`/`pic_slide`/`logo`）协议白名单：通用的 http/https 之外再认 v10 的 `mac:`。
     * `mac:` 是 v10 存库占位协议（`common/model/Upload.php:35` 上传驱动结果、v10 迁来的内容都是这个形态），输出时按
     * `upload.protocol` 换成 http/https（`ImageProtocol`），不会原样进 `<img src>`。
     */
    public const IMAGE_URL_SCHEMES = ['http', 'https', 'mac'];

    private const MAX_DECODE_ROUNDS = 3;

    private const SCHEME_PATTERN = '/^([A-Za-z][A-Za-z0-9+.-]*):/';

    /**
     * @param array<int, string> $allowedSchemes 小写 scheme 白名单，见本类的
     *        `*_SCHEMES` 常量
     */
    public static function isAllowedScheme(string $url, array $allowedSchemes): bool
    {
        $normalized = self::normalizeForJudgement($url);

        if (preg_match(self::SCHEME_PATTERN, $normalized, $matches) !== 1) {
            return true;
        }

        return in_array(strtolower($matches[1]), $allowedSchemes, true);
    }

    /**
     * 仅用于协议判定的归一化结果，不用于落库（调用方必须继续使用原始
     * `$url`）。
     */
    private static function normalizeForJudgement(string $url): string
    {
        $current = $url;
        for ($round = 0; $round < self::MAX_DECODE_ROUNDS; $round++) {
            $decoded = rawurldecode(html_entity_decode(self::decodeNumericCharRefs($current), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($decoded === $current) {
                break;
            }
            $current = $decoded;
        }

        return ltrim(self::foldCompatibilityForms($current));
    }

    /**
     * 针对性复核 P1-a：手工解码分号可省略的数字字符引用
     * （`&#58` / `&#x3a`，HTML5 规则允许省略结尾分号，`html_entity_decode()`
     * 只认带分号的形态），命中非法/越界码点（非数字、超出 Unicode 范围、
     * 落在代理区 `U+D800-U+DFFF`）时原样保留，不强行解码。
     *
     * 带分号的形态边界明确（`;` 之前的数字/十六进制位就是完整的引用），
     * 直接按全部捕获到的位数解码。不带分号的形态天然有歧义——HTML5 规则
     * 会贪婪消费后面所有能构成数字/十六进制位的字符，这会把实体后紧跟的
     * 普通文本一并吞掉（例如 `&#x3aalert(1)` 里 "alert" 开头的 `a` 也是
     * 合法十六进制位，贪婪匹配会把 `3aa` 当成一个码点，吞掉一个 `a`）。
     * 出于安全判定的保守考虑：不带分号时只信任能表示常见 ASCII/控制字符
     * 的前缀位数（十六进制 2 位、十进制 3 位，够表示 0-255，覆盖冒号等
     * 分隔符），前导 `0` 不计入位数，多出来的位数原样退回输出、拼在解码
     * 结果后面，不当作实体的一部分丢弃。
     */
    private static function decodeNumericCharRefs(string $s): string
    {
        return (string) preg_replace_callback(
            '/&#(?:([0-9]+)|[xX]([0-9a-fA-F]+))(;?)/',
            static function (array $m): string {
                $isHex    = $m[2] !== '';
                $digits   = $isHex ? $m[2] : $m[1];
                $trailing = '';

                if ($m[3] === '') {
                    // 没有分号：只信任前导 0 之外、最多 2（十六进制）/3（十进制）
                    // 位有效数字，多出来的位数当普通文本退回。
                    $significant = ltrim($digits, '0');
                    $maxSigLen   = $isHex ? 2 : 3;
                    if (strlen($significant) > $maxSigLen) {
                        $keepLen  = (strlen($digits) - strlen($significant)) + $maxSigLen;
                        $trailing = substr($digits, $keepLen);
                        $digits   = substr($digits, 0, $keepLen);
                    }
                }

                $codepoint = (int) ($isHex ? hexdec($digits) : $digits);
                if ($codepoint <= 0 || $codepoint > 0x10FFFF || ($codepoint >= 0xD800 && $codepoint <= 0xDFFF)) {
                    return $m[0];
                }

                return mb_chr($codepoint, 'UTF-8') . $trailing;
            },
            $s
        );
    }

    /**
     * 针对性复核 P1-a（顺带处理，原记为 P3）：全角冒号/全角字母等
     * Unicode 兼容字符折叠成半角/标准形态——`Normalizer::FORM_KC`
     * （兼容分解 + 规范组合）能一次性覆盖全角冒号 `U+FF1A` 与全角字母
     * `ｊａｖａｓｃｒｉｐｔ`；intl 扩展不可用时退回 `mb_convert_kana()`。
     */
    private static function foldCompatibilityForms(string $s): string
    {
        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($s, Normalizer::FORM_KC);
            if ($normalized !== false) {
                return $normalized;
            }
        }

        return mb_convert_kana($s, 'a');
    }
}
