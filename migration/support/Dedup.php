<?php

declare(strict_types=1);

namespace migration\support;

/**
 * 唯一键去重（独立审核第二轮 P1-2/P1-3）：`admin.name`（uk_name，DB 唯一约束）与
 * `type.en`（M6 要求应用层全局唯一，DB 侧无约束）共用同一套算法。
 *
 * - 大小写/重音/全角折叠：默认按 `mb_strtolower()` 折叠比较，只处理大小写——
 *   这是不需要数据库、可以离线单测的默认行为。真正对接 `admin.name`/`type.en`
 *   所在的 `utf8mb4_0900_ai_ci`（大小写不敏感、重音不敏感）时，调用方必须传入
 *   `$normalize` 参数，指定为 `migration\support\CollationKey::key(...)`——
 *   独立审核第三轮 P1-1a 实测发现 `mb_strtolower()` 折叠不出这套 collation 的
 *   等价关系（`José`/`jose`、`ＢＯＳＳ`/`boss` 在该 collation 下相同，纯 PHP
 *   判断不出来），必须交给数据库算权重串才准确。
 * - 长度：先按列宽截断原值，再拼后缀，保证最终值不超过列宽（P1-3）。
 * - 冲突：逐个分配，撞了就在原值后加 `-<id>`，还撞（比如批内另一行的原值
 *   恰好就是 `<truncated>-<id>`）就继续加 `-<attempt>` 直到不冲突为止
 *   （P1-3 的「交叉碰撞」场景）。
 */
final class Dedup
{
    /**
     * @param array<int, array{id: int, value: string}> $rows              按「先到先得」顺序处理的行（调用方保证顺序是源表主键升序，是源数据本身的纯函数，不依赖运行时扫描顺序，保证 CHECKSUM 幂等——见计划「实施修订」）
     * @param array<int, string>                          $reservedValues  额外预占用的原始值（未归一化），通常是目标表里「另一个 id」已有、且已经过 TargetGuard 校验确认不冲突的既有值，避免生成的后缀值又撞上它们
     * @param (\Closure(string): string)|null              $normalize       比较键归一化函数，默认为 `mb_strtolower()`；对接真实数据库唯一约束时应传 `CollationKey::key(...)`（独立审核第三轮 P1-1a）
     *
     * @return array<int, string> 以行的 id 为 key，最终分配到的值
     */
    public static function assignUnique(array $rows, int $maxLength, array $reservedValues = [], ?\Closure $normalize = null): array
    {
        $normalize ??= static fn (string $value): string => mb_strtolower($value);

        $taken = [];
        foreach ($reservedValues as $reserved) {
            $taken[$normalize($reserved)] = true;
        }

        $result = [];
        foreach ($rows as $row) {
            $id       = $row['id'];
            $original = $row['value'];
            $base     = self::truncate($original, $maxLength);

            if (!isset($taken[$normalize($base)])) {
                $final = $base;
            } else {
                $attempt = 0;
                do {
                    ++$attempt;
                    $suffix        = $attempt === 1 ? ('-' . $id) : ('-' . $id . '-' . $attempt);
                    $truncatedBase = self::truncate($original, max(0, $maxLength - mb_strlen($suffix)));
                    $final         = $truncatedBase . $suffix;
                } while (isset($taken[$normalize($final)]));
            }

            $taken[$normalize($final)] = true;
            $result[$id]               = $final;
        }

        return $result;
    }

    private static function truncate(string $value, int $maxLength): string
    {
        if ($maxLength <= 0) {
            return '';
        }

        return mb_substr($value, 0, $maxLength);
    }
}
