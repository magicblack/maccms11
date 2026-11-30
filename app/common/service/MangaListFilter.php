<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\FormatCharGuard;

/**
 * 漫画列表筛选条件（阶段 3B「漫画」计划做法第 4 条）：`GET /admin/mangas`
 * 的查询参数（`page`/`per_page`/`order`/`repeat` 由调用方单独处理，不在这里）
 * 与 `POST /admin/mangas/batch` 的 `filter` 字段共用同一套校验与字段集合——
 * 两处调用 `MangaService::applyFilter()` 时都基于这个值对象，保证筛选条件
 * 构建只有一份（与 `ArtListFilter` 同一口径，在其基础上新增 `has_chapters`）。
 *
 * 纯值对象，不持有任何依赖；校验逻辑全在静态工厂 `fromArray()`。
 */
final class MangaListFilter
{
    private const ALLOWED_KEYS = [
        'type_id', 'level', 'status', 'is_locked', 'has_points', 'has_chapters', 'pic', 'wd', 'recycle', 'check',
    ];

    private function __construct(
        public readonly ?int $typeId,
        public readonly ?int $level,
        public readonly ?int $status,
        public readonly ?int $isLocked,
        public readonly ?int $hasPoints,
        public readonly ?int $hasChapters,
        public readonly ?string $pic,
        public readonly ?string $wd,
        public readonly bool $recycle,
        public readonly ?int $check,
    ) {
    }

    /**
     * @param array<string, mixed> $raw GET 查询参数（值均为字符串）或
     *                                  `POST /admin/mangas/batch` 的 `filter`
     *                                  子对象（值可能是原生 JSON 类型），两种
     *                                  来源统一走这一套校验。未知键、`order`/
     *                                  `repeat`/`page`/`per_page`（这些是
     *                                  `GET /admin/mangas` 独立的查询参数，不属于
     *                                  筛选字段集合）一律 422。
     */
    public static function fromArray(array $raw): self
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return new self(
            typeId: self::uintOrNull($raw, 'type_id', 1, 4294967295),
            level: self::uintOrNull($raw, 'level', 0, 9),
            status: self::uintOrNull($raw, 'status', 0, 1),
            isLocked: self::uintOrNull($raw, 'is_locked', 0, 1),
            hasPoints: self::uintOrNull($raw, 'has_points', 0, 1),
            hasChapters: self::uintOrNull($raw, 'has_chapters', 0, 1),
            pic: self::enumOrNull($raw, 'pic', ['empty', 'external', 'sync_failed']),
            wd: self::stringOrNull($raw, 'wd', 100),
            recycle: self::boolFlag($raw, 'recycle'),
            check: self::uintOrNull($raw, 'check', 0, 4),
        );
    }

    /**
     * 与 `ArtListFilter::isStrictUint()` 同一套规则；`final` 类/静态上下文
     * 限制无法直接复用实例方法，量小不追求 DRY（同 `ArtListFilter` 既有先例）。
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
