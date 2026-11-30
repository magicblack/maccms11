<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 阶段 2E2「v10 影片迁移」计划做法第 1 条：账本改为表后端。
 *
 * `type`/`admin`/`user_group`（及 2E1 字典步骤）继续用 `config` 表的 JSON
 * 账本（`migration\support\Ledger::get()`/`markFinished()`）——那几张表的
 * 行数是几十到几百级，`config.value` 单行 JSON 完全装得下。`vod` 系列
 * （官方 v10 `mac_vod` AUTO_INCREMENT 十万级）不能再把整份 `{id: hash}` 塞进
 * 一行 JSON——`v10:migrate` 分块处理时也不允许把上一次账本的全部行一次性
 * 读进 PHP 内存做 diff，因此改用一张按行存储、可用 SQL 做集合运算/翻页扫描
 * 的表。
 *
 * `step` + `rkey` 联合主键：
 * - `step`：迁移步骤名（`vod`/`vod_i18n`/`vod_play_fail`），与 `config` 账本
 *   里 `name = 'v10.<step>'` 的 `<step>` 同一个值域，只是换了存储位置；
 * - `rkey`：业务键的字符串形式——`vod` 是 `(string) vod_id`；`vod_i18n` 是
 *   `"<vod_id>:<lang>"`；`vod_play_fail` 是 `"<vod_id>:<sid>:<nid>"`（复合主键
 *   没有单一自增 id，借这个组合串当账本的行标识，与目标表自己的唯一键
 *   `(vod_id,lang)`/`(vod_id,sid,nid)` 一一对应）；
 * - `hash`：`migration\support\RowHash::compute()` 的结果，语义与地基计划
 *   第 25/26 条的行内容指纹完全一致，用于漂移检测（`target_modified`）。
 *
 * 语义对齐地基计划第 25、34 条（`TargetGuard` 的 5 类判定）：`migration\
 * support\ChunkedTargetGuard` 用本表做同样的判断，只是换成分页 SQL 查询，
 * 不整表载入 PHP 数组。
 */
final class CreateMigrationLedgerTable extends Migrator
{
    public function change(): void
    {
        $this->table('migration_ledger', [
            'id'          => false,
            'primary_key' => ['step', 'rkey'],
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => 'v10 迁移账本（表后端，供行数十万级的步骤使用，见 2026-09-11-阶段2E-v10影片迁移.md 2E2）',
        ])
            ->addColumn('step', 'string', ['limit' => 32, 'null' => false, 'comment' => '步骤名，如 vod/vod_i18n/vod_play_fail'])
            ->addColumn('rkey', 'string', ['limit' => 64, 'null' => false, 'comment' => '业务键字符串：vod=id；vod_i18n="vod_id:lang"；vod_play_fail="vod_id:sid:nid"'])
            ->addColumn('hash', 'char', ['limit' => 64, 'null' => false, 'comment' => 'RowHash::compute() 结果，sha256 十六进制'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '本行账本最近写入时间'])
            ->addIndex(['step', 'updated_at'], ['name' => 'idx_step_updated'])
            ->create();
    }
}
