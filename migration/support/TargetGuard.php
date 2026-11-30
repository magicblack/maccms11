<?php

declare(strict_types=1);

namespace migration\support;

use migration\Report;
use migration\ReportCode;

/**
 * 目标库覆盖保护（独立审核第二轮 P1-1，第三轮 P1-2/P2-3/P2-4 修订，第四轮 P2-1/
 * P3-2 修订）：`migrate`/`precheck` 写入/扫描某一步骤前，先确认目标表里的既有
 * 数据「可信」——依次判断：
 *
 * 1. 目标表非空但没有账本记录 → 整张表都不可信（`target_not_empty`）；
 * 2. 账本存在时，目标表里的每一行必须能在账本 `rows` 里查到（独立审核第三轮
 *    P1-2：这条检查优先于"是否在本次源库 id 集合内"——账本记录的是"上次
 *    migrate 真正写过哪些 id"，不在账本里说明这行不是本 CLI 写的，不管它的
 *    id 现在是不是也出现在本次源库里，都不能被覆盖，`target_not_empty`）；
 * 3. 账本里有记录、但本次源库 id 集合里已经没有这个 id 了（源库那边删除/失效
 *    了）→ 同样 `target_not_empty`，但 detail 文案要能跟第 2 类区分开
 *    （独立审核第三轮 P3-9）；
 * 4. 账本里有记录、id 也还在源库里，但目标行当前内容的哈希跟账本记录的不一致
 *    （站长迁移后改过这一行）→ `target_modified`（独立审核第三轮 P2-3），不
 *    提供覆盖开关；
 * 5. 账本里有记录、id 也还在源库里，但目标表里已经找不到这一行了（站长直接
 *    DELETE 了这一行）→ `target_deleted`（独立审核第四轮 P2-1），同样不提供
 *    覆盖开关——上面第 2-4 条的 foreach 只遍历「目标表现存的行」，天然覆盖不到
 *    这种"整行都没了"的情况，必须单独按账本 id 集合反查；
 * 6. 本批某行的唯一键值，与目标表「另一个 id」已有的唯一键值冲突 → `target_conflict`。
 *
 * 命中任意一条即报 error 并让调用方放弃写入本步骤。
 */
