<?php

declare(strict_types=1);

namespace migration\support;

use migration\Report;
use migration\ReportCode;

/**
 * `TargetGuard` 的 5 类判定（地基计划第 25/34 条）对 vod 系列步骤的 SQL 化
 * 版本（阶段 2E2 计划做法第 1 条）：`type`/`admin`/`user_group` 那份实现
 * 一次性把目标表 `select()->toArray()` 整表读进 PHP 数组做 diff——vod 系列
 * 十万行级，禁止这么做。这里改成纯函数：调用方（`migration\step\VodStep`
 * 等）负责按 id/复合键分页查询源库/目标表/账本表（`Ledger` 的表后端方法），
 * 每页固定大小、处理完即丢弃，本类只对「已经查好的一页」做判断、写报告。
 *
 * 5 类判定与地基计划第 25/34 条完全对应：
 * 1. 目标表非空但账本完全没有记录 → `checkEmptyLedgerButNonEmptyTarget()`；
 * 2. 目标表某行的业务键不在账本里 → `checkTargetPage()` 分支 (b)；
 * 3. 账本有记录但本次源库已经没有这个键了 → `checkTargetPage()` 分支 (c)；
 * 4. 账本有记录、源库也还在，但目标行内容哈希对不上 → `checkTargetPage()`
 *    分支 (d)，`target_modified`；
 * 5. 账本有记录、源库也还在，但目标表已经没有这一行 → `checkLedgerPage()`，
 *    `target_deleted`。
 *
 * vod 系列的目标表除主键外没有其它唯一约束（不像 `admin.name`/`type.en`），
 * 地基版 `TargetGuard` 的第 6 类「唯一键冲突」（`target_conflict`）在这里不
 * 适用，本类不提供。
 */
final class ChunkedTargetGuard
{
    /**
     * 判定 1：目标表非空，但账本一行都没有——整张表都不可信任。
     */
    public static function checkEmptyLedgerButNonEmptyTarget(
        Report $report,
        string $step,
        string $sourceTable,
        bool $targetTableNonEmpty,
        bool $ledgerEmpty,
    ): bool {
        if ($targetTableNonEmpty && $ledgerEmpty) {
            $report->error(
                $step,
                ReportCode::TARGET_NOT_EMPTY,
                $sourceTable,
                0,
                "目标表 `{$step}` 已有数据，但未找到本步骤的迁移账本记录（migration_ledger 表 step={$step}），"
                . '可能是迁移前就存在的数据，为避免覆盖已中止，本步骤不写入任何行',
            );

            return false;
        }

        return true;
    }

    /**
     * 判定 2/3/4：目标表「一页」现有行，逐行核对账本与源库。
     *
     * @param array<int, array{key: string, id: int|string, attributes: array<string, mixed>}> $targetPage 目标表这一页的行
     * @param array<string, string> $ledgerHashes rkey => hash，只含本页涉及的账本记录
     * @param array<array-key, bool> $sourceExists rkey => 本次源库是否仍存在该业务键，只含本页涉及的
     */
    public static function checkTargetPage(
        Report $report,
        string $step,
        string $sourceTable,
        array $targetPage,
        array $ledgerHashes,
        array $sourceExists,
    ): bool {
        $ok = true;

        foreach ($targetPage as $row) {
            $key = $row['key'];

            if (!array_key_exists($key, $ledgerHashes)) {
                $report->error(
                    $step,
                    ReportCode::TARGET_NOT_EMPTY,
                    $sourceTable,
                    $row['id'],
                    "目标表 `{$step}` 的 {$row['id']} 不在迁移账本记录内，疑似是 v11 后台手工新增/其它渠道写入的数据（不是本 CLI 迁移写入的），"
                    . '为避免覆盖已中止，本步骤不写入任何行；不提供覆盖开关',
                );
                $ok = false;

                continue;
            }

            if (!($sourceExists[$key] ?? false)) {
                $report->error(
                    $step,
                    ReportCode::TARGET_NOT_EMPTY,
                    $sourceTable,
                    $row['id'],
                    "目标表 `{$step}` 的 {$row['id']} 曾经由本 CLI 迁移写入（在账本记录内），但本次源库中已经不存在这个业务键，"
                    . '为避免覆盖已中止，本步骤不写入任何行；不提供覆盖开关',
                );
                $ok = false;

                continue;
            }

            $currentHash = RowHash::compute($row['attributes']);
            if ($currentHash !== $ledgerHashes[$key]) {
                $report->error(
                    $step,
                    ReportCode::TARGET_MODIFIED,
                    $sourceTable,
                    $row['id'],
                    "目标表 `{$step}` 的 {$row['id']} 自上次迁移后被修改过，"
                    . '为避免覆盖站长的改动已中止，本步骤不写入任何行；不提供覆盖开关',
                );
                $ok = false;
            }
        }

        return $ok;
    }

    /**
     * 判定 5：账本「一页」记录，反查源库/目标表是否都还在——目标表被站长
     * 直接删除的行只能这样查出来（分页遍历目标表现存的行天然覆盖不到）。
     *
     * @param array<int, array{key: string, id: int|string}> $ledgerPage
     * @param array<array-key, bool> $sourceExists rkey => 源库是否仍存在，只含本页涉及的
     * @param array<array-key, bool> $targetExists rkey => 目标表是否仍存在，只含本页涉及的
     */
    public static function checkLedgerPage(
        Report $report,
        string $step,
        string $sourceTable,
        array $ledgerPage,
        array $sourceExists,
        array $targetExists,
    ): bool {
        $ok = true;

        foreach ($ledgerPage as $row) {
            $key = $row['key'];

            if (($sourceExists[$key] ?? false) && !($targetExists[$key] ?? false)) {
                $report->error(
                    $step,
                    ReportCode::TARGET_DELETED,
                    $sourceTable,
                    $row['id'],
                    "目标表 `{$step}` 的 {$row['id']} 曾经由本 CLI 迁移写入（在账本记录内），本次源库中仍然存在，"
                    . '但目标表里已经找不到这一行，疑似站点所有者直接删除了这一行，为避免覆盖站长的删除操作已中止，'
                    . '本步骤不写入任何行；不提供覆盖开关',
                );
                $ok = false;
            }
        }

        return $ok;
    }
}
