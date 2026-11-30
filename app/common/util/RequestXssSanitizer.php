<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 请求参数 XSS 清洗（阶段 19A「维护模式、安全响应头 / CSP、XSS 输入过滤
 * 接线」，v10 `application/common/util/RequestXssSanitizer.php` 照搬）。
 *
 * 由 `app\common\middleware\XssInputFilter` 在开启
 * `config.security.xss_input_filter_enabled` 时调用，清洗 GET 查询串与
 * 表单 POST 参数（不含 JSON 请求体、不含 PUT/PATCH/DELETE body——见该
 * 中间件类文档「范围」一节）。
 *
 * 保守的黑名单式规则：去空字节、剥离 `<script>`/`<iframe>` 片段、弱化
 * 常见事件属性与 `javascript:`/`vbscript:`/`data:text/html` 伪协议，
 * **不替代输出编码与 CSP**——这是纵深防御的一层，不是唯一防线，存量
 * `HtmlSanitizer`（`vod.content` 等富文本字段入库前的白名单式净化）
 * 解决的是不同的问题（结构化重建 vs 这里的"尽量少改、只挡明显攻击载荷"），
 * 两者不能互相替代，本类不复用 `HtmlSanitizer`。
 */
final class RequestXssSanitizer
{
    /**
     * 递归清洗：字符串按 {@see cleanString()} 处理，数组逐个元素递归，
     * 其它类型原样返回（`$_GET`/`$_POST` 理论上只会出现字符串/数组，
     * 其它分支是防御性兜底）。
     */
    public static function sanitizeDeep(mixed $data): mixed
    {
        if (is_string($data)) {
            return self::cleanString($data);
        }

        if (!is_array($data)) {
            return $data;
        }

        return self::sanitizeArray($data);
    }

    /**
     * 顶层入参已知是数组（`$request->get(false)`/`post(false)` 的返回值）
     * 时的专用入口——返回类型标注为 `array` 而不是 `mixed`，供调用方
     * （如 `app\common\middleware\XssInputFilter`）直接传给
     * `think\Request::withGet()`/`withPost()`（形参要求 `array`），不需要
     * 额外的类型断言。内部仍然逐元素递归 {@see sanitizeDeep()}，数组值
     * 本身可能还是数组（嵌套查询参数）。
     *
     * @param array<int|string, mixed> $data
     *
     * @return array<int|string, mixed>
     */
    public static function sanitizeArray(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $out[$key] = self::sanitizeDeep($value);
        }

        return $out;
    }

    public static function cleanString(string $s): string
    {
        if ($s === '') {
            return $s;
        }

        $s = str_replace("\0", '', $s);
        $s = self::regexReplace('/<\s*script\b[^>]*>.*?<\s*\/\s*script\s*>/is', '', $s);
        $s = self::regexReplace('/<\s*script\b[^>]*>/i', '', $s);
        $s = self::regexReplace('/<\s*\/\s*script\s*>/i', '', $s);
        $s = self::regexReplace('/<\s*iframe\b[^>]*>.*?<\s*\/\s*iframe\s*>/is', '', $s);
        $s = self::regexReplace('/<\s*iframe\b[^>]*>/i', '', $s);
        $s = self::regexReplace('/\bon\w+\s*=/iu', 'data-blocked=', $s);
        $s = self::regexReplace('/\bjavascript\s*:/iu', 'blocked:', $s);
        $s = self::regexReplace('/\bvbscript\s*:/iu', 'blocked:', $s);
        $s = self::regexReplace('/\bdata\s*:\s*text\s*\/\s*html/is', 'blocked:', $s);

        return $s;
    }

    /**
     * `preg_replace()` 遇到非法 UTF-8（本类几条规则带 `u` 修饰符）或其它
     * 内部错误（如 `PREG_BACKTRACK_LIMIT_ERROR`）时返回 `null`——v10 原版
     * 直接把结果赋回同一个变量，字符串在这类边界输入下被静默吞成
     * `null`。v11 方法签名声明返回 `string`（`declare(strict_types=1)`），
     * 照抄这行会在这类输入下产生 `TypeError`（把请求参数处理链路打挂，
     * 后果比"少清洗一条规则"更严重）；这里改为失败时保留清洗前的值，
     * 语义是"这一条规则没有生效"而不是"整个参数值丢失"，是刻意偏离 v10
     * 原文的一处（v11 铁律——不产生 500——优先于逐行照搬）。
     */
    private static function regexReplace(string $pattern, string $replacement, string $subject): string
    {
        return preg_replace($pattern, $replacement, $subject) ?? $subject;
    }
}