final class TargetGuard
{
    /**
     * 业务键类型（阶段 2E1 计划）：`type`/`admin`/`user_group` 用 v10 自增 id
     * （int）；`player`/`play_server`/`downloader` 没有从 v10 带过来的数字 id，
     * 改用 `code`（string）——下面的 `id` 字段因此统一放宽成 `int|string`，
     * 两类调用方共用同一套判定逻辑（`array_key_exists()`/`array_flip()` 等
     * 运算本身不区分 int/string key）。
     *
     * @param array<int, int|string> $sourceIds 本次源库全部合法行的 id/code 集合（已排除行级校验就拒绝的）
     * @param array<int, array{id: int|string, key: string|null, attributes: array<string, mixed>}> $targetRows 目标表当前已有的全部行；无唯一键约束的表（如 user_group）key 一律传 null（独立审核第四轮 P3-2：null 表示"这张表没有唯一键约束、不参与冲突检测"，空字符串 '' 是一个真实、可比较的取值——纯零宽字符等排序规则下折叠成空权重的输入会合法地产生 ''，不能再用它当"跳过检测"的哨兵）；attributes 是用于比对哈希的列值（须与写入时 RowHash::compute() 的入参口径一致）
     * @param array<int, array{id: int|string, key: string|null}> $incomingRows 本批经过转换（含去重）后即将写入的行；key 同上
     */
    public function check(
        Report $report,
        string $step,
        string $sourceTable,
        array $sourceIds,
        array $targetRows,
        array $incomingRows,
    ): bool {
        $ledger = (new Ledger())->get($step);
        $ok     = true;

        if ($targetRows !== [] && $ledger === null) {
            $report->error(
                $step,
                ReportCode::TARGET_NOT_EMPTY,
                $sourceTable,
                0,
                "目标表 `{$step}` 已有数据，但未找到本步骤的迁移账本记录（config 表 scope=migration, name=v10.{$step}），"
                . '可能是迁移前就存在的数据，为避免覆盖已中止，本步骤不写入任何行',
            );
            $ok = false;
        } elseif ($ledger !== null) {
            $sourceIdSet = array_flip($sourceIds);
            $ledgerRows  = $ledger['rows'];

            foreach ($targetRows as $row) {
                $id = $row['id'];

                if (!array_key_exists($id, $ledgerRows)) {
                    $report->error(
                        $step,
                        ReportCode::TARGET_NOT_EMPTY,
                        $sourceTable,
                        $id,
                        "目标表 `{$step}` 的 id={$id} 不在迁移账本记录内，疑似是 v11 后台手工新增/其它渠道写入的数据（不是本 CLI 迁移写入的），"
                        . '为避免覆盖已中止，本步骤不写入任何行；不提供覆盖开关。先备份，确认不需要后删除该目标行及关联数据，再重跑',
                    );
                    $ok = false;

                    continue;
                }

                if (!isset($sourceIdSet[$id])) {
                    $report->error(
                        $step,
                        ReportCode::TARGET_NOT_EMPTY,
                        $sourceTable,
                        $id,
                        "目标表 `{$step}` 的 id={$id} 曾经由本 CLI 迁移写入（在账本记录内），但本次源库中已经不存在这个 id，"
                        . '为避免覆盖已中止，本步骤不写入任何行；不提供覆盖开关。先备份，确认不需要后删除该目标行及关联数据，再重跑',
                    );
                    $ok = false;

                    continue;
                }

                $currentHash = RowHash::compute($row['attributes']);
                if ($currentHash !== $ledgerRows[$id]) {
                    $report->error(
                        $step,
                        ReportCode::TARGET_MODIFIED,
                        $sourceTable,
                        $id,
                        "目标表 `{$step}` 的 id={$id} 自上次迁移后被修改过（如启用账号、改密码、改授权、改分类名等），"
                        . '为避免覆盖站长的改动已中止，本步骤不写入任何行；不提供覆盖开关。先备份，删除该目标行及关联数据，并从 config 表迁移账本摘掉该 id，再重跑',
                    );
                    $ok = false;
                }
            }

            // 独立审核第四轮 P2-1：上面的 foreach 只遍历 $targetRows（目标表现存的
            // 行），一行如果被站长直接 DELETE 了，它根本不会出现在这个 foreach
            // 里，上面三条检查全部覆盖不到——必须反过来按账本 id 集合，找出「账本
            // 有记录 + 本次源库仍存在 + 目标表已经没有这一行」的 id。
            $targetIdSet = array_flip(array_column($targetRows, 'id'));
            foreach ($ledgerRows as $id => $hash) {
                if (isset($sourceIdSet[$id]) && !isset($targetIdSet[$id])) {
                    $report->error(
                        $step,
                        ReportCode::TARGET_DELETED,
                        $sourceTable,
                        $id,
                        "目标表 `{$step}` 的 id={$id} 曾经由本 CLI 迁移写入（在账本记录内），本次源库中仍然存在，"
                        . '但目标表里已经找不到这一行，疑似站点所有者直接删除了这一行，为避免覆盖站长的删除操作已中止，'
                        . '本步骤不写入任何行；不提供覆盖开关。先备份，从 config 表迁移账本（scope 为 migration，name 为 v10.步骤名）摘掉该 id 后重跑，该行会按源库写回',
                    );
                    $ok = false;
                }
            }
        }

        $targetKeyOwners = [];
        foreach ($targetRows as $row) {
            if ($row['key'] !== null) {
                $targetKeyOwners[$row['key']][] = $row['id'];
            }
        }

        foreach ($incomingRows as $incoming) {
            if ($incoming['key'] === null) {
                continue;
            }

            foreach ($targetKeyOwners[$incoming['key']] ?? [] as $ownerId) {
                if ($ownerId !== $incoming['id']) {
                    $report->error(
                        $step,
                        ReportCode::TARGET_CONFLICT,
                        $sourceTable,
                        $incoming['id'],
                        "源库 id={$incoming['id']} 的唯一键值与目标表已有的 id={$ownerId} 冲突，"
                        . '为避免覆盖已中止，本步骤不写入任何行',
                    );
                    $ok = false;
                }
            }
        }

        return $ok;
    }
}
