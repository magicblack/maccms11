<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `application/api/controller/Type.php`（挂 `PublicApi` trait，5 个公开
 * 动作）兼容层（阶段 19L「v10 旧入口兼容」计划批次五，设计文档第 4.3/16 节）。
 * 全部动作游客可访问（v10 没有任何 `checkLogin()` 调用）。
 *
 * **四个数据动作共用同一份分类表快照**：`LegacyApiSupport::rawTypes()`
 * 同一请求只查一次 `type` 表，`get_list`/`get_all_list`/`get_nav_types`/
 * `get_type_with_children` 各自需要的"顶级过滤 + 子分类挂载 + 排序 + 截断"
 * 全部在内存里从这一份快照加工——v10 `get_list`/`get_nav_types` 对每个
 * 顶级分类各发一次子分类查询（N+1），v11 不复刻这个查库形态，只复刻输出
 * （批次五测试要点「查库次数不随形状翻倍」，见
 * `tests/Feature/Legacy/LegacyTypeHttpTest.php` 查库计数用例）。
 *
 * v10 这四个动作**都不按 `type_status` 过滤**（隐藏分类同样下发），照抄。
 */
final class LegacyTypeApiService extends AbstractLegacyApiService
{
    /** v10 `application/api/validate/Type.php`。 */
    private const RULES = [
        'type_id' => 'number|between:1,9223372036854775807',
    ];

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'                  => self::emptyIndex(),
            'get_list'               => $this->getList($request),
            'get_all_list'           => $this->getAllList(),
            'get_nav_types'          => $this->getNavTypes($request),
            'get_type_with_children' => $this->getTypeWithChildren($request),
            default                  => null,
        };
    }

    /**
     * 顶级分类（`type_pid=0`，可再按 `type_id` 收窄），`type_sort DESC,
     * type_id DESC`（v10 `getListByCond()` 在排序串不含主键时自动追加
     * `type_id DESC`）；每行是原始整行（`type_extend` 为 JSON 原串），有
     * 子分类时追加 `child`（原始行数组，按主键序），无子分类时不出现该键。
     */
    private function getList(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, ['type_id'], $params)) !== null) {
            return $fail;
        }

        $raw  = $this->support->rawTypes();
        $rows = array_values(array_filter($raw, static fn (array $t): bool => (int) $t['type_pid'] === 0));
        if (isset($params['type_id'])) {
            $want = self::intParam($params, 'type_id', 0);
            $rows = array_values(array_filter($rows, static fn (array $t): bool => (int) $t['type_id'] === $want));
        }

        usort($rows, static fn (array $a, array $b): int => [(int) $b['type_sort'], (int) $b['type_id']] <=> [(int) $a['type_sort'], (int) $a['type_id']]);

        foreach ($rows as $i => $row) {
            $children = self::childrenOf($raw, (int) $row['type_id']);
            if ($children !== []) {
                $rows[$i]['child'] = $children;
            }
        }

        return LegacyApiEnvelope::ok(['total' => count($rows), 'rows' => $rows], LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 `Db::table('mac_type')->where(['type_pid'=>0])->column('type_id,
     * type_name,type_en')`：ThinkPHP 5 多列 `column()` 以第一列为键，JSON
     * 输出是**以 type_id 为键的对象**（不是数组）；无数据时是空数组 `[]`。
     */
    private function getAllList(): Response
    {
        $map = [];
        foreach ($this->support->rawTypes() as $id => $row) {
            if ((int) $row['type_pid'] === 0) {
                $map[$id] = ['type_id' => (int) $row['type_id'], 'type_name' => $row['type_name'], 'type_en' => $row['type_en']];
            }
        }

        return LegacyApiEnvelope::ok(['total' => count($map), 'rows' => $map], LegacyLang::t('obtain_ok'));
    }

    private function getNavTypes(Request $request): Response
    {
        $params = self::params($request);
        $ids    = self::strParam($params, 'ids');
        $num    = self::intParam($params, 'num', 0);
        $mid    = self::intParam($params, 'mid', 0);
        $parent = self::intParam($params, 'parent', 0);

        $raw  = $this->support->rawTypes();
        $rows = array_values($raw);
        if ($ids !== '') {
            $idArr = array_map('intval', explode(',', $ids));
            $rows  = array_values(array_filter($rows, static fn (array $t): bool => in_array((int) $t['type_id'], $idArr, true)));
        }
        if ($parent !== 0) {
            $rows = array_values(array_filter($rows, static fn (array $t): bool => (int) $t['type_pid'] === 0));
        }
        if ($mid > 0) {
            $rows = array_values(array_filter($rows, static fn (array $t): bool => (int) $t['type_mid'] === $mid));
        }

        $rows = self::sortAsc($rows);
        if ($num > 0) {
            $rows = array_slice($rows, 0, $num);
        }

        foreach ($rows as $i => $row) {
            $rows[$i] = $this->decorate($row);

            $children             = self::sortAsc(self::childrenOf($raw, (int) $row['type_id']));
            $rows[$i]['children'] = array_map(fn (array $c): array => $this->decorate($c), $children);
        }

        return LegacyApiEnvelope::ok(['total' => count($rows), 'rows' => $rows], LegacyLang::t('obtain_ok'));
    }

    private function getTypeWithChildren(Request $request): Response
    {
        $params = self::params($request);
        if (empty($params['type_id'])) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_type_id_required'));
        }

        $typeId = self::intParam($params, 'type_id', 0);
        $num    = self::intParam($params, 'num', 0);

        $raw    = $this->support->rawTypes();
        $parent = $raw[$typeId] ?? null;
        if ($parent === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('legacy/type_not_found'));
        }

        $parent   = $this->decorate($parent);
        $children = self::sortAsc(self::childrenOf($raw, $typeId));
        if ($num > 0) {
            $children = array_slice($children, 0, $num);
        }
        $parent['children'] = array_map(fn (array $c): array => $this->decorate($c), $children);

        return LegacyApiEnvelope::ok($parent, LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 逐行 `$v['type_link'] = mac_url_type($v, ...)` + `type_extend` 解码
     * （键序：`type_extend` 原位替换，`type_link` 追加在整行之后）。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function decorate(array $row): array
    {
        $row['type_extend'] = LegacyApiSupport::decodeExtend($row['type_extend']);
        $row['type_link']   = $this->support->typeLink($row);

        return $row;
    }

    /**
     * @param array<int, array<string, mixed>> $raw
     *
     * @return array<int, array<string, mixed>>
     */
    private static function childrenOf(array $raw, int $pid): array
    {
        return array_values(array_filter($raw, static fn (array $t): bool => (int) $t['type_pid'] === $pid));
    }

    /**
     * v10 `order('type_sort asc')`（同序时按主键，与 MySQL 按索引回表的
     * 实际顺序一致）。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private static function sortAsc(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => [(int) $a['type_sort'], (int) $a['type_id']] <=> [(int) $b['type_sort'], (int) $b['type_id']]);

        return $rows;
    }
}
