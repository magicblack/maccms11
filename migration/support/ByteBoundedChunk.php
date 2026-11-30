<?php

declare(strict_types=1);

namespace migration\support;

/**
 * ：按行数与累计字节双重收口的分块。长文站点的 `mac_art` 一行正文可达十几 MB，只按行数分块（默认 500）时
 * 一块就把整表正文读进内存，原文、净化结果与写入批次同时在内存里，迁移在 256M 下 OOM。
 *
 * 先只读 id 与大字段的长度，按 id 升序累加，累计字节到 {@see self::MAX_BYTES} 就截断（每块至少一行，单行超过预算也照常处理）；
 * 调用方再按这批 id 读整行。预算 8MB：一块的原文、净化后的正文与写入数组各一份，峰值约为预算的数倍，留在 CLI 128M 以内。
 */
final class ByteBoundedChunk
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    /**
     * @param \think\db\BaseQuery $query 未加条件的新查询（已指定表）
     * @param string          $idColumn 主键列
     * @param list<string>    $columns  计入预算的大字段
     *
     * @return list<int> 下一块的 id（升序），没有更多行时为空
     */
    public static function nextIds(\think\db\BaseQuery $query, string $idColumn, array $columns, int $afterId, int $maxRows, int $maxBytes = self::MAX_BYTES): array
    {
        $length = implode(' + ', array_map(static fn (string $column): string => "COALESCE(LENGTH(`{$column}`), 0)", $columns));
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->field("`{$idColumn}` AS id, {$length} AS bytes")->where($idColumn, '>', $afterId)->order($idColumn, 'asc')->limit($maxRows)->select()->toArray();

        $ids   = [];
        $total = 0;
        foreach ($rows as $row) {
            $bytes = (int) $row['bytes'];
            if ($ids !== [] && $total + $bytes > $maxBytes) {
                break;
            }
            $ids[] = (int) $row['id'];
            $total += $bytes;
        }

        return $ids;
    }
}
