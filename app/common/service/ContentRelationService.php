<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;

/**
 * 影片 / 文章 / 漫画的关联内容。
 * 权威存储 `content_relation`，按来源 `(src_mid, src_id)` 全量替换，数组顺序即 `sort`（0 起）。
 *
 * 一项是 `{dst_mid, dst_id}` 或 `{dst_mid, dst_name}`：
 * - `dst_id` 必须是正整数且命中 `dst_mid` 对应表的真实行，否则 422——与专题 `relations` 同一口径（`TopicService::normalizeRelations()`）；
 * - `dst_name` 是 v10 允许的名称项：v10 的这些字段是自由逗号串，`Vod.php:313-320` 全是数字按 `vod_id IN`、否则按名称 `LIKE`。
 *   v10 迁移把每一项都存成 `dst_id=0, dst_name=<原项>`（`migration/step/VodStep.php`），后台保存时原样带回，
 *   不因为站长没动过的旧项（名称、已删掉的 ID）在保存时报错。前台 v10 兼容层按 `IF(dst_id>0, dst_id, dst_name)` 拼回原串，
 *   两种项都按 `sort` 进同一个串。
 *
 * 同一 `(dst_mid, dst_id)` 或 `(dst_mid, dst_name)` 重复出现时静默去重（保留首次出现的位置），同专题。
 */
final class ContentRelationService
{
    use ConcernsStrictIntegers;

    public const MAX_RELATIONS = 500;

    /** 目标模块 => 表名。 */
    private const TABLES = [1 => 'vod', 2 => 'art', 12 => 'manga'];

    /**
     * @param list<int> $allowedDstMids
     *
     * @return list<array{dst_mid: int, dst_id: int, dst_name: string}>
     */
    public function normalize(mixed $raw, array $allowedDstMids): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::MAX_RELATIONS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $seen   = [];
        $result = [];
        foreach ($raw as $item) {
            if (!is_array($item) || array_is_list($item) || !array_key_exists('dst_mid', $item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $keys = array_keys($item);
            sort($keys);
            if ($keys !== ['dst_id', 'dst_mid'] && $keys !== ['dst_mid', 'dst_name']) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (!is_int($item['dst_mid']) || !in_array($item['dst_mid'], $allowedDstMids, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $dstMid = $item['dst_mid'];

            if (array_key_exists('dst_id', $item)) {
                if (!$this->strictPosInt($item['dst_id']) || (int) $item['dst_id'] > 4294967295) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $dstId = (int) $item['dst_id'];
                if (Db::name(self::TABLES[$dstMid])->where('id', $dstId)->find() === null) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $key   = $dstMid . ':id:' . $dstId;
                $entry = ['dst_mid' => $dstMid, 'dst_id' => $dstId, 'dst_name' => ''];
            } else {
                $name = is_string($item['dst_name']) ? trim($item['dst_name']) : '';
                if ($name === '' || mb_strlen($name, 'UTF-8') > 255 || str_contains($name, ',')) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $key   = $dstMid . ':name:' . $name;
                $entry = ['dst_mid' => $dstMid, 'dst_id' => 0, 'dst_name' => $name];
            }

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[]   = $entry;
        }

        return $result;
    }

    /**
     * 按来源先删后插（调用方在自己的写事务里调用）。
     *
     * @param list<array{dst_mid: int, dst_id: int, dst_name: string}> $relations
     */
    public function write(int $srcMid, int $srcId, array $relations): void
    {
        Db::name('content_relation')->where('src_mid', $srcMid)->where('src_id', $srcId)->delete();

        foreach ($relations as $sort => $relation) {
            Db::name('content_relation')->insert([
                'src_mid'  => $srcMid,
                'src_id'   => $srcId,
                'dst_mid'  => $relation['dst_mid'],
                'dst_id'   => $relation['dst_id'],
                'dst_name' => $relation['dst_name'],
                'sort'     => $sort,
            ]);
        }
    }

    /**
     * @return list<array{dst_mid: int, dst_id: int, dst_name: string}>
     */
    public function read(int $srcMid, int $srcId): array
    {
        $rows = Db::name('content_relation')
            ->where('src_mid', $srcMid)->where('src_id', $srcId)
            ->order('sort', 'asc')->order('id', 'asc')
            ->field('dst_mid,dst_id,dst_name')
            ->select()->toArray();

        return array_values(array_map(static fn (array $row): array => [
            'dst_mid'  => (int) $row['dst_mid'],
            'dst_id'   => (int) $row['dst_id'],
            'dst_name' => (string) $row['dst_name'],
        ], $rows));
    }
}
