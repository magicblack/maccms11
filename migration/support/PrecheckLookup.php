<?php

declare(strict_types=1);

namespace migration\support;

use app\common\util\CacheKey;
use app\common\util\V10FactorySeed;
use migration\step\MangaStep;
use migration\step\RoleStep;
use migration\step\TypeStep;
use migration\step\UserStep;
use migration\step\VodStep;
use think\facade\Db;

/**
 * 预检时「上游步骤跑完后目标库会有的值」。
 *
 * 一部分步骤的逐行转换要读目标库里上游步骤的产出（分类的 pid/mid、影片/文章/会员等 id 集合）。`v10:migrate` 按顺序跑，
 * 读到的是上游刚写好的数据；`v10:precheck` 不写库，目标表还是空的，直接读会把每一行都报成孤儿，还会因为「先判孤儿、跳过」
 * 走不到后面的 error 判定。本类**只供 `precheck()` 用**：返回「目标表现值 ∪ 上游步骤按自己的转换规则会写入的源行」，
 * 跳行规则调用上游步骤自己的方法（`TypeStep::transformRows()`、`VodStep::writableStatus()` 等），不另写一份。
 *
 * 结果按进程缓存（一次 `v10:precheck` 只算一次），`V10Precheck` 开始时 {@see self::reset()}。
 */
final class PrecheckLookup
{
    /** 源表全部行都会写入的内容（`transformRow()` 不跳行）：目标表 => [源表, 源主键]。 */
    private const ALL_ROWS = [
        'art'     => ['art', 'art_id'],
        'topic'   => ['topic', 'topic_id'],
        'actor'   => ['actor', 'actor_id'],
        'website' => ['website', 'website_id'],
    ];

    /** @var array<string, array<int|string, mixed>> */
    private static array $cache = [];

    public static function reset(): void
    {
        self::$cache = [];
    }

    /**
     * 分类 id => pid/mid：目标表已有的行优先，其余取 type 步骤会写入的行。
     *
     * @return array<int, array{pid: int, mid: int}>
     */
    public static function typeInfo(): array
    {
        if (!isset(self::$cache['type'])) {
            $result = (new TypeStep(app()->make(CacheKey::class)))->plannedTypeInfo();
            // ：全新安装的示例分类会被 type 步骤清掉，不算「目标表已有的行」。
            $factoryOnly = (new Ledger())->get('type') === null && V10FactorySeed::isPristine('type');
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $factoryOnly ? [] : Db::name('type')->field(['id', 'pid', 'mid'])->select()->toArray();
            foreach ($rows as $row) {
                $result[(int) $row['id']] = ['pid' => (int) $row['pid'], 'mid' => (int) $row['mid']];
            }
            self::$cache['type'] = $result;
        }

        /** @var array<int, array{pid: int, mid: int}> */
        return self::$cache['type'];
    }

    /**
     * 目标表 `$table`（vod/art/topic/actor/role/website/manga/user）迁移后会有的 id 集合。
     *
     * @return array<int, true>
     */
    public static function ids(string $table): array
    {
        if (!isset(self::$cache['ids:' . $table])) {
            $planned = match ($table) {
                'vod'   => (new VodStep(app()->make(CacheKey::class)))->plannedIds(),
                'manga' => (new MangaStep(app()->make(CacheKey::class)))->plannedIds(),
                'role'  => (new RoleStep(app()->make(CacheKey::class)))->plannedIds(),
                'user'  => (new UserStep())->plannedIds(),
                default => self::allSourceIds($table),
            };

            $result = [];
            foreach ($planned as $id) {
                $result[$id] = true;
            }
            foreach (Db::name($table)->column('id') as $id) {
                $result[(int) $id] = true;
            }
            self::$cache['ids:' . $table] = $result;
        }

        /** @var array<int, true> */
        return self::$cache['ids:' . $table];
    }

    /**
     * 演员名 => id：目标 actor 表现值 ∪ actor 步骤会写入的源行（actor 步骤不跳行），同名取 id 最小的，规则同 role 步骤。
     *
     * @return array<string, int>
     */
    public static function actorIdByName(): array
    {
        if (!isset(self::$cache['actor_by_name'])) {
            /** @var \think\db\Connection $connection */
            $connection = Db::connect('v10');
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            $rows  = [];
            foreach ($query->name('actor')->field(['actor_id', 'actor_name'])->select()->toArray() as $row) {
                $rows[(int) $row['actor_id']] = ['id' => (int) $row['actor_id'], 'name' => (string) $row['actor_name']];
            }
            foreach (Db::name('actor')->field(['id', 'name'])->select()->toArray() as $row) {
                $rows[(int) $row['id']] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            }
            ksort($rows);
            self::$cache['actor_by_name'] = RoleStep::indexActorsByName(array_values($rows));
        }

        /** @var array<string, int> */
        return self::$cache['actor_by_name'];
    }

    /**
     * @return array<int, int>
     */
    private static function allSourceIds(string $table): array
    {
        if (!isset(self::ALL_ROWS[$table])) {
            throw new \InvalidArgumentException('PrecheckLookup 不认识的表：' . $table);
        }
        [$source, $column] = self::ALL_ROWS[$table];

        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return array_map('intval', $query->name($source)->column($column));
    }
}
