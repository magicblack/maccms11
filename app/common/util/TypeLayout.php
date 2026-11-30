<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 分类呈现形态（小说等文章分类）。读写 `type.extend.layout`，沿父链继承，与 {@see TypeCover} 同口径。
 *
 * - `cover`：封面网格（默认；父链未设置时等同 cover）。
 * - `text`：纯文字列表（无封面占位格）。
 * - 未设置（空）表示跟随父分类。
 *
 * 历史值 `auto` 不再写入；读路径与写路径均视为未设置（继承链，最终默认 cover）。
 */
final class TypeLayout
{
    public const COVER = 'cover';

    public const TEXT = 'text';

    /** 允许存入 extend 的取值（空字符串 = 跟随父级，写路径直接剥离） */
    public const VALUES = [self::COVER, self::TEXT];

    /** @deprecated 仅兼容旧数据/模板入参，等同 {@see COVER} */
    public const AUTO = 'auto';

    /** 父链最多向上查找层数（与 TypeCover 一致） */
    private const MAX_DEPTH = 10;

    /**
     * 写路径：只保留 cover/text；`auto` 与非法值 → 去掉该键（等同跟随父级）。
     *
     * @param array<string, mixed> $extend
     *
     * @return array<string, mixed>
     */
    public static function sanitizeStoredExtend(array $extend): array
    {
        if (!array_key_exists('layout', $extend)) {
            return $extend;
        }

        $raw = $extend['layout'];
        if (is_array($raw)) {
            $raw = count($raw) === 1 ? reset($raw) : '';
        }

        $value = is_string($raw) ? strtolower(trim($raw)) : '';
        if ($value === self::AUTO) {
            unset($extend['layout']);

            return $extend;
        }
        if (!in_array($value, self::VALUES, true)) {
            unset($extend['layout']);
        } else {
            $extend['layout'] = $value;
        }

        return $extend;
    }

    /**
     * 读路径：沿父链找第一个合法 layout；查不到返回 {@see COVER}。
     *
     * @param array<int, array<string, mixed>> $typeList v10 形状，键为 type_id，含 type_pid / type_extend
     */
    public static function forType(array $typeList, int $typeId): string
    {
        if ($typeId < 1) {
            return self::COVER;
        }

        $tid   = $typeId;
        $guard = 0;
        while ($tid > 0 && isset($typeList[$tid]) && $guard++ < self::MAX_DEPTH) {
            $row = $typeList[$tid];
            $ext = self::normalizeExtend($row['type_extend'] ?? []);
            $raw = $ext['layout'] ?? null;
            if (is_string($raw)) {
                $value = strtolower(trim($raw));
                if ($value === self::AUTO) {
                    $tid = (int) ($row['type_pid'] ?? 0);

                    continue;
                }
                if (in_array($value, self::VALUES, true)) {
                    return $value;
                }
            }
            $tid = (int) ($row['type_pid'] ?? 0);
        }

        return self::COVER;
    }

    /**
     * 把分类配置落到当页的具体呈现：仅 `text` 为文字列表，其余均为封面网格。
     *
     * @param string                       $layout 分类解析出的 layout（cover/text；`auto` 等同 cover）
     * @param array<int, array<string, mixed>> $items  保留入参供 Twig 统一调用；不再按封面占比推断
     */
    public static function resolveForItems(string $layout, array $items): string
    {
        unset($items);

        return $layout === self::TEXT ? self::TEXT : self::COVER;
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

            return is_array($decoded) ? $decoded : [];
        }

        return is_array($ext) ? $ext : [];
    }
}
