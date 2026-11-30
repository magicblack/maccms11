<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use think\db\Query;
use think\facade\Db;

/**
 * v10 在主表逗号串列上的 `LIKE`/等值过滤，换成 v11 关联表后的等价写法
 * （阶段 19L「v10 旧入口兼容」计划批次五）。
 *
 * v10 的 `*_tag`/`*_class`/`vod_actor` 是主表上的逗号串列，`LIKE '%词%'` 直接
 * 作用在整串上；传进来的"词"都先经过 `format_sql_string()`（逗号、`%`、`_`
 * 等都已被剥掉），因此"整串里包含这个词"等价于"至少有一个元素包含这个词"
 * ——v11 拆成关联表后按后者查。词为空串时 v10 的 `LIKE '%%'` 匹配全部行，
 * 这里同样不加条件。
 */
final class LegacyContentFilter
{
    /**
     * `Db::name()` 的声明返回类型是 `think\db\BaseQuery`（无 `join()`），实际
     * 运行时是 `think\db\Query`，同 `RecommendService`/`AiSuggestionService`
     * 既有的处理方式，用 `@var` 显式标注给 PHPStan，不改变运行时行为。
     */
    public static function table(string $name): Query
    {
        /** @var Query $query */
        $query = Db::name($name);

        return $query;
    }

    /**
     * @param Query $query 主表（`id` 为主键）查询
     */
    public static function dictLike(Query $query, string $relTable, string $dictTable, string $dictIdColumn, int $mid, string $word): void
    {
        if ($word === '') {
            return;
        }

        $ids = self::table($relTable)->alias('r')
            ->join($dictTable . ' d', 'd.id = r.' . $dictIdColumn)
            ->where('r.mid', $mid)
            ->whereLike('d.name', '%' . $word . '%')
            ->column('r.rid');

        self::restrictIds($query, $ids);
    }

    /**
     * `vod_actor LIKE ... OR ...`（v10 `mac_like_arr()` 按逗号拆词、OR 连接）。
     *
     * @param array<int, string> $words
     */
    public static function personLike(Query $query, int $role, array $words): void
    {
        if (in_array('', $words, true)) {
            return;
        }

        $ids = Db::name('vod_person')->where('role', $role)
            ->where(static function (Query $q) use ($words): void {
                foreach ($words as $word) {
                    $q->whereOr('name', 'like', '%' . $word . '%');
                }
            })
            ->column('vod_id');

        self::restrictIds($query, $ids);
    }

    /**
     * v10 `vod_year` 是 varchar，`= '<值>'` 是字符串精确比较；v11 `year` 是
     * smallint（0 表示空）。空串只匹配"无年份"，纯数字（无前导零）按数值
     * 比较，其余形态（`2020a`、`02020`）在 v10 下与任何年份都不相等——不能
     * 交给 MySQL 做隐式数值转换（`'2020a'` 会被转成 2020 误中）。
     */
    public static function yearEquals(Query $query, string $value): void
    {
        if ($value === '') {
            $query->where('year', 0);

            return;
        }

        if (ctype_digit($value) && (string) (int) $value === $value) {
            $query->where('year', (int) $value);

            return;
        }

        $query->whereRaw('1 = 0');
    }

    /**
     * v10 `SELECT DISTINCT <kind>_class FROM mac_<kind> WHERE type_id_1=?`：
     * 每行的逗号串整串去重（不是按元素去重）。v11 逐行把关联表拼回逗号串后
     * 再去重，行按主键序。
     *
     * @return array<int, string>
     */
    public static function distinctDictStrings(string $table, int $mid, string $relTable, string $dictTable, string $dictIdColumn, int $typeId1): array
    {
        $rows = self::table($relTable)->alias('r')
            ->join($dictTable . ' d', 'd.id = r.' . $dictIdColumn)
            ->join($table . ' c', 'c.id = r.rid')
            ->where('r.mid', $mid)
            ->where('c.type_id_1', $typeId1)
            ->order('r.rid', 'asc')->order('r.sort', 'asc')
            ->field('r.rid, d.name')
            ->select()->toArray();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['rid']][] = (string) $row['name'];
        }

        return array_values(array_map(static fn (array $names): string => implode(',', $names), $grouped));
    }

    /**
     * @param array<int, mixed> $ids
     */
    public static function restrictIds(Query $query, array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn('id', $ids);
    }
}
