<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 统计缓冲 member 的扩展段解码与取值。
 * 段缺失、解码失败、值类型不对一律取默认值（空串 / 0），不落脏数据、不中断整个 chunk。
 */
final class StatMemberExt
{
    private function __construct()
    {
    }

    /** @return array<string, mixed> */
    public static function decode(?string $encoded): array
    {
        if ($encoded === null || $encoded === '') {
            return [];
        }
        $json = base64_decode($encoded, true);
        if (!is_string($json)) {
            return [];
        }
        $data = json_decode($json, true);

        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $ext */
    public static function str(array $ext, string $key, int $max): string
    {
        $value = $ext[$key] ?? '';

        return is_string($value) ? mb_substr($value, 0, $max) : '';
    }

    /** @param array<string, mixed> $ext */
    public static function int(array $ext, string $key, int $max): int
    {
        $value = $ext[$key] ?? 0;

        return is_int($value) ? min(max(0, $value), $max) : 0;
    }
}
