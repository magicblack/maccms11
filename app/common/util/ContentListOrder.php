<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\ConfigService;
use think\db\Query;
use think\facade\Db;

/**
 * 五个公开内容列表（`/api/{vods,arts,mangas,actors,websites}` 与分类页）共用的排序口径。
 *
 * v10 `listCacheData()` 的排序字段叫 `by`，白名单 `id time time_add score hits hits_day hits_week hits_month up down
 * level rnd`，非法回落 `time`；升降序叫 `order`，只认 `asc`/`desc`，默认 `desc`。v11 的 `order` 是排序字段（沿用
 * 既有参数名），升降序是 `sort`。
 *
 * ：`rnd`（随机，= v10 `by=rnd`）。随机次序不读不写列表缓存与页面缓存（v10 `$use_rand ? null : Cache::get()`），
 * 候选集超过 `content_list.rnd_window_size` 时先圈随机 id 窗口再 `ORDER BY RAND()`，见 {@see ContentListRandom}。
 */
final class ContentListOrder
{
    /**
     * `order` 取值 => 排序列；`time` 对应 `updated_at`（v10 `*_time`），`time_add` 对应 `created_at`（v10 `*_time_add`）。
     *
     * @var array<string, string>
     */
    public const COLUMNS = [
        'time'       => 'updated_at',
        'time_add'   => 'created_at',
        'id'         => 'id',
        'hits'       => 'hits',
        'hits_day'   => 'hits_day',
        'hits_week'  => 'hits_week',
        'hits_month' => 'hits_month',
        'score'      => 'score',
        'up'         => 'up',
        'down'       => 'down',
        'level'      => 'level',
        'duration'   => 'duration',
        'episodes'   => 'episodes',
    ];

    public const RANDOM = 'rnd';

    /** 前台影片列表页（分类页、频道页）的排序链接会带出；公开 `/api/vods` 的校验白名单不含它们。 */
    public const VOD_PAGE_COMPUTED = ['duration', 'episodes'];

    /**
     * 前台影片列表页校验前剔除 `VOD_PAGE_COMPUTED`，其余取值仍交 `VodPublicListValidate` 判定。
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public static function forVodPageValidate(array $query): array
    {
        if (in_array($query['order'] ?? null, self::VOD_PAGE_COMPUTED, true)) {
            unset($query['order']);
        }

        return $query;
    }

    /** 非法取值回落 `time`（v10 同）。 */
    public static function order(?string $value): string
    {
        if ($value === self::RANDOM) {
            return self::RANDOM;
        }

        return $value !== null && array_key_exists($value, self::COLUMNS) ? $value : 'time';
    }

    /**
     * 给列表查询加排序。`rnd` 时先按窗口收窄（`$hasIds` 为真时不收窄，v10 `!isset($where['vod_id'])` 同），再随机；
     * 其余按排序列、次序键 `id` 同向。必须在最后一个筛选条件之后、`count()` 之前调用（v10 的总数同样按收窄后的条件）。
     */
    public static function apply(Query $query, string $order, string $sort, int $perPage, ConfigService $configService, bool $hasIds): void
    {
        if ($order === self::RANDOM) {
            // 窗口大小只在随机时才读（非随机列表不多一次配置读取）。
            if (!$hasIds) {
                ContentListRandom::narrow($query, $perPage, ContentListRandom::windowSize($configService));
            }
            $query->orderRaw('RAND()');

            return;
        }

        if ($order === 'duration' || $order === 'episodes') {
            if (!self::isVodQuery($query)) {
                $query->order('updated_at', $sort)->order('id', $sort);

                return;
            }
            $query->orderRaw(self::computedSql($order, $sort));

            return;
        }

        $query->order(self::COLUMNS[$order], $sort)->order('id', $sort);
    }

    /** 只认 `asc`/`desc`，其余回落 `desc`（v10 同）。 */
    public static function sort(?string $value): string
    {
        return $value === 'asc' ? 'asc' : 'desc';
    }

    /**
     * 影片时长 / 集数不是单列字符串能排对的，走表达式。非 vod 表回落更新时间。
     */
    public static function computedSql(string $order, string $sort): string
    {
        $sort = $sort === 'asc' ? 'asc' : 'desc';
        $vod  = self::quotedTable('vod');
        if ($order === 'episodes') {
            $source = self::quotedTable('vod_play_source');

            return "(SELECT s.episode_num FROM {$source} s WHERE s.vod_id = {$vod}.id ORDER BY s.sid ASC LIMIT 1) {$sort}, {$vod}.id {$sort}";
        }

        return "{$vod}.duration_seconds_is_null, {$vod}.duration_seconds {$sort}, {$vod}.id {$sort}";
    }

    private static function isVodQuery(Query $query): bool
    {
        return str_ends_with($query->getTable(), 'vod');
    }

    private static function quotedTable(string $name): string
    {
        return '`' . str_replace('`', '', Db::name($name)->getTable()) . '`';
    }
}
