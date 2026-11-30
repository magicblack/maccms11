<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\ConfigService;
use think\db\Query;

/**
 * 随机排序的候选集收窄。
 *
 * `ORDER BY RAND()` 要对候选集每一行算一次随机数再整体排序，大表上代价随行数线性增长。v10 的做法：候选集行数
 * 超过窗口大小时，在候选集 `[MIN(id), MAX(id)]` 里随机取一个起点，取 `id >= 起点` 按主键升序的前「窗口大小」个 id；
 * 不足一页时再并上从头开始的前「窗口大小」个；最后只在这些 id 里 `ORDER BY RAND()`。窗口大小 `<= 0` 时不收窄。
 *
 * v10 只给影片做了这一步；v11 五个公开内容列表与 v10 模板兼容层共用本实现（随机语义不变，只是候选集很大时
 * 随机范围是一个窗口），见计划 。
 */
final class ContentListRandom
{
    /** 窗口大小：`content_list.rnd_window_size`（v10 `app.rnd_window_size`，出厂 3000）。 */
    public static function windowSize(ConfigService $configService): int
    {
        return (int) ($configService->get('content_list')['rnd_window_size'] ?? 3000);
    }

    public static function narrow(Query $query, int $perPage, int $windowSize): void
    {
        if ($windowSize <= 0 || (clone $query)->count() <= $windowSize) {
            return;
        }

        $bounds = (clone $query)->fieldRaw('MIN(id) AS min_id, MAX(id) AS max_id')->find();
        $min    = (int) ($bounds['min_id'] ?? 0);
        $max    = (int) ($bounds['max_id'] ?? 0);
        if ($min <= 0 || $max < $min) {
            return;
        }

        $start = $min < $max ? random_int($min, $max) : $min;
        $ids   = (clone $query)->where('id', '>=', $start)->order('id', 'asc')->limit($windowSize)->column('id');
        if (count($ids) < $perPage) {
            $ids = array_merge($ids, (clone $query)->order('id', 'asc')->limit($windowSize)->column('id'));
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }
    }
}
