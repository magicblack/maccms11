<?php

declare(strict_types=1);

namespace app\common\service\playfail;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\FormatCharGuard;
use think\db\BaseQuery;

/**
 * 播放失败列表 / 批量筛选条件：
 * `GET /admin/play-fails` 的查询参数与 `POST /admin/play-fails/batch(/preview)`
 * 的 `filter` 子对象共用同一套字段与校验——两处都基于这个值对象构建查询，
 * 保证「筛选条件构建只有一份」。
 *
 * 相比 v10 列表已有的 `vod_id`/`sid`/`status`/`wd`，新增 `fail_count_min`
 * （失败次数阈值）、`flag`（精确线路）、`last_fail_from`/`last_fail_to`
 * （最近失败时间窗）。`page`/`per_page`/`order` 是列表独立参数，不属于筛选
 * 字段集合。
 *
 * 纯值对象，不持有依赖；校验逻辑全在静态工厂 `fromArray()`。
 */
final class PlayFailFilter
{
    public const ALLOWED_KEYS = [
        'vod_id', 'sid', 'status', 'wd', 'fail_count_min', 'flag', 'last_fail_from', 'last_fail_to',
    ];

    private function __construct(
        public readonly ?int $vodId,
        public readonly ?int $sid,
        public readonly ?int $status,
        public readonly ?string $wd,
        public readonly ?int $failCountMin,
        public readonly ?string $flag,
        public readonly ?string $lastFailFrom,
        public readonly ?string $lastFailTo,
    ) {
    }

    /**
     * @param array<string, mixed> $raw GET 查询参数（值均为字符串）或
     *                                  `POST /admin/play-fails/batch` 的
     *                                  `filter` 子对象（值可能是原生 JSON
     *                                  类型），两种来源统一走这一套校验。
     *                                  未知键一律 422。
     */
    public static function fromArray(array $raw): self
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $from = self::timeOrNull($raw, 'last_fail_from');
        $to   = self::timeOrNull($raw, 'last_fail_to');
        if ($from !== null && $to !== null && $from > $to) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return new self(
            vodId: self::uintOrNull($raw, 'vod_id', 0, 4294967295),
            sid: self::uintOrNull($raw, 'sid', 0, 4294967295),
            status: self::uintOrNull($raw, 'status', 0, 1),
            wd: self::wdOrNull($raw),
            failCountMin: self::uintOrNull($raw, 'fail_count_min', 1, 4294967295),
            flag: self::flagOrNull($raw),
            lastFailFrom: $from,
            lastFailTo: $to,
        );
    }

    /**
     * 是否至少带一项「收窄条件」——安全闸：filter 为空或等同
     * 全表时，preview 与 batch 一律拒绝，防止「全站无筛选一键清空所有线路」。
     * 收窄条件 = vod_id / sid / status / fail_count_min / 非空 flag /
     * last_fail_from / last_fail_to / 非空 wd 任一生效。
     */
    public function hasNarrowingCondition(): bool
    {
        return $this->vodId        !== null
            || $this->sid          !== null
            || $this->status       !== null
            || $this->wd           !== null
            || $this->failCountMin !== null
            || $this->flag         !== null
            || $this->lastFailFrom !== null
            || $this->lastFailTo   !== null;
    }

    /**
     * 在 `Db::name('vod_play_fail')` 查询对象上追加 WHERE 条件。
     */
    public function applyToQuery(BaseQuery $query): void
    {
        if ($this->vodId !== null) {
            $query->where('vod_id', $this->vodId);
        }
        if ($this->sid !== null) {
            $query->where('sid', $this->sid);
        }
        if ($this->status !== null) {
            $query->where('status', $this->status);
        }
        if ($this->wd !== null) {
            $query->whereLike('vod_name', '%' . self::escapeLike($this->wd) . '%');
        }
        if ($this->failCountMin !== null) {
            $query->where('fail_count', '>=', $this->failCountMin);
        }
        if ($this->flag !== null) {
            $query->where('flag', $this->flag);
        }
        if ($this->lastFailFrom !== null) {
            $query->where('last_fail_at', '>=', $this->lastFailFrom);
        }
        if ($this->lastFailTo !== null) {
            $query->where('last_fail_at', '<=', $this->lastFailTo);
        }
    }

    /**
     * 规范化后的非空字段（固定键序），供重复提交检测构造确定性 dedupe key。
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [];
        foreach (self::ALLOWED_KEYS as $key) {
            $value = match ($key) {
                'vod_id'         => $this->vodId,
                'sid'            => $this->sid,
                'status'         => $this->status,
                'wd'             => $this->wd,
                'fail_count_min' => $this->failCountMin,
                'flag'           => $this->flag,
                'last_fail_from' => $this->lastFailFrom,
                'last_fail_to'   => $this->lastFailTo,
            };
            if ($value !== null) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * 与 `app\common\validate\ConcernsStrictIntegers::strictUint()` 同一套
     * 规则；这里是构造对象前调用的静态工厂方法，量小直接照抄一份。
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
     * `wd`：trim 后为空视为「未提供」（列表旧口径：空 wd 不加过滤条件），
     * 非空则限长 100 且不得含格式字符。
     *
     * @param array<string, mixed> $raw
     */
    private static function wdOrNull(array $raw): ?string
    {
        if (!array_key_exists('wd', $raw)) {
            return null;
        }

        $value = $raw['wd'];
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > 100 || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * `flag`：精确匹配，trim、非空、限长 30；纯数字自动补 `_`（对齐
     * `VodService`/`VodListFilter` 的播放器 code 归一化，保证 `flag=1` 命中
     * 库里以 `1_` 存储的纯数字播放器标识）。
     *
     * @param array<string, mixed> $raw
     */
    private static function flagOrNull(array $raw): ?string
    {
        if (!array_key_exists('flag', $raw)) {
            return null;
        }

        $value = $raw['flag'];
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
     * 最近失败时间窗：可被 `strtotime` 解析即合法，归一化成 DB `datetime`
     * 格式（`Y-m-d H:i:s`）；`last_fail_at` 为 NULL 的行天然不落入任何
     * `>=`/`<=` 比较，自动被排除。
     *
     * @param array<string, mixed> $raw
     */
    private static function timeOrNull(array $raw, string $key): ?string
    {
        if (!array_key_exists($key, $raw)) {
            return null;
        }

        $value = $raw[$key];
        if (!is_string($value) || trim($value) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $ts = strtotime(trim($value));
        if ($ts === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return date('Y-m-d H:i:s', $ts);
    }

    /**
     * 显式 `ESCAPE` 子句；同 `VodService::escapeLike()` 与
     * `PlayFailAdminService` 现有实现：`strtr()` 传数组是单次同时替换。
     */
    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }
}
