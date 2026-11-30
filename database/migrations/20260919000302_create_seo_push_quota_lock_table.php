<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * SEO 推送每日配额的锁载体表（阶段 13「系统设置与外部整合」计划任务包
 * 13E「SEO 推送」，v11 取舍 9，独立审核 P1-1 返工）：只用来在
 * `SeoPushService::register()` 里锁「一行确定存在的行」，不存任何计数。
 *
 * **修的是什么问题**：原先的写法是在事务内对
 * `SELECT COUNT(*) FROM seo_push_task WHERE created_at IN [今天,明天) FOR
 * UPDATE` 加锁——如果这个时间范围内当天还没有任何 `seo_push_task` 行
 * （比如某天第一次登记），InnoDB 对一个空范围只能加**间隙锁**（gap
 * lock），两个并发事务各自先拿到互相兼容的间隙锁，再各自 `INSERT` 进
 * 同一间隙所需的插入意向锁与对方的间隙锁互斥，就是教科书式的
 * 「先 `SELECT ... FOR UPDATE` 空区间、再 `INSERT` 进同一区间」死锁
 * （`SQLSTATE[40001]`），而不是让其中一个请求干净地拿到 429。
 *
 * **为什么不是 `CollectRunService::start()` 那类锁**：`CollectRunService`
 * 锁的是一行**已经存在**的父行主键（行锁，没有歧义）；本表修复前的写法
 * 锁的是一个**可能为空的时间范围**（可能落进间隙锁），两者不是同一类锁，
 * 不能互相类比。
 *
 * **修法**：`register()` 里先对本表 `INSERT ... ON DUPLICATE KEY UPDATE
 * quota_date = VALUES(quota_date)`（同 `ConfigService::update()`/
 * `ShareService::store()` 的既定幂等写法），确保「今天」这一行确定
 * 存在，再 `SELECT ... FOR UPDATE` 锁这一行——这时候锁的就是
 * `CollectRunService::start()` 那种「已存在主键行」的行锁，把同一天的
 * 并发登记请求正常串行化排队，而不是死锁。真正的配额判定仍然用
 * `seo_push_task` 的实际行数 `COUNT(*)`，但这个 `COUNT` 语句本身**仍然
 * 要用 `lock(true)`**（`SELECT ... FOR UPDATE`）——不是为了互斥（互斥已
 * 经由上面那行锁保证），而是为了绕开 REPEATABLE READ 的一致性读快照：
 * 实测踩过一次坑，事务的快照在**第一条语句**（上面那行锁的
 * `INSERT`/`SELECT FOR UPDATE`）时就已经确定，之后同一事务里的**普通**
 * （非锁定）查询会复用那个旧快照，即使此刻别的事务已经提交了新数据，
 * 普通 `COUNT` 依然会读到旧快照下的行数——两个并发 worker 都会读到
 * `usedToday=0`，即使先完成的那个已经真的提交了任务行，配额又变回没
 * 拦住。`lock(true)` 是锁定读，永远读最新已提交数据，绕开这个快照；此时
 * 用 `lock(true)` 不会重新引入死锁，因为并发访问已经被前面的行锁完全
 * 串行化，不会有第二个事务同时到达这里跟自己抢空区间的间隙锁。
 *
 * **只用单列主键 `quota_date`，不建自增 `id` + 单独唯一索引**：
 * `ConfigService::SCOPES` 那份文档（独立审核第二轮 P3-2）记录过另一类
 * 已知问题——表如果同时有一个自增主键 `id` 和一个单独的唯一索引（如
 * `uk_scope_name`），并发 `INSERT ... ON DUPLICATE KEY UPDATE` 到同一个
 * 尚不存在的唯一键，仍然可能产生 `1213 Deadlock`（需要
 * `withDeadlockRetry()` 兜底）。本表故意只有 `quota_date`一列、直接拿它
 * 当主键，不产生「自增主键 + 独立唯一索引」这种两个索引的组合，规避的
 * 是同一类问题，不需要再叠加一层重试。
 *
 * **不存计数**：本表只有 `quota_date` 一列，没有任何「今天已用多少配额」
 * 之类的字段——配额的唯一真相永远是 `seo_push_task` 的实际行数，避免
 * 引入第二份可能与实际行数脱节的计数状态（同 20260919000301 迁移文档
 * 里「不另建计数器表」的既定取舍，这里只是把「锁的对象」换掉，没有改变
 * 「配额真相只有一份」这条原则）。
 */
final class CreateSeoPushQuotaLockTable extends Migrator
{
    public function change(): void
    {
        $this->table('seo_push_quota_lock', ['id' => false, 'primary_key' => 'quota_date', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => 'SEO 推送每日配额锁载体（每个日历日一行，只用来在 register() 里锁一行确定存在的行，不存计数）'])
            ->addColumn('quota_date', 'date', ['null' => false, 'comment' => '配额对应的日历日（服务器本地时区）'])
            ->create();
    }
}
