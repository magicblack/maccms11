<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\FormatCharGuard;

/**
 * 网址导航列表筛选条件（阶段 18R「列表筛选参数与批量操作」计划 #17 节）：
 * `GET /admin/websites` 的查询参数（`page`/`per_page`/`order`/`recycle` 由
 * 调用方单独处理，不在这里）走这一套校验，写法照抄 `ArtListFilter`
 * （`wd`/`pic` 无 vod_person 那种关联表联查，与 art 同构，比 vod 更贴近）。
 *
 * 纯值对象，不持有任何依赖；校验逻辑全在静态工厂 `fromArray()`。
 *
 * **`status`/`audit` 与 `website` 表真实列的对应关系**（计划正文的参数名
 * 与列名不是字面对应，此处是本包按"先查列存在"硬约束做出的判断，供审核
 * 核对）：`website` 表只有两个布尔态列——`status`（列注释「状态 0=待审
 * 1=已审」）与 `is_locked`（列注释「锁定 0=否 1=是（采集不覆盖）」，与
 * vod/actor/live 等模块的 `is_locked` 同一语义，不影响前台可见性）。计划
 * 参数 `audit`（含"未审核"）与 `status` 列的"待审/已审"语义完全对应，
 * 因此 `audit` 查询参数过滤真实的 `status` 列；计划参数 `status`（含
 * "已锁定"）只能对应 `is_locked` 列的值集，因此 `status` 查询参数过滤
 * 真实的 `is_locked` 列。
 *
 * 阶段 19W「后台运营补齐（二）」计划新增 `level`（推荐级别 0-9，精确
 * 匹配，写法照抄 `VodListFilter::$level`）——`website` 表本就有
 * `level` 列（迁移 `20260910000007_create_actor_topic_website_live_
 * tables.php`），阶段 18R 当时漏收，本包补齐。
 */
final class WebsiteListFilter
{
    private const ALLOWED_KEYS = [
        'type_id', 'level', 'status', 'audit', 'pic', 'wd', 'recycle',
    ];

    private function __construct(
        public readonly ?int $typeId,
        public readonly ?int $level,
        /** 查询参数 `status` → `website.is_locked` 列（0=正常 1=已锁定），见类文档。 */
        public readonly ?int $locked,
        /** 查询参数 `audit` → `website.status` 列（0=待审/未审核 1=已审核），见类文档。 */
        public readonly ?int $auditStatus,
        public readonly ?string $pic,
        public readonly ?string $wd,
        public readonly bool $recycle,
    ) {
    }

    /**
     * @param array<string, mixed> $raw GET 查询参数（值均为字符串），未知键、
     *                                  `order`/`page`/`per_page`（这些是
     *                                  `GET /admin/websites` 独立的查询参数，
     *                                  不属于筛选字段集合）一律 422。
     */
    public static function fromArray(array $raw): self
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        return new self(
            // website.type_id 是 smallint unsigned，上限对齐分类切片既有先例
            // （TypeStatusValidate 等处的 65535）。
            typeId: self::uintOrNull($raw, 'type_id', 1, 65535),
            level: self::uintOrNull($raw, 'level', 0, 9),
            locked: self::uintOrNull($raw, 'status', 0, 1),
            auditStatus: self::uintOrNull($raw, 'audit', 0, 1),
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
