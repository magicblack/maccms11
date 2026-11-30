<?php

declare(strict_types=1);

namespace app\common\service\v10;

/**
 * v10 播放器 / 服务器组 / 下载器字典条目的 `content_lang[lang]{show,des,tip}` → v11
 * `options.i18n[lang]`，三个 `*PayloadConverter` 共用。
 *
 * - 语言码：v10 内容语言码（`application/common.php:3812`，`zh-cn`、`en-us` …）换成 v11 九语言码；
 *   本身已是 v11 码的原样接受（管理端导出过的数据）；其它丢弃。
 * - 译文为空串的字段不收：v10 `mac_config_lang_overlay()` 只在译文非空时覆盖。
 */
final class V10ContentLang
{
    /** v10 内容语言码 => v11 语言码（同 `migration\step\IntegrationConfigStep::CONTENT_LANG_MAP`）。 */
    public const LANG_MAP = [
        'zh-cn' => 'zh-Hans', 'zh-tw' => 'zh-Hant', 'en-us' => 'en', 'ja-jp' => 'ja', 'ko-kr' => 'ko',
        'de-de' => 'de', 'fr-fr' => 'fr', 'es-es' => 'es', 'pt-pt' => 'pt',
    ];

    /**
     * @param array<int|string, mixed> $contentLang v10 `content_lang`
     * @param array<string, string>    $fieldMap    v10 字段 => v11 子键，如 `['show' => 'show_name', 'des' => 'description', 'tip' => 'tip']`
     *
     * @return array<string, array<string, string>>
     */
    public static function toI18n(array $contentLang, array $fieldMap): array
    {
        $i18n = [];
        foreach ($contentLang as $lang => $entry) {
            if (!is_string($lang) || !is_array($entry)) {
                continue;
            }

            $v11Lang = self::LANG_MAP[strtolower($lang)] ?? (in_array($lang, self::LANG_MAP, true) ? $lang : null);
            if ($v11Lang === null) {
                continue;
            }

            $mapped = [];
            foreach ($fieldMap as $from => $to) {
                if (isset($entry[$from]) && is_string($entry[$from]) && trim($entry[$from]) !== '') {
                    $mapped[$to] = trim($entry[$from]);
                }
            }

            if ($mapped !== []) {
                $i18n[$v11Lang] = ($i18n[$v11Lang] ?? []) + $mapped;
            }
        }

        return $i18n;
    }

    /**
     * {@see self::toI18n()} 的逆向（后台导出 v10 格式，）：v11 码换回 v10 内容语言码，子键换回 v10 名；
     * 空串不输出。
     *
     * @param array<string, mixed>  $i18n     v11 `options.i18n`
     * @param array<string, string> $fieldMap v10 字段 => v11 子键（与 `toI18n()` 传同一份）
     *
     * @return array<string, array<string, string>>
     */
    public static function toContentLang(array $i18n, array $fieldMap): array
    {
        $v10Codes    = array_flip(self::LANG_MAP);
        $contentLang = [];
        foreach ($i18n as $lang => $entry) {
            if (!isset($v10Codes[$lang]) || !is_array($entry)) {
                continue;
            }

            $mapped = [];
            foreach ($fieldMap as $v10Field => $v11Field) {
                if (is_string($entry[$v11Field] ?? null) && $entry[$v11Field] !== '') {
                    $mapped[$v10Field] = $entry[$v11Field];
                }
            }

            if ($mapped !== []) {
                $contentLang[$v10Codes[$lang]] = $mapped;
            }
        }

        return $contentLang;
    }
}
