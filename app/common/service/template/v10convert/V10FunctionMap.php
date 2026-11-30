<?php

declare(strict_types=1);

namespace app\common\service\template\v10convert;

/**
 * v10 模板表达式里允许出现的函数名单（转换器与运行时扩展共用这一份， 计划 2.5）。
 *
 * - `MAC`：v10 `application/common.php` 的模板函数，Twig 里同名（`mac_url_img(x)`），由
 *   {@see \app\common\twig\V10CompatExtension} 照 v10 实现；
 * - `PHP`：PHP 内置函数，Twig 里加前缀 `php_`（`php_htmlspecialchars(x)`），避免与 Twig 自带的 `date`、`max`、`range` 等撞名；
 *   **不收任何接受回调或类名的函数**（`array_map`、`array_filter`、`usort`、`call_user_func` …）——它们能把字符串当函数名调用，等同任意代码执行；
 * - `SPECIAL`：ThinkPHP 助手函数与语言结构，换成兼容层函数。
 *
 * 名单外的函数一律不转换，原文进注释并列入报告（偏离表第 4 条，类 2 安全）。
 */
final class V10FunctionMap
{
    /** @var list<string> */
    public const MAC = [
        'mac_url', 'mac_url_type', 'mac_url_img', 'mac_url_content_img', 'mac_url_page', 'mac_url_create', 'mac_url_search', 'mac_url_label',
        'mac_url_vod_detail', 'mac_url_vod_play', 'mac_url_vod_down', 'mac_url_vod_search', 'mac_url_vod_index',
        'mac_url_art_detail', 'mac_url_art_index', 'mac_url_manga_detail', 'mac_url_manga_play',
        'mac_url_actor_detail', 'mac_url_actor_index', 'mac_url_role_detail', 'mac_url_role_index', 'mac_url_plot_detail',
        'mac_url_plot_index', 'mac_url_vod_plot', 'mac_url_vod_role',
        'mac_url_topic_detail', 'mac_url_topic_index', 'mac_url_website_detail', 'mac_url_website_index',
        'mac_filter_html', 'mac_filter_xss', 'mac_substring', 'mac_default', 'mac_day', 'mac_friend_date', 'mac_em_replace',
        'mac_get_mid', 'mac_get_aid', 'mac_format_text', 'mac_get_user_portrait', 'mac_page_param', 'mac_long2ip',
    ];

    /** @var list<string> */
    public const PHP = [
        'htmlspecialchars', 'htmlspecialchars_decode', 'rtrim', 'trim', 'ltrim', 'explode', 'implode', 'join', 'json_encode', 'stristr', 'strstr',
        'strpos', 'stripos', 'strrpos', 'substr', 'strlen', 'mb_strlen', 'mb_substr', 'mb_strimwidth', 'urldecode', 'urlencode', 'rawurlencode',
        'time', 'date', 'strtotime', 'array_merge', 'is_array', 'is_numeric', 'is_string', 'str_replace', 'count', 'sizeof', 'intval', 'floatval',
        'strval', 'boolval', 'ceil', 'floor', 'round', 'abs', 'max', 'min', 'long2ip', 'in_array', 'strtolower', 'strtoupper', 'ucfirst',
        'ucwords', 'lcfirst', 'md5', 'nl2br', 'strip_tags', 'sprintf', 'number_format', 'array_slice', 'array_keys', 'array_values',
        'array_key_exists', 'array_reverse', 'array_unique', 'array_sum', 'array_search', 'array_column', 'array_flip', 'str_repeat',
        'str_pad', 'addslashes', 'base64_encode', 'rand', 'mt_rand', 'range', 'str_split', 'mb_str_split', 'array_pop', 'array_shift',
        'end', 'reset', 'current', 'key', 'substr_count', 'mb_strpos', 'str_contains', 'str_starts_with', 'str_ends_with',
    ];

    /** ThinkPHP 助手函数 → 兼容层函数名。 */
    public const SPECIAL = [
        'url'    => 'v10_url',
        'lang'   => 'v10_lang',
        'config' => 'v10_config',
    ];

    /** 表达式里允许出现的常量（取值照 PHP）。 */
    public const CONSTANTS = [
        'JSON_UNESCAPED_UNICODE' => JSON_UNESCAPED_UNICODE,
        'JSON_UNESCAPED_SLASHES' => JSON_UNESCAPED_SLASHES,
        'JSON_PRETTY_PRINT'      => JSON_PRETTY_PRINT,
        'JSON_HEX_TAG'           => JSON_HEX_TAG,
        'JSON_HEX_AMP'           => JSON_HEX_AMP,
        'JSON_HEX_APOS'          => JSON_HEX_APOS,
        'JSON_HEX_QUOT'          => JSON_HEX_QUOT,
        'JSON_NUMERIC_CHECK'     => JSON_NUMERIC_CHECK,
        'JSON_FORCE_OBJECT'      => JSON_FORCE_OBJECT,
        'ENT_QUOTES'             => ENT_QUOTES,
        'ENT_COMPAT'             => ENT_COMPAT,
        'ENT_NOQUOTES'           => ENT_NOQUOTES,
        'ENT_HTML5'              => ENT_HTML5,
        'PHP_EOL'                => PHP_EOL,
        'PHP_INT_MAX'            => PHP_INT_MAX,
        'SORT_REGULAR'           => SORT_REGULAR,
        'COUNT_RECURSIVE'        => COUNT_RECURSIVE,
    ];

    /**
     * v10 常量 → 兼容层变量（Twig 里没有常量，渲染时由 {@see \app\common\service\template\v10compat\V10PageContext} 赋值）。
     */
    public const V10_CONSTANTS = [
        'MAC_PATH'          => 'MAC_PATH',
        'MAC_MOB'           => 'MAC_MOB',
        'ENTRANCE'          => 'ENTRANCE',
        'MAC_PATH_TEMPLATE' => 'MAC_PATH_TEMPLATE',
    ];

    private function __construct()
    {
    }

    /**
     * 模板里的函数名 → Twig 里调用的函数名；不允许的返回 null。
     */
    public static function twigName(string $phpName): ?string
    {
        $lower = strtolower(ltrim($phpName, '\\'));
        if (in_array($lower, self::MAC, true)) {
            return $lower;
        }
        if (isset(self::SPECIAL[$lower])) {
            return self::SPECIAL[$lower];
        }
        if (in_array($lower, self::PHP, true)) {
            return 'php_' . $lower;
        }

        return null;
    }
}
