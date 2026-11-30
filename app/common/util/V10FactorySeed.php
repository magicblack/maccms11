<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\v10\PlayerPayloadConverter;
use app\common\service\v10\PlayServerPayloadConverter;
use think\facade\Db;

/**
 * v10 全新安装出厂数据：任务、签到里程碑、播放器、服务器组、示例分类。原值取自
 * `resources/install/v10-factory-data.json`（maccms10 `e6fc164d` 的 `install.sql`、`initdata.sql`、`extra/vodplayer.php`、
 * `extra/vodserver.php`、`static/player/<from>.js`，来源见文件 `_source`），换算口径与对应的 `v10:migrate` 步骤相同：
 *
 * - `task`/`sign_milestone`：同 `TaskStep`/`SignMilestoneStep::transform()`，保留 v10 id；
 * - `player`/`play_server`：`PlayerPayloadConverter`/`PlayServerPayloadConverter` + 降序转升序（`max - sort`，同 `PlayerStep`）；
 * - `type`：同 `TypeStep::transformRows()`，保留 v10 id（`pid` 指向父分类 id）。
 *
 * 供两处复用：
 *   - `database/migrations/20261010210601_seed_v10_factory_data.php`（全新安装落库；`down()` 判断哪些行仍是出厂原值）；
 *   - 五个迁移步骤（`v10:migrate` 遇「账本为空 + 表里只有未改动的出厂行」时视同空表，正式迁移先清掉再迁入，做法同 #801 `DefaultDownloaderSeed`）。
 */
final class V10FactorySeed
{
    public const TABLES = ['task', 'sign_milestone', 'player', 'play_server', 'type'];

    /** 每张表比对「是否仍为出厂值」用的业务键与列（不含时间戳）。 */
    private const SPEC = [
        'task'           => ['key' => 'id', 'columns' => ['id', 'name', 'type', 'action', 'icon', 'description', 'points', 'target', 'sort', 'status'], 'json' => []],
        'sign_milestone' => ['key' => 'id', 'columns' => ['id', 'name', 'days', 'points', 'icon', 'description', 'sort', 'status'], 'json' => []],
        'player'         => ['key' => 'code', 'columns' => ['code', 'name', 'show_name', 'status', 'sort', 'target', 'parse_url', 'is_parse', 'tip', 'options'], 'json' => ['options']],
        'play_server'    => ['key' => 'code', 'columns' => ['code', 'name', 'status', 'sort', 'options'], 'json' => ['options']],
        'type'           => ['key' => 'id', 'columns' => ['id', 'name', 'en', 'sort', 'mid', 'pid', 'status', 'tpl', 'tpl_list', 'tpl_detail', 'tpl_play', 'tpl_down', 'seo_key', 'seo_des', 'seo_title', 'union_ids', 'extend', 'logo', 'pic', 'jump_url'], 'json' => ['union_ids', 'extend']],
    ];

    /** 分类被这些内容表引用时不算「只有出厂行」：替换分类会让已录入的内容指向别的分类。 */
    private const TYPE_CONTENT_TABLES = ['vod', 'art', 'manga', 'actor', 'website'];

    private const JSON_FLAGS = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES;

    /** @var array<string, mixed>|null */
    private static ?array $source = null;

    private function __construct()
    {
    }

    /**
     * 某张表的出厂行（v11 列，不含时间戳）。
     *
     * @return array<int, array<string, int|string>>
     */
    public static function rows(string $table): array
    {
        $source = self::source();

        return match ($table) {
            'task' => array_map(static fn (array $r, int|string $i): array => [
                'id'          => (int) $i + 1,
                'name'        => (string) $r['task_name'],
                'type'        => (int) $r['task_type'],
                'action'      => (string) $r['task_action'],
                'icon'        => '',
                'description' => (string) $r['task_desc'],
                'points'      => (int) $r['task_points'],
                'target'      => (int) $r['task_target'],
                'sort'        => (int) $r['task_sort'],
                'status'      => (int) $r['task_status'],
            ], $source['task'], array_keys($source['task'])),
            'sign_milestone' => array_map(static fn (array $r, int|string $i): array => [
                'id'          => (int) $i + 1,
                'name'        => (string) $r['milestone_name'],
                'days'        => (int) $r['milestone_days'],
                'points'      => (int) $r['milestone_points'],
                'icon'        => '',
                'description' => (string) $r['milestone_desc'],
                'sort'        => (int) $r['milestone_sort'],
                'status'      => (int) $r['milestone_status'],
            ], $source['sign_milestone'], array_keys($source['sign_milestone'])),
            'player'      => self::playerRows($source['player']),
            'play_server' => self::playServerRows($source['play_server']),
            'type'        => array_map(static fn (array $r): array => [
                'id'         => (int) $r['type_id'],
                'name'       => (string) $r['type_name'],
                'en'         => (string) $r['type_en'],
                'sort'       => (int) $r['type_sort'],
                'mid'        => (int) $r['type_mid'],
                'pid'        => (int) $r['type_pid'],
                'status'     => (int) $r['type_status'],
                'tpl'        => (string) $r['type_tpl'],
                'tpl_list'   => (string) $r['type_tpl_list'],
                'tpl_detail' => (string) $r['type_tpl_detail'],
                'tpl_play'   => (string) $r['type_tpl_play'],
                'tpl_down'   => (string) $r['type_tpl_down'],
                'seo_key'    => (string) $r['type_key'],
                'seo_des'    => (string) $r['type_des'],
                'seo_title'  => (string) $r['type_title'],
                'union_ids'  => '[]',
                'extend'     => (string) json_encode(is_array($r['type_extend']) && $r['type_extend'] !== [] ? $r['type_extend'] : new \stdClass(), self::JSON_FLAGS),
                'logo'       => (string) $r['type_logo'],
                'pic'        => (string) $r['type_pic'],
                'jump_url'   => (string) $r['type_jumpurl'],
            ], $source['type']),
            default => throw new \InvalidArgumentException('不是出厂数据表：' . $table),
        };
    }

