<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\FormatCharGuard;

/**
 * 影片列表筛选条件（阶段 2C「影片后台列表筛选与批量操作」计划）：
 * `GET /admin/vods` 的查询参数（`page`/`per_page`/`order`/`repeat` 由调用方
 * 单独处理，不在这里）与 `POST /admin/vods/batch` 的 `filter` 字段共用同一套
 * 校验与字段集合——两处调用 `VodService::applyFilter()` 时都基于这个值对象，
 * 这样才能保证"筛选条件构建只有一份"（计划做法第 1 条）。
 *
 * 纯值对象，不持有任何依赖；校验逻辑全在静态工厂 `fromArray()`。
 *
 * 阶段 19W「后台运营补齐（二）」计划新增 `role`/`url`（v10
 * `application/admin/controller/Vod.php::data()` 对应参数，写法照抄该
 * 方法）：
 * - `role`：`1` 该影片存在角色数据（`role.vod_id = vod.id` 至少一行），
 *   `0` 不存在——v10 是先查 `role_rid>0 GROUP BY role_rid` 拿到 id 列表
 *   再 `IN`/`NOT IN`，v11 表结构与 `has_play` 同构，改用
 *   `EXISTS`/`NOT EXISTS` 子查询（同表 `role`，语义等价，写法照抄
 *   `has_play` 而不是照抄 v10 的 `IN` 列表写法）。
 * - `url`：`1` 表示该影片没有任何播放地址行（v10 是 `vod_play_url`
 *   字段整串为空；v11 该字段被拆分进独立的 `vod_play_url` 表，改用
 *   `NOT EXISTS`，语义一致——两者都表示"完全没有可播放的地址"）。
 */
final class VodListFilter
{
    /** `level` 的两个区间取值。 */
    private const LEVEL_SCOPES = ['recommended', 'not_recommended'];

    private const ALLOWED_KEYS = [
        'type_id', 'level', 'status', 'is_locked', 'copyright', 'is_end',
        'has_plot', 'has_play', 'has_points', 'role', 'url', 'state', 'area', 'lang', 'weekday',
        'player', 'downer', 'server', 'pic', 'wd', 'recycle', 'check',
    ];

    private function __construct(
        public readonly ?int $typeId,
        public readonly ?int $level,
        // ：`level=recommended`（`level>0`）/ `not_recommended`（`level=0`），v10 海报管理的筛选。
        public readonly ?string $levelScope,
        public readonly ?int $status,
        public readonly ?int $isLocked,
        public readonly ?int $copyright,
        public readonly ?int $isEnd,
        public readonly ?int $hasPlot,
        public readonly ?int $hasPlay,
        public readonly ?int $hasPoints,
        public readonly ?int $role,
        public readonly ?int $url,
        public readonly ?string $state,
        public readonly ?string $area,
        public readonly ?string $lang,
        public readonly ?string $weekday,
        public readonly ?string $player,
        public readonly ?string $downer,
        public readonly ?string $server,
        public readonly ?string $pic,
        public readonly ?string $wd,
        public readonly bool $recycle,
        public readonly ?int $check,
    ) {
    }

    /**
     * @param array<string, mixed> $raw GET 查询参数（值均为字符串）或
     *                                  `POST /admin/vods/batch` 的 `filter`
     *                                  子对象（值可能是原生 JSON 类型），两种
     *                                  来源统一走这一套校验。未知键、`order`/
     *                                  `repeat`/`page`/`per_page`（这些是
     *                                  `GET /admin/vods` 独立的查询参数，不属于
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
            level: in_array($raw['level'] ?? null, self::LEVEL_SCOPES, true) ? null : self::uintOrNull($raw, 'level', 0, 9),
            levelScope: in_array($raw['level'] ?? null, self::LEVEL_SCOPES, true) ? (string) $raw['level'] : null,
            status: self::uintOrNull($raw, 'status', 0, 4),
            isLocked: self::uintOrNull($raw, 'is_locked', 0, 1),
            copyright: self::uintOrNull($raw, 'copyright', 0, 1),
            isEnd: self::uintOrNull($raw, 'is_end', 0, 1),
            hasPlot: self::uintOrNull($raw, 'has_plot', 0, 1),
            hasPlay: self::uintOrNull($raw, 'has_play', 0, 1),
            hasPoints: self::uintOrNull($raw, 'has_points', 0, 1),
            role: self::uintOrNull($raw, 'role', 0, 1),
            // v10 只实现了 `url==1` 这一支（见类文档），`0` 没有独立语义、
            // 传了也不会生效——严格校验下不接受"能通过校验但静默无效"的
            // 取值，枚举收紧到唯一合法值 `1`。
            url: self::uintOrNull($raw, 'url', 1, 1),
            state: self::stringOrNull($raw, 'state', 30),
            area: self::stringOrNull($raw, 'area', 20),
            lang: self::stringOrNull($raw, 'lang', 20),
            weekday: self::stringOrNull($raw, 'weekday', 30),
            player: self::codeOrNone($raw, 'player'),
            downer: self::codeOrNone($raw, 'downer'),
            server: self::codeOrNone($raw, 'server'),
            pic: self::enumOrNull($raw, 'pic', ['empty', 'non_empty', 'external', 'sync_failed']),
            wd: self::stringOrNull($raw, 'wd', 100),
            recycle: self::boolFlag($raw, 'recycle'),
            check: self::uintOrNull($raw, 'check', 0, 4),
        );
    }

    /**
     * 与 `app\common\validate\ConcernsStrictIntegers::strictUint()` 同一套
     * 规则（只接受看起来就是整数的值：PHP 原生 int，或不带前导零的纯数字
     * 字符串）。这里是构造对象前调用的静态工厂方法，trait 里的方法是实例
     * 方法用不了，量小直接照抄一份——同 `VodListValidate` 文档注释里
     * `Pagination` 那条既有先例（PHP `final` 类/静态上下文限制，不追求 DRY）。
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
     * `player`/`downer`/`server` 共用：2A `code` 规则（纯数字自动追加 `_`，
     * 之后必须匹配 `^[A-Za-z0-9_-]{1,30}$`）；`none` 本身也满足该正则，不需要
     * 特殊分支，下游 `applyFilter()` 按字面量 `'none'` 识别特殊语义。
     */
    /**
     * @param array<string, mixed> $raw
     */
    private static function codeOrNone(array $raw, string $key): ?string
    {
        if (!array_key_exists($key, $raw)) {
            return null;
        }

        $value = $raw[$key];
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $code = trim($value);
        if ($code === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (ctype_digit($code)) {
            $code .= '_';
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,30}$/', $code) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $code;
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
