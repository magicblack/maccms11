<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 主题前台语言包（`public/theme/default/asset/language/strings_<包>.properties`）的服务端只读取值。
 *
 * 浏览器里由 `lang-switch.js` + jquery.i18n.properties 加载同一批文件；这里给 `<title>` 这类不能靠 `data-lang` 替换的位置在服务端出译文。
 * 包名映射与 `lang-switch.js` 的 `PACK` 一致：繁体先读 `strings_zh` 兜底再叠加 `strings_zh_TW`（同 jquery.i18n.properties 的五位语言码）。
 * 只读主题包文件，不写本地磁盘（无状态）；同一进程内按文件路径缓存解析结果。
 */
final class ThemeLangPack
{
    /** 页面语言 => 依次叠加的包名。 */
    private const PACKS = [
        'zh-Hans' => ['zh'],
        'zh-Hant' => ['zh', 'zh_TW'],
        'en'      => ['en'],
        'ja'      => ['ja'],
        'ko'      => ['ko'],
        'de'      => ['de'],
        'es'      => ['es'],
        'fr'      => ['fr'],
        'pt'      => ['pt'],
    ];

    /** @var array<string, array<string, string>> */
    private static array $files = [];

    /**
     * 取 `$key` 在 `$lang` 下的文案；缺键、值为空或语言不认识时回退 `$fallback`（模板里的中文原文）。`{name}` 占位符按 `$vars` 填。
     *
     * @param array<string, scalar|null> $vars
     */
    public static function get(string $languageDir, string $lang, string $key, string $fallback, array $vars = []): string
    {
        $value = '';
        foreach (self::PACKS[$lang] ?? [] as $pack) {
            $value = self::file(rtrim($languageDir, '/\\') . DIRECTORY_SEPARATOR . 'strings_' . $pack . '.properties')[$key] ?? $value;
        }

        return self::fill($value !== '' ? $value : $fallback, $vars);
    }

    /** @param array<string, scalar|null> $vars */
    public static function fill(string $text, array $vars): string
    {
        return (string) preg_replace_callback(
            '/\{(\w+)\}/',
            static fn (array $m): string => array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0],
            $text,
        );
    }

    /** @return array<string, string> */
    private static function file(string $path): array
    {
        if (isset(self::$files[$path])) {
            return self::$files[$path];
        }
        $map  = [];
        $body = is_file($path) ? (string) file_get_contents($path) : '';
        foreach (explode("\n", $body) as $line) {
            $t = ltrim($line);
            if ($t === '' || $t[0] === '#' || $t[0] === '!' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v]       = explode('=', $line, 2);
            $map[trim($k)] = trim($v);
        }

        return self::$files[$path] = $map;
    }
}
