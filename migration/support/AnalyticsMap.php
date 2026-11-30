<?php

declare(strict_types=1);

namespace migration\support;

use app\common\service\IpRegionService;

/**
 * v10 运营统计 → v11 `stat_*` 的列值换算。纯函数。
 */
final class AnalyticsMap
{
    /** v11 `stat_session.session_id` 列宽。 */
    public const SESSION_KEY_MAX = 32;

    /** v10 模块号 → v11 `content_ref` 前缀（同 `LegacyAnalyticsApiService::MID_KINDS`）。 */
    private const MID_KINDS = [1 => 'vod', 2 => 'art', 3 => 'topic', 8 => 'actor', 9 => 'role', 11 => 'website', 12 => 'manga'];

    /** @var array<string, string>|null 省份汉字名 => 简码 */
    private static ?array $provinceCodes = null;

    /** v10 `session_key`（最长 64 位）→ v11 `session_id`：不超过 32 位原样，超过写 md5（浏览与事件用同一规则，仍能对上会话）。 */
    public static function sessionKey(string $key): string
    {
        return strlen($key) > self::SESSION_KEY_MAX ? md5($key) : $key;
    }

    /** v10 `region_code`（省份汉字名，`IpLocationQuery` 的 provinceMap）→ v11 简码；已是简码的保留；其它返回空串。 */
    public static function regionCode(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (isset(IpRegionService::PROVINCES[$value])) {
            return $value;
        }

        return self::provinceCodes()[$value] ?? '';
    }

    /** v10 `device_type`（web/h5/android/ios）→ v11 `device_category`。 */
    public static function deviceCategory(string $deviceType): string
    {
        return match (strtolower(trim($deviceType))) {
            'web'                  => 'desktop',
            'h5', 'android', 'ios' => 'mobile',
            default                => 'unknown',
        };
    }

    /** v10 `mid`+`rid` → `vod:1` 之类；非内容页（mid 或 rid 为 0、未知模块）返回空串。 */
    public static function contentRef(int $mid, int $rid): string
    {
        if ($rid <= 0 || !isset(self::MID_KINDS[$mid])) {
            return '';
        }

        return self::MID_KINDS[$mid] . ':' . $rid;
    }

    /** UNIX 时间戳 → DATETIME；0 时取 `$fallback`（给 NOT NULL 的列用）。 */
    public static function datetime(int|string $timestamp, string $fallback): string
    {
        return Convert::unixToDatetime($timestamp) ?? $fallback;
    }

    /** 两位小数，限定在 [0, `$max`]（v11 列比 v10 窄或是 unsigned 时用）。 */
    public static function decimal(mixed $value, float $max): string
    {
        return number_format(max(0.0, min($max, (float) $value)), 2, '.', '');
    }

    /**
     * 读回的 JSON 列 → 可比较的文本（MySQL 会重排键序与空白）：解码后对象按键排序再编码。
     */
    public static function normalizeJson(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $decoded = json_decode((string) $value, true);
        if (is_array($decoded) && !array_is_list($decoded)) {
            ksort($decoded);
        }

        return (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, string> */
    private static function provinceCodes(): array
    {
        return self::$provinceCodes ??= array_flip(IpRegionService::PROVINCES);
    }
}
