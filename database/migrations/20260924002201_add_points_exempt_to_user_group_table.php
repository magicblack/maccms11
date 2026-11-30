<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 19「运维支撑与合规收尾」计划任务包 19N「积分购买单条内容」返工：
 * v10 `check_user_popedom()`（`application/common/controller/All.php:1173,
 * 1207, 1213` 等多处 `max($group_ids) < 3`）把"该会员组是否天然豁免积分
 * 门槛"焊死在组 id 数字阈值上（`group_id>=3` 恒被当 VIP、无条件跳过
 * `points`/`ulog` 购买检查）。v11 的会员组是数据驱动的任意组
 * （`UserGroupService`），组 id 不再有固定档位含义，不能照搬数字比较，
 * 于是把同一行为表达成会员组自己的一个布尔属性——**这一属性由本迁移
 * 新增，语义完全对应 v10 那条判断，只是判定依据从"id 是不是 >= 3"
 * 换成"该组是否被标记为豁免"**。
 *
 * 列默认 `false`（不豁免，与新增列前的行为完全一致——新增列前系统里
 * 压根没有这条豁免路径，等价于所有组默认都不豁免）。`up()` 在建列之后
 * 立即按 v10 同一条 `id>=3` 规则回填**当前已存在**的行（不管这些行是
 * 出厂种子、还是站长/`v10:migrate` 早先建的自定义组）——这样任何在本
 * 迁移执行之前就已存在、id>=3 的组，行为与升级前 v10 的语义一致；
 * 本迁移之后新建的组（含出厂种子重新播种）各自的取值由
 * `DefaultUserGroupSeed`（3 号 VIP 组 `true`，其余 `false`）与
 * `migration\step\UserGroupStep`（按源库 `group_id>=3` 换算）给出，见
 * 两者改动，不依赖这里的回填语句。
 *
 * 用 `up()`/`down()` 而非 `change()`：回填是数据操作，phinx 的自动反向
 * 只认 schema DSL 调用，`down()` 需要手写（这里只需删列，回填的数据随列
 * 一并消失，不需要额外撤销语句），写法同
 * `20260911000001_add_tag_uk_slug.php`。
 *
 * 全新安装顺序说明：本迁移版本号晚于早先的
 * `20260913000002_seed_default_user_groups.php`——从零跑 `migrate:run`
 * 时种子迁移先执行，那时 `points_exempt` 列还不存在，`DefaultUserGroupSeed::
 * rows()` 里的该键被种子迁移自己探测列是否存在后丢弃（见该文件改动），
 * 3 号 VIP 组的 `points_exempt=true` 最终由本迁移下面的回填语句补齐，
 * 不依赖种子迁移插入时就带着这一列。
 */
final class AddPointsExemptToUserGroupTable extends Migrator
{
    public function up(): void
    {
        $this->table('user_group')
            ->addColumn('points_exempt', 'boolean', [
                'null'    => false,
                'default' => false,
                'after'   => 'popedom',
                'comment' => '该组会员访问积分内容是否豁免购买（v10 group_id>=3 天然免积分的 v11 落点）',
            ])
            ->update();

        // v10 同一条阈值：id>=3 的既有组回填为豁免。
        $this->execute('UPDATE `user_group` SET `points_exempt` = 1 WHERE `id` >= 3');
    }

    public function down(): void
    {
        $this->table('user_group')
            ->removeColumn('points_exempt')
            ->update();
    }
}
