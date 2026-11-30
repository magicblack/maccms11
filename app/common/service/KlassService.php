<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\DeadlockRetry;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 扩展分类字典（阶段 1「配置入库」计划做法第 5 条，v10 各表 `*_class` 逗号串
 * 拆出的 `class` 表）。命名 `Klass`——`class` 是 PHP 保留字不能作类名，只影响
 * 类名，不影响路由路径与 API 字段命名（对外仍是 `class`/`classes`，计划
 * 「实施修订」第 6 条）。
 *
 * 唯一键 `(mid, name)`；删除仍被 `content_class` 引用的项拒绝（与
 * `TagService::delete()` 同一设计语言）。本计划只做字典 CRUD，不提供
 * `sync()`——关联表写入留给后续内容切片。
 */
final class KlassService
{
    /** @var array<int, int> */
    private const ALLOWED_MID = [0, 1, 2, 3, 8, 9, 11, 12];

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(?int $mid, int $page, int $perPage): array
    {
        $query = Db::name('class')->order('id', 'asc');
        if ($mid !== null) {
            $query->where('mid', $mid);
        }

        $total = (clone $query)->count();
        $rows  = $query->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(string $name, int $mid): array
    {
        // 独立审核第一轮 P3-3：名称规范化与 TagService 同一套规则（去首尾空白、
        // 连续空白合并成一个），复用 TagService::normalizeName() 而不是各写
        // 一份，避免两处"合并空白"的规则悄悄漂移。
        $name = TagService::normalizeName($name);
        $this->assertMidValid($mid);
        $this->assertNameValid($name);
        $this->assertNameAvailable($name, $mid, null);

        try {
            $id = Db::name('class')->insertGetId([
                'name'       => $name,
                'mid'        => $mid,
                'use_count'  => 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (DuplicateException) {
            // 独立审核第一轮 P2-1 同款并发窗口：assertNameAvailable() 是先查后插，
            // `uk_mid_name` 唯一索引兜底捕获 1062 转业务码。
            throw new ApiException(ErrorCode::ClassNameDuplicate);
        }

        return $this->findOrFail((int) $id);
    }

    /**
     * 独立审核第一轮 P3-2：改 `mid` 会让这一行原本挂在 `content_class` 上的
     * 关联失去意义（关联行的 `mid` 字段跟着内容模块走，不会跟着这次改名/
     * 改 mid 联动更新）——`content_class` 里还有引用时，禁止改 `mid`（改名字
     * 不受影响）。检查（是否被引用）与写入放进同一个事务、行锁住待改的
     * `class` 行，避免检查和写入之间的窗口期被并发插入一条新的
     * `content_class` 引用（同 `TypeService::delete()` 的处理方式）。
     *
     * @return array<string, mixed>
     */
    public function update(int $id, string $name, int $mid): array
    {
        $name = TagService::normalizeName($name);
        $this->assertMidValid($mid);
        $this->assertNameValid($name);

        Db::transaction(function () use ($id, $name, $mid): void {
            /** @var \think\db\Query $query */
            $query   = Db::name('class');
            $current = $query->where('id', $id)->lock(true)->find();

            if ($current === null) {
                throw new ApiException(ErrorCode::NotFound);
            }

            if ($mid !== (int) $current['mid']) {
                $inUse = Db::name('content_class')->where('class_id', $id)->count() > 0;
                if ($inUse) {
                    // 独立审核第二轮 P3-6：这里挡的是"改 mid"，不是"删除"——
                    // 复用 `ClassInUse`（文案"无法删除"）会让站长看着改 mid
                    // 失败的提示，误以为自己点到了删除。
                    throw new ApiException(ErrorCode::ClassMidLocked);
                }
            }

            $this->assertNameAvailable($name, $mid, $id);

            try {
                Db::name('class')->where('id', $id)->update(['name' => $name, 'mid' => $mid]);
            } catch (DuplicateException) {
                throw new ApiException(ErrorCode::ClassNameDuplicate);
            }
        });

        return $this->findOrFail($id);
    }

    /**
     * @param array<int, int> $ids
     */
    public function delete(array $ids): void
    {
        // 独立审核第一轮 P2-3：重复 id 先去重，理由同 TagService::delete()。
        $ids = array_values(array_unique($ids));

        Db::transaction(function () use ($ids): void {
            $rows = Db::name('class')->whereIn('id', $ids)->lock(true)->select()->toArray();

            if (count($rows) !== count($ids)) {
                throw new ApiException(ErrorCode::NotFound);
            }

            $inUse = Db::name('content_class')->whereIn('class_id', $ids)->count();
            if ($inUse > 0) {
                throw new ApiException(ErrorCode::ClassInUse);
            }

            Db::name('class')->whereIn('id', $ids)->delete();
        });
    }

    /**
     * `content_class` 版的 `TagService::resolveIds()`（阶段 2B「影片核心」
     * 计划做法第 2 条第 1 点：`KlassService` 需要与 `TagService` 同构的
     * `resolveIds()`/`attachIds()`，名称规范化、1062 并发兜底、按名称排序
     * 固定加锁顺序、死锁重试同一套口径）。`class` 表唯一键是 `(mid, name)`
     * 而不是全局唯一，find-or-create 必须带 `mid`；`class` 没有 `slug` 列，
     * 不需要 `TagService::slugFor()` 那一段。
     *
     * @param array<int, string> $names
     *
     * @return array<int, int>
     */
    public function resolveIds(int $mid, array $names): array
    {
        $normalized = [];
        foreach ($names as $name) {
            $value = TagService::normalizeName($name);
            if ($value !== '') {
                $normalized[] = $value;
            }
        }

        $sortedForLocking = $normalized;
        sort($sortedForLocking);

        $classIdByName = [];
        foreach ($sortedForLocking as $name) {
            if (!isset($classIdByName[$name])) {
                $classIdByName[$name] = DeadlockRetry::run(
                    fn (): int => $this->findOrCreateClassId($mid, $name),
                );
            }
        }

        $classIds = [];
        foreach ($normalized as $name) {
            $classId = $classIdByName[$name];
            if (!in_array($classId, $classIds, true)) {
                $classIds[] = $classId;
            }
        }

        return $classIds;
    }

    /**
     * `content_class` 版的 `TagService::attachIds()`：多余的关联行删除，
     * `sort` 按传入顺序从 1 编号。
     *
     * @param array<int, int> $classIds
     */
    public function attachIds(int $mid, int $rid, array $classIds): void
    {
        DeadlockRetry::run(function () use ($mid, $rid, $classIds): void {
            Db::transaction(function () use ($mid, $rid, $classIds): void {
                $existingIds = Db::name('content_class')
                    ->where('mid', $mid)->where('rid', $rid)
                    ->column('class_id');

                $toRemove = array_diff($existingIds, $classIds);
                if ($toRemove !== []) {
                    Db::name('content_class')
                        ->where('mid', $mid)->where('rid', $rid)
                        ->whereIn('class_id', $toRemove)
                        ->delete();
                }

                foreach ($classIds as $index => $classId) {
                    /** @var \think\db\Query $query */
                    $query = Db::name('content_class');
                    $query->duplicate(['sort'])->insert([
                        'mid'      => $mid,
                        'rid'      => $rid,
                        'class_id' => $classId,
                        'sort'     => $index + 1,
                    ]);
                }
            });
        });
    }

    /**
     * 按 `content_class` 实际引用数重算全部扩展分类的 `use_count`（阶段 2E2
     * v10 影片迁移计划做法第 2 条：`vod` 步骤全部块写完后统一重算，
     * 与 `TagService::recount()` 同口径——不对 `content_class` 加锁，运维手动/
     * 定时跑，瞬时偏差可接受）。
     */
    public function recount(): void
    {
        Db::transaction(function (): void {
            Db::name('class')->where('id', '>', 0)->update(['use_count' => 0]);

            /** @var \think\db\Query $query */
            $query  = Db::name('content_class');
            $counts = $query
                ->field('class_id, count(*) as cnt')
                ->group('class_id')
                ->select()
                ->toArray();

            foreach ($counts as $row) {
                Db::name('class')->where('id', (int) $row['class_id'])->update(['use_count' => (int) $row['cnt']]);
            }
        });
    }

    private function findOrCreateClassId(int $mid, string $name): int
    {
        $existing = Db::name('class')->where('mid', $mid)->where('name', $name)->find();
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        try {
            return (int) Db::name('class')->insertGetId([
                'name'       => $name,
                'mid'        => $mid,
                'use_count'  => 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (DuplicateException) {
            // 同 TagService::findOrCreateTagId()：判重与插入之间的窗口期被
            // 另一个并发调用抢先插入同名行，`lock(true)` 绕开 REPEATABLE READ
            // 快照读最新已提交数据。
            $existing = Db::name('class')->where('mid', $mid)->where('name', $name)->lock(true)->find();

            if ($existing === null) {
                throw new ApiException(ErrorCode::InternalError);
            }

            return (int) $existing['id'];
        }
    }

    private function assertMidValid(int $mid): void
    {
        if (!in_array($mid, self::ALLOWED_MID, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    private function assertNameValid(string $name): void
    {
        if ($name === '' || mb_strlen($name) > 60) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    private function assertNameAvailable(string $name, int $mid, ?int $selfId): void
    {
        $query = Db::name('class')->where('name', $name)->where('mid', $mid);
        if ($selfId !== null) {
            $query->where('id', '<>', $selfId);
        }

        if ($query->find() !== null) {
            throw new ApiException(ErrorCode::ClassNameDuplicate);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('class')->where('id', $id)->find();

        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->format($row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'        => (int) $row['id'],
            'name'      => (string) $row['name'],
            'mid'       => (int) $row['mid'],
            'use_count' => (int) $row['use_count'],
        ];
    }
}
