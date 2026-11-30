<?php

declare(strict_types=1);

namespace app\common\buffer;

/**
 * 异步批量写入缓冲的 Valkey key 命名（conventions.md 第 7 节）。
 *
 * 这里返回的是「不带全局前缀」的原始 key；真正发给 Redis 前一律要经过
 * `Cache::store('redis')->getCacheKey()` 补上 `config/cache.php` 的
 * `cmsai:` 前缀（同 `app\common\util\CacheKey::bumpDomain()` 的做法），
 * 不能对 `\Redis` handler 直接用这里的原始字符串。
 */
final class BufferKeys
{
    public static function counter(string $name, string $field): string
    {
        return "buffer:counter:{$name}:{$field}";
    }

    public static function counterFlushing(string $name, string $field, string $batchId): string
    {
        return "buffer:counter:{$name}:{$field}:flushing:{$batchId}";
    }

    /**
     * 用于 SCAN 匹配某个 name 下所有 field 的遗留 flushing key（batch_id 未知）。
     */
    public static function counterFlushingPattern(string $name, string $field): string
    {
        return "buffer:counter:{$name}:{$field}:flushing:*";
    }

    public static function pending(string $name): string
    {
        return "buffer:pending:{$name}";
    }

    public static function trigger(string $name): string
    {
        return "buffer:trigger:{$name}";
    }

    public static function lock(string $name): string
    {
        return "buffer:lock:{$name}";
    }

    public static function lastFlush(string $name): string
    {
        return "buffer:last_flush:{$name}";
    }
}
