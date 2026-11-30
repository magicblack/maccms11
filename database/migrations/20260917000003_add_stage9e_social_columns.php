<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 9 任务包 9E「关注 + 私信 + 动态流」新增列/新表。
 *
 * 1. `user_pm` 补 `deleted_by_from`/`deleted_by_to` 两个独立的软删除标记
 *    （既有 `status` 列语义是"正常/管理员屏蔽"，不能借用来做"仅对操作方
 *    生效"的会话删除——一方删除会话必须不影响对方仍能看到全部消息，两个
 *    方向各自一个标记才能表达这个语义）。
 * 2. `user` 补 `follow_count`/`fans_count`（关注数/粉丝数，异步缓冲落库，
 *    见 `app\common\buffer\flusher\AdditiveCounterFlusher` 白名单新增
 *    `user` 表）与 `pm_allow_stranger`（是否允许非关注关系的陌生人私信，
 *    默认允许，会员可在个人设置里关闭——防骚扰硬性要求）。
 * 3. 新增 `user_block` 表：会员拉黑关系，供私信防骚扰判定使用。
 *
 * 可逆：`change()` 单方法，think-migration 自动生成反向操作
 * （dropColumn/dropTable）。
 */
final class AddStage9eSocialColumns extends Migrator
{
    public function change(): void
    {
        $this->table('user_pm')
            ->addColumn('deleted_by_from', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '发信人是否已删除本条（软删除，仅对发信人生效）0=否 1=是'])
            ->addColumn('deleted_by_to', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '收信人是否已删除本条（软删除，仅对收信人生效）0=否 1=是'])
            ->update();

        $this->table('user')
            ->addColumn('follow_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '关注数（异步缓冲落库，见 CounterBuffer/AdditiveCounterFlusher）'])
            ->addColumn('fans_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '粉丝数（异步缓冲落库，见 CounterBuffer/AdditiveCounterFlusher）'])
            ->addColumn('pm_allow_stranger', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '是否允许非关注关系的陌生人私信 0=否（仅互关/单向关注方可私信）1=是（默认）'])
            ->update();

        $this->table('user_block', ['id' => false, 'primary_key' => ['blocker_id', 'blocked_id'], 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '会员拉黑关系（阶段 9 任务包 9E，私信防骚扰）'])
            ->addColumn('blocker_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '拉黑发起人 -> user.id'])
            ->addColumn('blocked_id', 'integer', ['signed' => false, 'null' => false, 'comment' => '被拉黑者 -> user.id'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '拉黑时间'])
            ->addIndex(['blocked_id'], ['name' => 'idx_blocked'])
            ->create();
    }
}
