<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 12「后台管理全集」计划任务包 12B「仪表板」：不新建表——聚合数据
 * 只进 Valkey（取舍 6），不落 MySQL。
 *
 * 唯一需要的一次 DDL/DML 是给 `schedule_lock` 补种一行：`ScheduleRegistry`
 * 新增了 `dashboard_refresh` key（{@see \app\common\service\schedule\
 * ScheduleRegistry}），而 `schedule_lock` 是阶段 12F 的迁移
 * （`20260918001301_create_schedule_tables.php`）按 `ScheduleRegistry::
 * keys()` 播种的。
 *
 * **必须做存在性检查，不能无条件 insert（开发/测试实际踩过的坑）**：
 * `20260918001301` 的 `up()` 是 `foreach (ScheduleRegistry::keys() as
 * $key) { insert }`——这行代码在**迁移执行的那一刻**才会真正求值
 * `ScheduleRegistry::keys()`，不是把当时（12F 写这条迁移时）的返回值
 * 冻结进迁移文件。这意味着：**任何一次从零开始跑全部迁移的场景**（全新
 * 安装、CI、本仓库的测试栈——`tests/Pest.php` 的 `dbAvailable()` 对空库
 * 会跑一次 `migrate:run` 补齐全部表结构），`20260918001301` 跑到的
 * `ScheduleRegistry::keys()` 已经是**现在**的代码（含本次新增的
 * `dashboard_refresh`），会自己把这一行也种上；本迁移如果无条件
 * `insert()`，会在这种"从零迁移"场景下撞主键唯一索引（`schedule_lock`
 * 是 `schedule_key` 作主键）。反过来，对**已经在 12F 迁移之后、本迁移
 * 之前** 就跑过 `20260918001301`（当时 `ScheduleRegistry` 还没有
 * `dashboard_refresh`）的既有库（如 <部署服务器>），`20260918001301` 早就
 * 执行完毕、不会重跑，这一行确实缺失，需要本迁移真的把它插进去。
 *
 * 两种场景本迁移都要正确处理，因此 `up()` 先查是否已存在，只在缺失时才
 * 插入——存在性检查判的是"表里有没有这一行"这个事实，不是"是哪条迁移放
 * 进去的"，天然覆盖两种场景，不需要区分。`down()` 不做对称的存在性检查、
 * 直接无条件 `DELETE`：删除一个不存在的行本身不报错（影响 0 行），且
 * "把 `dashboard_refresh` 这一行从表里去掉"这个效果不该关心它当初是被
 * 本迁移插入的、还是被 `20260918001301` 顺带插入的——回滚本迁移就是要让
 * 这一行不在表里，两种起源都要能达成这个终态。
 *
 * `ScheduleService::trigger()` 对不存在的锁行直接抛 `RuntimeException`
 * （"schedule_lock 缺少 key=... 的行，迁移与注册表不一致"）——这不是一条
 * 防御性代码，是真的会在生产环境触发的路径：站长在后台「定时任务管理」页
 * 点 `dashboard_refresh` 的手动触发按钮时就会命中，所以 <部署服务器> 这类既有库
 * 补迁移是真实需求，不是可以跳过的形式主义。
 *
 * 用 `up()`/`down()` 而非 `change()`：同 `20260918001301` 的既定理由，
 * `change()` 内的 `insert()` 不会被 phinx 自动逆向。
 */
final class SeedDashboardScheduleLock extends Migrator
{
    private const SCHEDULE_KEY = 'dashboard_refresh';

    public function up(): void
    {
        $existing = $this->fetchRow(
            "SELECT `schedule_key` FROM `schedule_lock` WHERE `schedule_key` = '" . self::SCHEDULE_KEY . "'",
        );
        if ($existing !== false) {
            // 已经被 20260918001301 动态播种过（见类文档「从零迁移」场景），
            // 跳过，不重复插入。
            return;
        }

        $this->table('schedule_lock')->insert([
            'schedule_key'   => self::SCHEDULE_KEY,
            'status'         => 'idle',
            'current_run_id' => null,
            'updated_at'     => date('Y-m-d H:i:s'),
        ])->saveData();
    }

    public function down(): void
    {
        $this->execute("DELETE FROM `schedule_lock` WHERE `schedule_key` = '" . self::SCHEDULE_KEY . "'");
    }
}
