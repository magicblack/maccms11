<?php

declare(strict_types=1);

namespace migration\support;

use migration\Report;
use migration\ReportCode;
use think\facade\Db;

/**
 * 迁移互斥锁（独立审核第三轮 P3-7，第四轮 P3-4 修订粒度）：判定（TargetGuard）
 * 与写入之间存在竞态——两个 `v10:migrate` 进程同时跑，各自的判定都可能在对方
 * 写入之前完成、都判定"允许写入"，然后交替写入产生不可预期的结果。用 MySQL
 * `GET_LOCK()` 做一个跨进程的命名锁，持锁期间内完成"判定 + 写入"整个过程，
 * 未能拿到锁的一方直接放弃、不写任何东西。
 *
 * 粒度是整次 `v10:migrate` 运行（不是单个步骤）：只在 `app\common\command\
 * V10Migrate::execute()` 里调用一次，包住本次要跑的全部步骤（`--step=X` 时
 * 就是那一个步骤）——独立审核第四轮 P3-4：此前的实现是每个 Step::run() 各自
 * 调用一次，与本类文档一直宣称的"整次迁移"粒度不符（两个进程各自跑不同的
 * `--step` 时，因为锁名相同、粒度是单步骤，反而可能被误判为互斥，或者反过来，
 * 同一进程内多步骤之间的窗口期没有被同一把锁连续覆盖）；`migration\step\*Step`
 * 里不再调用本类。
 *
 * `GET_LOCK()`/`RELEASE_LOCK()` 是会话级的：谁的连接调用 `GET_LOCK()` 成功，
 * 只有同一条连接后续调用 `RELEASE_LOCK()` 才能释放（连接断开时 MySQL 也会自动
 * 释放），因此这里固定用默认目标连接（`Db::connect()`），不能每次都重新连接。
 *
 * 锁名按库隔离：`GET_LOCK()` 的作用域是整个 MySQL 服务器、不分库，
 * 常量锁名会让同一台 MySQL 上不同库（测试的共享 MySQL 每个项目一个库）的迁移互相
 * 挡住。锁名是 {@see self::PREFIX} + 当前连接 `DATABASE()` 的 md5——同一个库仍然
 * 互斥；用 md5 是因为 MySQL 用户锁名上限 64 字符，直接拼库名可能超长。
 */
final class MigrationLock
{
    private const PREFIX = 'cmsai:v10-migrate:';

    // 独立审核第四轮 P3-8：锁现在覆盖的是整次迁移运行，不再对应某一张源表，
    // LOCK_NOT_ACQUIRED 的 source_table 统一填这个固定值（代表"整个 v10 源库/
    // 本次迁移"），不再像第三轮那样直接拿调用方传的 $step 复用当 source_table。
    private const WHOLE_RUN_SOURCE_TABLE = 'v10';

    /**
     * 尝试立即获取锁（不等待，`GET_LOCK(name, 0)`）；拿到就执行 `$body()`，
     * 无论成功失败都会在 `finally` 里释放锁；拿不到直接报 error、不执行 `$body()`。
     */
    public static function run(Report $report, string $step, callable $body): void
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $database   = $connection->query('SELECT DATABASE() AS db');
        $name       = self::PREFIX . md5((string) ($database[0]['db'] ?? ''));
        $rows       = $connection->query('SELECT GET_LOCK(?, 0) AS locked', [$name]);
        $acquired   = (int) ($rows[0]['locked'] ?? 0) === 1;

        if (!$acquired) {
            $report->error(
                $step,
                ReportCode::LOCK_NOT_ACQUIRED,
                self::WHOLE_RUN_SOURCE_TABLE,
                0,
                '未能获取迁移互斥锁（GET_LOCK），可能有另一个 v10:migrate 进程正在运行，本次迁移已跳过、不写入任何行',
            );

            return;
        }

        try {
            $body();
        } finally {
            $connection->query('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }
}
