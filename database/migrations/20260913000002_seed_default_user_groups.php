<?php

declare(strict_types=1);

use app\common\util\DefaultUserGroupSeed;
use think\migration\Migrator;

/**
 * 播种 `user_group` 默认三组（阶段 7「用户与账号」计划任务包 7A，协调者
 * 裁定：「实施修订」）。
 *
 * 背景：v11 新铁律"安装 = 从零跑全部 migration，不再手写 install.sql"从未
 * 补上 v10 `install.sql` 里"出厂自带游客/默认会员/VIP 三组、默认全部开放"
 * 这一环——`UserAccessService` 一旦按真实数据判权限，全新安装/测试环境的
 * `user_group` 表是空表，游客与登录会员的有效组查无定义，所有内容变成
 * "零权限恒拒"。本迁移是 7A 范围内**唯一**被批准的新增迁移（计划「零新增
 * 迁移」对本包放宽为仅此一个）。
 *
 * 三组固定 id（与 `UserAccessService::GUEST_GROUP_ID`/`DEFAULT_GROUP_ID`、
 * `UserGroupService::PROTECTED_IDS` 一致）：1 游客、2 默认会员、3 VIP，
 * `type_rules`/`popedom` 均为通配 `*`（`UserAccessService` 支持：
 * `type_rules` 含 `*` 视为命中全部分类，`popedom` 找不到具体 `type_id` 键
 * 时回退查 `*` 键）——即"安装即全部开放，站长自行收紧"，与 v10 `install.sql`
 * 出厂默认同一口径。具体字段取值见 `DefaultUserGroupSeed` 的类文档（该类是
 * 本迁移与 `tests/Pest.php::resetDbState()` 共用的唯一数据来源，不重复定义
 * 两份）。
 *
 * 幂等：
 *   - `up()` 逐行检查 `id` 是否已存在，已存在则跳过、不覆盖——避免二次执行
 *     覆盖站长已经手工调整过的组权限（含 `v10:migrate` 场景：`UserGroupStep`
 *     用 `duplicate()->insert()`，即 `INSERT ... ON DUPLICATE KEY UPDATE`
 *     真实 upsert，若 v10 源库里恰好也有 id=1/2/3 的组，`v10:migrate` 跑在
 *     本迁移之后会用 v10 真实数据覆盖种子值——这是预期行为，不是本迁移要
 *     处理的场景）。
 *   - `down()` 逐行比对当前内容与种子值是否完全一致（`DefaultUserGroupSeed::
 *     COMPARABLE_COLUMNS`，不含 `id`/时间戳），一致才删除；被站长改过的行
 *     保留并输出提示，不做静默数据丢失。
 *
 * 阶段 19N 返工新增列兼容（`points_exempt`，见迁移
 * `20260924002201_add_points_exempt_to_user_group_table.php`）：那条 ALTER
 * 的版本号晚于本迁移，全新安装从零跑 `migrate:run` 时会先执行本迁移——
 * 此刻 `user_group` 表还没有 `points_exempt` 列，`DefaultUserGroupSeed::
 * rows()`/`COMPARABLE_COLUMNS` 却已经包含它（该类是两处共用的唯一数据
 * 来源，不能只改一处）。`up()`/`down()` 都先用 `hasColumn()` 探测列是否
 * 已存在，不存在则从待写入/待比较的列集合里剔除，缺的这一列稍后由那条
 * ALTER 带着 schema 默认值（`false`）补上——不影响本迁移一直以来的行为
 * （新增列之前，`hasColumn()` 恒为 false，等价于原样）。
 */
final class SeedDefaultUserGroups extends Migrator
{
    public function up(): void
    {
        $now             = date('Y-m-d H:i:s');
        $hasPointsExempt = $this->table('user_group')->hasColumn('points_exempt');

        foreach (DefaultUserGroupSeed::rows() as $row) {
            $id       = (int) $row['id'];
            $existing = $this->fetchRow("SELECT `id` FROM `user_group` WHERE `id` = {$id}");
            if ($existing !== false) {
                continue;
            }

            if (!$hasPointsExempt) {
                unset($row['points_exempt']);
            }

            $this->table('user_group')->insert(array_merge($row, [
                'created_at' => $now,
                'updated_at' => $now,
            ]))->saveData();
        }
    }

    public function down(): void
    {
        $hasPointsExempt = $this->table('user_group')->hasColumn('points_exempt');
        $columnsList     = $hasPointsExempt
            ? DefaultUserGroupSeed::COMPARABLE_COLUMNS
            : array_values(array_diff(DefaultUserGroupSeed::COMPARABLE_COLUMNS, ['points_exempt']));

        foreach (DefaultUserGroupSeed::rows() as $seedRow) {
            $id = (int) $seedRow['id'];

            $columns = '`id`,`' . implode('`,`', $columnsList) . '`';
            /** @var array<string, mixed>|false $existing */
            $existing = $this->fetchRow("SELECT {$columns} FROM `user_group` WHERE `id` = {$id}");
            if ($existing === false) {
                continue;
            }

            // 比对逻辑（含 JSON 列的语义比较）见 DefaultUserGroupSeed::
            // matchesRow() 的类文档——与 UserGroupStep::guardTarget() 共用
            // 同一份判断，两处都要回答"这一行还是不是出厂原值"这个问题。
            // matchesRow() 对 $existing 里缺失的列（本例即列还不存在时的
            // points_exempt）自动跳过比较，不需要在这里额外处理。
            if (!DefaultUserGroupSeed::matchesRow($existing)) {
                $this->getOutput()?->writeln(
                    "<comment>user_group id={$id} 的内容已被修改，跳过删除（down 不覆盖站长改动，请手工处理）</comment>"
                );

                continue;
            }

            $this->execute("DELETE FROM `user_group` WHERE `id` = {$id}");
        }
    }
}
