<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 通用上传与附件台账（阶段 13「系统设置与外部整合」计划任务包 13A，v11
 * 取舍 4/5）。`annex` 表由 schema 快照（`20260910000002_create_admin_tables.php`）
 * 建出但此前从未被任何代码写入——本迁移在既有列（`disk`/`path`/`size`/
 * `mime`/`ext`/`created_at`）基础上补齐取舍 4/5 需要的列，不新建表。
 *
 * - `hash`：内容 sha256 十六进制（重编码/落盘之后的最终字节，不是用户
 *   上传的原始字节——取舍 3 要求图片一律重编码，哈希理应对"最终会被
 *   下载到的那份内容"负责）。唯一索引做秒传去重：同一内容第二次上传
 *   直接复用已有行，不重复占用对象存储空间。MySQL 唯一索引允许多个
 *   `NULL`（v10 迁移历史数据没有 hash，允许为 `NULL` 不参与去重）。
 * - `original_name`：原始文件名，仅供台账展示，经 `FormatCharGuard` +
 *   长度截断净化后落库（取舍 4：不作为存储路径的一部分）。
 * - `mid`/`rid`：引用来源，沿用 `comment`/`share_log` 等既有表的同一
 *   取值空间（`1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga`），
 *   业务侧登记引用时二者一并写入；均为 `NULL` 表示尚未被引用，是
 *   `annex:prune` 判定孤儿的依据。
 *
 * up/down 均由 `change()` + `update()` 自动生成对称的反向操作
 * （phinx 对 `addColumn`/`addIndex` 的标准可逆语义），重复执行
 * `migrate:run` 不会重复建列（phinx 按已应用的迁移版本表跳过）。
 */
final class AddHashAndReferenceToAnnex extends Migrator
{
    public function change(): void
    {
        $this->table('annex')
            ->addColumn('hash', 'char', [
                'limit'   => 64,
                'null'    => true,
                'default' => null,
                'comment' => '内容 sha256 十六进制（重编码/落盘后的最终字节），秒传去重键，历史数据允许 NULL',
                'after'   => 'path',
            ])
            ->addColumn('original_name', 'string', [
                'limit'   => 255,
                'null'    => false,
                'default' => '',
                'comment' => '原始文件名（净化后仅供台账展示，不参与存储路径生成）',
                'after'   => 'ext',
            ])
            ->addColumn('mid', 'tinyinteger', [
                'signed'  => false,
                'null'    => true,
                'default' => null,
                'comment' => '引用来源模块 1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga，NULL=尚未被引用',
                'after'   => 'original_name',
            ])
            ->addColumn('rid', 'integer', [
                'signed'  => false,
                'null'    => true,
                'default' => null,
                'comment' => '引用来源记录 ID（含义随 mid），NULL=尚未被引用',
                'after'   => 'mid',
            ])
            ->addIndex(['hash'], ['name' => 'uk_hash', 'unique' => true])
            ->addIndex(['mid', 'rid'], ['name' => 'idx_mid_rid'])
            ->addIndex(['mid', 'created_at'], ['name' => 'idx_mid_created'])
            ->update();
    }
}
