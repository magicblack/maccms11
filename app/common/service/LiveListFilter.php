<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\FormatCharGuard;

/**
 * 直播频道列表筛选条件（阶段 18R「列表筛选参数与批量操作」计划 #18 节）：
 * `GET /admin/lives` 的查询参数（`page`/`per_page` 由调用方单独处理，不在
 * 这里）走这一套校验，写法照抄 `ActorListFilter`（去掉 `pic`——4C 计划
 * 范围未要求；`live` 没有回收站，无 `recycle` 字段；`cate_id` 是单列直查，
 * 不像 `type_id` 那样有 `type_id_1` 冗余列）。
 *
 * 纯值对象，不持有任何依赖；校验逻辑全在静态工厂 `fromArray()`。
 */
final class LiveListFilter
{
    private const ALLOWED_KEYS = [
        'cate_id', 'status', 'wd',
    ];

    private function __construct(
        public readonly ?int $cateId,
        public readonly ?int $status,
        public readonly ?string $wd,
    ) {
    }

    /**
     * @param array<string, mixed> $raw GET 查询参数（值均为字符串），未知键、
     *                                  `page`/`per_page`（`GET /admin/lives`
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
            // live_category.id 是 integer unsigned，上限对齐该表实际列宽；0 = 无分类（，照 v10 `Live::index()`
            // `cate_id !== ''` 即按值筛选，含 0）。
            cateId: self::uintOrNull($raw, 'cate_id', 0, 4294967295),
            status: self::uintOrNull($raw, 'status', 0, 1),
            wd: self::stringOrNull($raw, 'wd', 100),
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
}