    /**
     * 这一行是否仍与某条出厂行完全一致（JSON 列按解码后的值比较，不受键序、空白影响）。
     *
     * @param array<string, mixed> $row
     */
    public static function matches(string $table, array $row): bool
    {
        $spec = self::SPEC[$table];
        foreach (self::rows($table) as $seed) {
            if ((string) ($row[$spec['key']] ?? '') !== (string) $seed[$spec['key']]) {
                continue;
            }
            foreach ($spec['columns'] as $column) {
                $actual = $row[$column] ?? null;
                if (in_array($column, $spec['json'], true)) {
                    if (!is_string($actual) || self::canonical($actual) !== self::canonical((string) $seed[$column])) {
                        return false;
                    }
                } elseif ((string) $actual !== (string) $seed[$column]) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * 表里是否只有未改动的出厂行（空表不算）。`type` 另要求内容表都是空的。
     */
    public static function isPristine(string $table): bool
    {
        // 行数超过出厂数量就不可能「只有出厂行」，免得把站长的大表整表读进内存。
        $count = Db::name($table)->count();
        if ($count === 0 || $count > count(self::rows($table))) {
            return false;
        }
        if ($table === 'type') {
            foreach (self::TYPE_CONTENT_TABLES as $content) {
                if (Db::name($content)->count() > 0) {
                    return false;
                }
            }
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name($table)->select()->toArray();
        foreach ($rows as $row) {
            if (!self::matches($table, $row)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 只有出厂行时清空这张表（判定与删除在同一事务内），返回是否清理过。
     */
    public static function purgeIfPristine(string $table): bool
    {
        return (bool) Db::transaction(static function () use ($table): bool {
            if (!self::isPristine($table)) {
                return false;
            }
            Db::name($table)->where('id', '>', 0)->delete();

            return true;
        });
    }

    /**
     * 比对用的列（迁移 `down()` 拼 SELECT 用）。
     *
     * @return array<int, string>
     */
    public static function columns(string $table): array
    {
        return self::SPEC[$table]['columns'];
    }

    public static function key(string $table): string
    {
        return self::SPEC[$table]['key'];
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     *
     * @return array<int, array<string, int|string>>
     */
    private static function playerRows(array $entries): array
    {
        $max  = self::maxSort($entries);
        $rows = [];
        foreach ($entries as $entry) {
            $js        = is_string($entry['js_base64'] ?? null) ? (string) base64_decode($entry['js_base64'], true) : '';
            $converted = PlayerPayloadConverter::convert(['code' => $js] + $entry);
            $rows[]    = [
                'code'      => (string) $converted['code'],
                'name'      => (string) $converted['name'],
                'show_name' => (string) $converted['show_name'],
                'status'    => ((int) $converted['status']) === 1 ? 1 : 0,
                'sort'      => self::ascendingSort($max, (int) ($entry['sort'] ?? 0)),
                'target'    => ((int) $converted['target']) === 1 ? 1 : 0,
                'parse_url' => trim((string) $converted['parse_url']),
                'is_parse'  => ((int) $converted['is_parse']) === 1 ? 1 : 0,
                'tip'       => trim((string) $converted['tip']),
                'options'   => (string) json_encode([
                    'description' => trim((string) $converted['options']['description']),
                    'js'          => $js,
                    'i18n'        => new \stdClass(),
                ], self::JSON_FLAGS),
            ];
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     *
     * @return array<int, array<string, int|string>>
     */
    private static function playServerRows(array $entries): array
    {
        $max  = self::maxSort($entries);
        $rows = [];
        foreach ($entries as $entry) {
            $converted = PlayServerPayloadConverter::convert($entry);
            $rows[]    = [
                'code'    => (string) $converted['code'],
                'name'    => trim((string) $converted['name']),
                'status'  => ((int) $converted['status']) === 1 ? 1 : 0,
                'sort'    => self::ascendingSort($max, (int) ($entry['sort'] ?? 0)),
                'options' => (string) json_encode([
                    'description' => trim((string) $converted['options']['description']),
                    'tip'         => trim((string) $converted['options']['tip']),
                    'i18n'        => new \stdClass(),
                ], self::JSON_FLAGS),
            ];
        }

        return $rows;
    }

    /** v10 降序 → v11 升序，同 `migration\support\DictionaryField::ascendingSort()`。 */
    private static function ascendingSort(int $max, int $v10Sort): int
    {
        return max(0, min($max - $v10Sort, 65535));
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     */
    private static function maxSort(array $entries): int
    {
        $max = 0;
        foreach ($entries as $entry) {
            $max = max($max, (int) ($entry['sort'] ?? 0));
        }

        return $max;
    }

    /**
     * @return array<string, mixed>
     */
    private static function source(): array
    {
        if (self::$source === null) {
            $path    = dirname(__DIR__, 3) . '/resources/install/v10-factory-data.json';
            $decoded = json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new \RuntimeException('出厂数据文件格式错误：' . $path);
            }
            self::$source = $decoded;
        }

        return self::$source;
    }

    /**
     * MySQL JSON 列会重排对象键，比较前递归按键排序；空对象与空数组视为相同。
     */
    private static function canonical(string $json): mixed
    {
        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            self::ksortDeep($decoded);
        }

        return $decoded;
    }

    /**
     * @param array<mixed> $value
     */
    private static function ksortDeep(array &$value): void
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                self::ksortDeep($item);
            }
        }
    }
}
