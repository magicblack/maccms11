<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\FormatCharGuard;

/**
 * 演员列表筛选条件（阶段 18R「列表筛选参数与批量操作」计划 #18 节）：
 * `GET /admin/actors` 的查询参数（`page`/`per_page`/`recycle` 由调用方
 * 单独处理，不在这里）走这一套校验，写法照抄 `ArtListFilter`
 * （`wd`/`pic` 无 vod_person 那种关联表联查，与 art 同构，比 vod 更贴近）。
 *
 * 纯值对象，不持有任何依赖；校验逻辑全在静态工厂 `fromArray()`。
 */
final class ActorListFilter
{
    private const ALLOWED_KEYS = [
        'type_id', 'status', 'level', 'pic', 'wd', 'recycle',
    ];

    private function __construct(
        public readonly ?int $typeId,
        public readonly ?int $status,
        public readonly ?int $level,
        public readonly ?string $pic,
        public readonly ?string $wd,
        public readonly bool $recycle,
    ) {
    }

    /**
     * @param array<string, mixed> $raw GET 查询参数（值均为字符串），未知键、
     *                                  `page`/`per_page`（`GET /admin/actors`
     *                                  独立的查询参数，不属于筛选字段集合）
     *                                  一律 422。
     */
    public static function fromArray(array $raw): self
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return new self(
            // actor.type_id 是 smallint unsigned，上限对齐分类切片既有先例。
            typeId: self::uintOrNull($raw, 'type_id', 1, 65535),
            status: self::uintOrNull($raw, 'status', 0, 1),
            level: self::uintOrNull($raw, 'level', 0, 9),
            pic: self::enumOrNull($raw, 'pic', ['empty', 'external', 'sync_failed']),
            wd: self::stringOrNull($raw, 'wd', 100),
            recycle: self::boolFlag($raw, 'recycle'),
        );
    }

    /**
     * 与 `VodListFilter::isStrictUint()` 同一套规则；`final` 类/静态上下文
     * 限制无法直接复用实例方法，量小不追求 DRY（同 `VodListFilter` 既有先例）。
     */
    private static function isStrictUint(mixed $value): bool
    {
        if (is_int($value)) {
            return $value >= 0;
        }
        if (!is_string($value) || $value === '' || !ctype_digit($value)) {
            return false;
        }

        return $value === '0' || $value[0] !== '0';
    }

    /**
     * @param array<string, mixed> $raw
     */
    private static function uintOrNull(array $raw, string $key, int $min, int $max): ?int
    {
        if (!array_key_exists($key, $raw)) {
            return null;
        }

        $value = $raw[$key];
        if ($value === null || !self::isStrictUint($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $int = (int) $value;
        if ($int < $min || $int > $max) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private static function stringOrNull(array $raw, string $key, int $maxLength): ?string
    {
        if (!array_key_exists($key, $raw)) {
            return null;
        }

        $value = $raw[$key];
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if (mb_strlen($value) > $maxLength || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $raw
     * @param list<string>         $allowed
     */
    private static function enumOrNull(array $raw, string $key, array $allowed): ?string
    {
        if (!array_key_exists($key, $raw)) {
            return null;
        }

        $value = $raw[$key];
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private static function boolFlag(array $raw, string $key): bool
    {
        if (!array_key_exists($key, $raw)) {
            return false;
        }

        $value = $raw[$key];
        if ($value === 1 || $value === '1') {
            return true;
        }
        if ($value === 0 || $value === '0') {
            return false;
        }

        throw new ApiException(ErrorCode::ValidationFailed);
    }
}
