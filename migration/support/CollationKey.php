<?php

declare(strict_types=1);

namespace migration\support;

use think\facade\Db;

/**
 * 唯一键比较键（独立审核第三轮 P1-1a）：`admin`/`type` 两张表都是
 * `utf8mb4_0900_ai_ci`（大小写不敏感、重音不敏感），纯 PHP 的 `mb_strtolower()`
 * 折叠不出这套 collation 的等价关系——`José`/`jose`、`ＢＯＳＳ`/`boss` 在这个
 * collation 下视为相同，`mb_strtolower()` 却认为它们不同，导致批内去重/
 * TargetGuard 冲突判断都漏判，实际写库时才被 MySQL 的 `uk_name` 悄悄顶替。
 *
 * 直接交给数据库算：`WEIGHT_STRING(... COLLATE utf8mb4_0900_ai_ci)` 是 MySQL
 * 内部排序/比较用的权重串，两个值在该 collation 下"相同"当且仅当权重串相同——
 * 用它做比较键，天然和唯一索引的判重逻辑保持一致，不需要在 PHP 里猜测/复刻
 * collation 规则。
 */
final class CollationKey
{
    /**
     * @param array<int, string> $values
     *
     * @return array<string, string> 以原始值为 key、比较键（HEX 编码，便于当数组 key/落报告文本）为 value；
     *                                多个原始值折叠到同一比较键时，后者会覆盖前者，调用方按需处理
     */
    public static function keys(array $values): array
    {
        $unique = array_values(array_unique($values));
        if ($unique === []) {
            return [];
        }

        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();

        $result = [];
        foreach ($unique as $value) {
            $rows = $connection->query(
                "SELECT HEX(WEIGHT_STRING(CONVERT(? USING utf8mb4) COLLATE utf8mb4_0900_ai_ci)) AS k",
                [$value],
            );
            $result[$value] = (string) $rows[0]['k'];
        }

        return $result;
    }

    public static function key(string $value): string
    {
        return self::keys([$value])[$value] ?? '';
    }

    /**
     * 真正的批量版本：`keys()` 名字上说"批量"，实现仍是每个值单发一条
     * `SELECT`；表很大（如 `mac_user` 十万行级）时这会是十万级的单条查询。
     * 这里改成每 `$chunkSize` 个值拼一条 `UNION ALL SELECT ? ...` 派生表
     * 一次性求权重串，把查询数从"值的个数"降到"值的个数 / $chunkSize"，
     * 结果与逐个调用 `key()`/`keys()` 完全一致（独立审核 7E 返工 P2-4）。
     * 不改 `keys()`/`key()` 本身，`AdminStep`/`TypeStep` 等既有调用方不受影响。
     *
     * @param array<int, string> $values
     * @param positive-int       $chunkSize
     *
     * @return array<string, string> 以原始值为 key、比较键（HEX 编码）为 value
     */
    public static function keysBatched(array $values, int $chunkSize = 500): array
    {
        $unique = array_values(array_unique($values));
        if ($unique === []) {
            return [];
        }

        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();

        $result = [];
        foreach (array_chunk($unique, max(1, $chunkSize)) as $chunk) {
            $selects = [];
            $binds   = [];
            foreach ($chunk as $i => $value) {
                $selects[] = ($i === 0 ? 'SELECT' : 'UNION ALL SELECT') . ' ? AS val';
                $binds[]   = $value;
            }

            $sql  = 'SELECT val, HEX(WEIGHT_STRING(CONVERT(val USING utf8mb4) COLLATE utf8mb4_0900_ai_ci)) AS k FROM (' . implode(' ', $selects) . ') AS t';
            $rows = $connection->query($sql, $binds);
            foreach ($rows as $row) {
                $result[(string) $row['val']] = (string) $row['k'];
            }
        }

        return $result;
    }
}
