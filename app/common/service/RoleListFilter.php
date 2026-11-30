<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\FormatCharGuard;

/**
 * 角色列表筛选条件（阶段 18R「列表筛选参数与批量操作」计划 #18 节）：
 * `GET /admin/roles` 的查询参数（`page`/`per_page`/`vod_id` 由调用方单独
 * 处理，不在这里——`vod_id` 是形状简单的既有参数，继续留在
 * `RoleListValidate`，不并入本筛选集合）走这一套校验，写法照抄
 * `ActorListFilter`（去掉 `type_id`——`role` 表没有该列）。
 *
 * 纯值对象，不持有任何依赖；校验逻辑全在静态工厂 `fromArray()`。
 */
final class RoleListFilter
{
    private const ALLOWED_KEYS = [
        'status', 'level', 'pic', 'wd', 'recycle',
    ];

    private function __construct(
        public readonly ?int $status,
        public readonly ?int $level,
        public readonly ?string $pic,
        public readonly ?string $wd,
        public readonly bool $recycle,
    ) {
    }

    /**
     * @param array<string, mixed> $raw GET 查询参数（值均为字符串），未知键、
     *                                  `page`/`per_page`/`vod_id`（这些是
     *                                  `GET /admin/roles` 独立的查询参数，不
     *                                  属于筛选字段集合）一律 422。
     */
    public static function fromArray(array $raw): self
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return new self(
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
