<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 分类封面比例。对齐 v10 `mac_type_cover()`：只读 `type_extend.cover`（比例 token），
 * 子分类未设置时沿父链（type_pid）向上最多 10 层继承。空结果表示跟随组件自己的封面框。
 *
 * 数据模型（方案 F + 自定义比例）：
 * - type.extend **只存** `cover`（OPTIONS 预设 **或** 合法自定义 `w-h`）；**禁止**写入 `cover_orient`。
 * - 读路径永不依赖 `cover_orient`：即便库里误有该键也 **忽略不读**。
 * - `orient` / poster-h|v 一律由 w/h 推导：`w > h → h`，否则 `v`（含 `1-1 → v`）。
 * - 兼容旧纯字符串 extend JSON（`type_extend` 为 JSON 字符串）以及 `cover` 为字符串 token。
 * - 自定义：接受 `w-h` / `w:h`（trim），规范为最简 `w-h`；两边正整数且 ∈ [1,100]。
 */
final class TypeCover
{
    /** 单边合法范围（含） */
    public const MIN_SIDE = 1;

    public const MAX_SIDE = 100;

    /** @var array<string, array{0: int, 1: int}> */
    public const OPTIONS = [
        '3-4'   => [3, 4],
        '2-3'   => [2, 3],
        '9-16'  => [9, 16],
        '20-29' => [20, 29],
        '1-1'   => [1, 1],
        '16-9'  => [16, 9],
        '69-40' => [69, 40],
    ];

    /**
     * 解析比例 token：OPTIONS 命中，或自定义 `w-h`/`w:h` → 最简 `w-h` + wh。
     *
     * @return array{token: string, w: int, h: int}|null
     */
    public static function parseRatioToken(mixed $raw): ?array
    {
        if (is_int($raw) || is_float($raw)) {
            return null;
        }
        if (!is_string($raw)) {
            return null;
        }

        $token = trim($raw);
        if ($token === '' || str_contains($token, ',')) {
            return null;
        }

        if (isset(self::OPTIONS[$token])) {
            [$w, $h] = self::OPTIONS[$token];

            return ['token' => $token, 'w' => $w, 'h' => $h];
        }

        // 自定义：w-h 或 w:h（两侧正整数）
        if (!preg_match('/^(\d{1,3})\s*[-:]\s*(\d{1,3})$/', $token, $m)) {
            return null;
        }

        $w = (int) $m[1];
        $h = (int) $m[2];
        if ($w < self::MIN_SIDE || $w > self::MAX_SIDE || $h < self::MIN_SIDE || $h > self::MAX_SIDE) {
            return null;
        }

        [$w, $h] = self::reduceFraction($w, $h);
        $norm    = $w . '-' . $h;

        // 约分后若恰好是 OPTIONS，落成 OPTIONS key（保持预设稳定）
        if (isset(self::OPTIONS[$norm])) {
            return ['token' => $norm, 'w' => $w, 'h' => $h];
        }

        return ['token' => $norm, 'w' => $w, 'h' => $h];
    }

    /**
     * @param array<int, array<string, mixed>> $typeList v10 形状，键为 type_id，含 type_pid / type_extend
     *
     * @return array{ratio: string, w: int, h: int, orient: string}|array{}
     */
    public static function forType(array $typeList, int $typeId): array
    {
        if ($typeId < 1) {
            return [];
        }

        $tid   = $typeId;
        $guard = 0;
        while ($tid > 0 && isset($typeList[$tid]) && $guard++ < 10) {
            $row = $typeList[$tid];
            $ext = self::normalizeExtend($row['type_extend'] ?? []);
            // 显式只读 cover；cover_orient（若存在）故意不读。
            $rawCover = $ext['cover'] ?? null;
            // forType 只收标量；数组等非法形状跳过（写路径 sanitize 才收单元素数组）。
            $parsed = (is_string($rawCover) || is_int($rawCover) || is_float($rawCover))
                ? self::parseRatioToken($rawCover)
                : null;
            if ($parsed !== null) {
                return [
                    'ratio'  => $parsed['token'],
                    'w'      => $parsed['w'],
                    'h'      => $parsed['h'],
                    'orient' => self::orientFromWh($parsed['w'], $parsed['h']),
                ];
            }
            $tid = (int) ($row['type_pid'] ?? 0);
        }

        return [];
    }

    /**
     * @param mixed $ext
     *
     * @return array<string, mixed>
     */
    private static function normalizeExtend(mixed $ext): array
    {
        if (is_string($ext)) {
            $decoded = json_decode($ext, true);
            $ext     = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($ext)) {
            return [];
        }

        return $ext;
    }

    /**
     * 写路径：规范化 extend 里的 cover，并剥离误带的 cover_orient。
     *
     * - `cover` 允许 OPTIONS 或合法自定义 `w-h`/`w:h`（规范为最简 `w-h`）；空 / 非法 / 逗号串 / 多元素数组 → 不落库（等同继承）。
     * - 单元素字符串数组（如 `["9-16"]` / `["9:16"]`）收成 token；**不做**筛选键式的 explode/implode。
     * - `cover_orient` 一律删除，永不写入。
     *
     * @param array<string, mixed> $extend
     *
     * @return array<string, mixed>
     */
    public static function sanitizeStoredExtend(array $extend): array
    {
        unset($extend['cover_orient']);

        if (!array_key_exists('cover', $extend)) {
            return $extend;
        }

        $raw = $extend['cover'];
        if (is_array($raw)) {
            // 不做逗号拼串；仅当恰好一个标量元素时收成 token。
            $raw = count($raw) === 1 ? reset($raw) : '';
        }

        $parsed = self::parseRatioToken($raw);
        if ($parsed === null) {
            unset($extend['cover']);
        } else {
            $extend['cover'] = $parsed['token'];
        }

        return $extend;
    }

    /** w > h → 横(h)；否则竖(v)。1-1 正方形按竖。 */
    private static function orientFromWh(int $w, int $h): string
    {
        return $w > $h ? 'h' : 'v';
    }

    /** @return array{0: int, 1: int} */
    private static function reduceFraction(int $w, int $h): array
    {
        $g = self::gcd($w, $h);
        if ($g < 1) {
            $g = 1;
        }

        return [(int) ($w / $g), (int) ($h / $g)];
    }

    private static function gcd(int $a, int $b): int
    {
        $a = abs($a);
        $b = abs($b);
        while ($b !== 0) {
            $t = $b;
            $b = $a % $b;
            $a = $t;
        }

        return $a;
    }
}
