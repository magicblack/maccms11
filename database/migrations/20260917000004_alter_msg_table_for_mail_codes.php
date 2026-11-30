<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 10「通知体系」计划任务包 10B「邮件通道」：验证码存储收紧为哈希
 * （计划 v11 取舍硬性要求），并补齐 TTL/尝试次数字段。
 *
 * `msg.code` 原列宽 `varchar(10)`（`20260910000010_create_notify_tables.php`，
 * 该文件由 schema 快照生成，注释要求"以后调整结构请新增 migration，不要改
 * 本文件"）装的是明文验证码（4-10 位数字/字母）。10B 改为存
 * `hash('sha256', $code)`（64 位十六进制），原宽度装不下，本迁移把列宽放大
 * 到 `varchar(64)`；列名不变，语义变化写进列注释与本文件说明，不新开列
 * （计划原文"列名不变"的本意，但列宽确有不足，按实际情况修正）。
 *
 * 新增三列服务同一个校验流程：`scene`（区分 register/find_password 等用途，
 * 防止一个验证码跨场景复用）、`expires_at`（TTL）、`attempts`（错误尝试
 * 计数，达上限即视为作废）、`consumed_at`（已使用或已作废的时间，非 NULL
 * 即该码不再可用——校验成功、达最大尝试次数、或被同一 target+scene 的新码
 * 顶替，三种情况都会写这一列）。均只对验证码类消息（`type=0` 邮件）有意义，
 * 非验证码消息（如通知邮件副本、短信）这几列保持默认/NULL。
 *
 * 可逆：`down()` 精确撤销到原列定义（`varchar(10)` + 原注释），并删除三个
 * 新增列。幂等：`up()`/`down()` 均为一次性 DDL，phinx 按迁移版本表保证不会
 * 重复执行同一版本；`migrate:run` → `migrate:rollback` 一步 → `migrate:run`
 * 三连跑验收见交付报告。
 */
final class AlterMsgTableForMailCodes extends Migrator
{
    public function up(): void
    {
        $this->execute(
            "ALTER TABLE `msg` MODIFY COLUMN `code` varchar(64) NOT NULL DEFAULT '' "
            . "COMMENT '验证码哈希 hash(sha256,明文)，不再存明文（阶段10B 收紧）'"
        );

        $this->table('msg')
            ->addColumn('scene', 'string', [
                'limit'   => 20,
                'null'    => false,
                'default' => '',
                'after'   => 'type',
                'comment' => '验证码用途：register/find_password，非验证码消息留空',
            ])
            ->addColumn('expires_at', 'datetime', [
                'null'    => true,
                'default' => null,
                'after'   => 'code',
                'comment' => '验证码过期时间，非验证码消息为 NULL',
            ])
            ->addColumn('attempts', 'tinyinteger', [
                'signed'  => false,
                'null'    => false,
                'default' => 0,
                'after'   => 'expires_at',
                'comment' => '验证码错误尝试次数',
            ])
            ->addColumn('consumed_at', 'datetime', [
                'null'    => true,
                'default' => null,
                'after'   => 'attempts',
                'comment' => '验证码已被使用或已作废（校验成功/达最大尝试次数/被新码顶替）的时间',
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('msg')
            ->removeColumn('consumed_at')
            ->removeColumn('attempts')
            ->removeColumn('expires_at')
            ->removeColumn('scene')
            ->update();

        $this->execute(
            "ALTER TABLE `msg` MODIFY COLUMN `code` varchar(10) NOT NULL DEFAULT '' COMMENT '验证码明文'"
        );
    }
}
