<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\service\legacyapi\LegacyApiSupport;
use app\common\util\CacheKey;
use think\facade\Db;

/**
 * 分类排序栏用「时长」还是「集数」。
 * 分类（含子类）里过半视频没有时长时，时长排序没有意义，改用集数排序。
 * 对齐 v10 `mac_type_vod_length_sort`，结果进 Valkey，TTL 1 小时。
 */
final class TypeVodLengthSort
{
    private const TTL = 3600;

    public function __construct(
        private readonly CacheKey $cache,
        private readonly LegacyApiSupport $types,
    ) {
    }

    public function forType(int $typeId): string
    {
        $typeId = max(0, $typeId);
        $key    = $this->cache->make('vod', '_', 'length_sort:' . $typeId);
        $cached = $this->cache->get($key);
        if ($cached === 'duration' || $cached === 'episodes') {
            return $cached;
        }

        $out = 'duration';
        try {
            $query = Db::name('vod')->where('status', 1)->whereNull('recycled_at');
            if ($typeId > 0) {
                $query->whereIn('type_id', $this->typeIds($typeId));
            }
            $row   = $query->field("COUNT(*) AS total, SUM(duration <> '') AS has_dur")->find();
            $total = (int) (is_array($row) ? ($row['total'] ?? 0) : 0);
            $has   = (int) (is_array($row) ? ($row['has_dur'] ?? 0) : 0);
            if ($total > 0 && $has * 2 < $total) {
                $out = 'episodes';
            }
        } catch (\Throwable) {
            $out = 'duration';
        }

        $this->cache->put($key, $out, self::TTL);

        return $out;
    }

    /**
     * @return list<int>
     */
    private function typeIds(int $typeId): array
    {
        $ids  = [$typeId];
        $list = $this->types->typeList();
        $grow = true;
        while ($grow) {
            $grow = false;
            foreach ($list as $row) {
                $id  = (int) ($row['type_id'] ?? 0);
                $pid = (int) ($row['type_pid'] ?? 0);
                if ($id > 0 && in_array($pid, $ids, true) && !in_array($id, $ids, true)) {
                    $ids[] = $id;
                    $grow  = true;
                }
            }
        }

        return $ids;
    }
}
