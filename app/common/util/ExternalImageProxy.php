<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 外链图片的代理前缀（，对齐总表 P2-5；v10 `application/common.php:2461-2489` `mac_url_img()` 的最后一个分支与
 * `:2558-2578` `mac_url_content_img()`）。站内没有本地化的外链图，只要地址匹配 `upload.img_key` 正则（v10 出厂 `baidu|douban|tvmao`），
 * 输出时就给地址加上 `upload.img_api`（v10 出厂 `/img.php?url=`，指向站长自己部署的防盗链代理）。只在**输出**时生效，与采集无关；
 * v11 不提供代理端点，由站长的网关 / CDN 提供。
 *
 * 前台图片地址输出的三处（Twig `img_url` / `content_img_url`、旧入口 `LegacyApiSupport::imageUrl()`）共用本类，不各写一份。
 *
 * 与 v10 的差异（偏离类别 2「安全」/ 3「v10 明显缺陷」，不改变正常输入的结果）：
 * 1. `img_key` 是站长输入的正则，v10 直接拼进 `preg_match('/…/')`，非法正则会在每次输出图片时报错、嵌套量词可被用来做 ReDoS。
 *    这里保存时校验（{@see self::isValidKey()}：长度、编译、拒绝嵌套量词），匹配时编译失败或 PCRE 报错一律当作不匹配、不加前缀。
 * 2. v10 `mac_url_content_img()` 对同一个地址出现多次的正文会重复加前缀（`str_replace` 逐个匹配结果替换整篇正文）；这里按 `<img>` 标签
 *    逐个替换，且地址已经以 `img_api` 开头时不再加。
 * 3. 正文里只对绝对地址（`http` / `//` / `/` 开头）加前缀，与 `mac_url_img()` 同口径；v10 正文处理对相对路径也会加，但那类地址是本站图片，
 *    加代理前缀没有意义。
 */
final class ExternalImageProxy
{
    /** `img_key` / `img_api` 的长度上限（也是 ReDoS 面的上限）。 */
    public const MAX_LENGTH = 200;

    private function __construct()
    {
    }

    /**
     * `mac_url_img()` 的末尾分支：仅对 `http` / `//` / `/` 开头的绝对地址，`img_key` 非空且匹配时加 `img_api` 前缀。
     */
    public static function apply(string $url, string $imgKey, string $imgApi): string
    {
        if ($imgKey === '' || !self::isAbsolute($url)) {
            return $url;
        }

        // `img_api` 为空串时 `str_starts_with` 恒真，等价于「不加前缀」。
        if (str_starts_with($url, $imgApi) || !self::matches($imgKey, $url)) {
            return $url;
        }

        return $imgApi . $url;
    }

    /**
     * `mac_url_content_img()`：正文里每个 `<img src>` 的地址按 {@see self::apply()} 同一规则处理。
     */
    public static function applyToContent(string $html, string $imgKey, string $imgApi): string
    {
        if ($imgKey === '') {
            return $html;
        }

        return (string) preg_replace_callback(
            '/(<img\b[^>]*?\bsrc\s*=\s*[\'"]?)([^\s\'">]+)/i',
            static fn (array $m): string => $m[1] . self::apply($m[2], $imgKey, $imgApi),
            $html,
        );
    }

    /**
     * 保存 `img_key` 时的校验：空串合法（= 关闭）；非空要求长度 ≤ {@see self::MAX_LENGTH}、能编译、没有嵌套量词（`(a+)+` `(.*)*` 一类，
     * 灾难性回溯的典型形状）。
     */
    public static function isValidKey(string $key): bool
    {
        if ($key === '') {
            return true;
        }
        if (strlen($key) > self::MAX_LENGTH) {
            return false;
        }
        if (preg_match('/\((?:[^()\\\\]|\\\\.)*[+*}](?:[^()\\\\]|\\\\.)*\)[+*{?]/', $key) === 1) {
            return false;
        }

        return @preg_match(self::delimit($key), '') !== false;
    }

    /**
     * 保存 `img_api` 时的校验：空串合法（= 不加前缀）；非空只允许以 `/` 或 `http://` / `https://` 开头，且不含空白、引号、尖括号等
     * 会破坏 HTML 属性的字符（拒绝 `javascript:` 一类协议）。
     */
    public static function isValidApi(string $api): bool
    {
        if ($api === '') {
            return true;
        }
        if (strlen($api) > self::MAX_LENGTH || preg_match('/[\s"\'<>\\\\\x00-\x1f\x7f]/', $api) === 1) {
            return false;
        }

        return str_starts_with($api, '/') || str_starts_with($api, 'http://') || str_starts_with($api, 'https://');
    }

    private static function isAbsolute(string $url): bool
    {
        return str_starts_with($url, 'http') || str_starts_with($url, '/'); // '//' 开头的协议相对地址已含在 '/' 里
    }

    private static function matches(string $key, string $url): bool
    {
        return @preg_match(self::delimit($key), $url) === 1;
    }

    /** v10 是 `'/' . $key . '/'`；站长的正则里出现 `/` 会让它失效，这里换成 `~` 并转义键里的 `~`，语义其余不变。 */
    private static function delimit(string $key): string
    {
        return '~' . str_replace('~', '\\~', $key) . '~';
    }
}
