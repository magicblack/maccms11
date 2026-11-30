<?php

declare(strict_types=1);

namespace migration\support;

/**
 * v10 → v11 迁移 CLI 通用转换工具（ 决策「转换工具」）。
 * 纯函数，不接触数据库/框架，方便单元测试（M1）。
 */
final class Convert
{
    /**
     * 全局规则 5：UNIX 时间戳 → DATETIME，0 转 NULL。
     */
    public static function unixToDatetime(int|string $timestamp): ?string
    {
        $timestamp = (int) $timestamp;

        if ($timestamp === 0) {
            return null;
        }

        return date('Y-m-d H:i:s', $timestamp);
    }

    /**
     * 全局规则 6：ip2long 值 → 点分十进制，0 转空串。
     */
    public static function ipToString(int|string $ip): string
    {
        $ip = (int) $ip;

        if ($ip === 0) {
            return '';
        }

        $result = long2ip($ip);

        return $result === false ? '' : $result;
    }

    /**
     * v10 常见的首尾带逗号的逗号分隔字符串（如 `,1,2,3,`）→ 数组，去空段、按首次出现去重。
     *
     * @return array<int, string>|array<int, int>
     */
    public static function csvToJsonArray(?string $raw, bool $asInt = false): array
    {
        $raw = trim((string) $raw, ", \t\n\r\0\x0B");

        if ($raw === '') {
            return [];
        }

        $parts = array_filter(array_map('trim', explode(',', $raw)), static fn (string $p): bool => $p !== '');

        if ($asInt) {
            $parts = array_map('intval', $parts);
        }

        return array_values(array_unique($parts));
    }

    /**
     * 全局规则 7：序列化/JSON 文本 → 数组。先按 JSON 解析（v10 现有主线代码
     * `type_extend`/`group_popedom` 已是 json_encode 产物，见计划「实施修订」第 3 条），
     * 失败再按 PHP `unserialize()` 兜底（兼容历史/自改版可能留下的旧格式）；
     * 两者都失败才判定为反序列化失败，返回 null 供调用方写入迁移报告。
     * 空字符串视为「没有数据」，返回空数组，不算失败。
     *
     * @return array<array-key, mixed>|null
     */
    public static function unserializeToJson(?string $raw): ?array
    {
        $raw = trim((string) $raw);

        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        $decoded = @unserialize($raw, ['allowed_classes' => false]);
        if ($decoded !== false && is_array($decoded)) {
            return $decoded;
        }

        // `serialize(false)` 的合法编码恰好是 'b:0;'，是唯一一种 unserialize()
        // 成功却返回 false 的情况；本函数只接受数组结果，标量一律视为失败，
        // 不需要为这一种特例再单独判断。

        return null;
    }

    /**
     * 映射文档第四节：语种码规范化。
     * `zh` 系按地区归并到 `zh-Hans`/`zh-Hant`；其余语种只保留语言本身（去掉地区后缀），
     * 不在 9 语言集合内的语种也照此处理并原样返回给调用方决定是否列入报告。
     */
    public static function normalizeLang(string $lang): string
    {
        $normalized = strtolower(str_replace('_', '-', trim($lang)));

        if ($normalized === '') {
            return '';
        }

        if (str_starts_with($normalized, 'zh') || $normalized === 'big5') {
            $isTraditional = str_contains($normalized, 'tw')
                || str_contains($normalized, 'hk')
                || str_contains($normalized, 'mo')
                || str_contains($normalized, 'hant')
                || $normalized === 'big5';

            return $isTraditional ? 'zh-Hant' : 'zh-Hans';
        }

        return explode('-', $normalized)[0];
    }
}
