<?php

declare(strict_types=1);

namespace migration\support;

use think\facade\Db;

/**
 * v10 迁移账本（独立审核第二轮 P1-1，第三轮 P1-2/P2-3 扩展）：记录每个迁移步骤
 * 「已经跑过」这件事本身，存在目标库自己的 `config` 表里（`scope='migration'`,
 * `name='v10.<step>'`），不落节点本地文件——符合仓库「无状态」铁律。
 *
 * `config.value` 是 JSON 列，落库内容为 `{finished_at, rows: {"<id>": "<hash>"}}`：
 * - `rows` 的 key 集合就是"上次迁移确实写入过的 id 集合"——TargetGuard 用它判断
 *   目标表里某个 id 是不是本 CLI 自己迁移进去的（独立审核第三轮 P1-2：这条检查
 *   优先于"是否在本次源库 id 集合内"）；
 * - `rows` 的 value 是该行写入内容的哈希（`RowHash::compute()`），重跑时用来判断
 *   目标行是否被站长在迁移之后修改过（独立审核第三轮 P2-3）。
 *
 * 键类型（阶段 2E1 计划「做法」第 3 条）：`type`/`admin`/`user_group` 的业务键是
 * v10 自增 id（整数）；`player`/`play_server`/`downloader` 三张字典表没有从 v10
 * 带过来的数字 id（v10 `extra/*.php` 只有 `from` 这个字符串标识），业务键改用
 * `code`（字符串）。`get()` 不再强制把 key 转成 `(int)`——PHP 数组本身就会把
 * "看起来像十进制整数"的字符串 key 自动转成 int（`type`/`admin`/`user_group`
 * 的行为不变），非数字字符串 key（如 `dplayer`）保持字符串，两种业务键因此
 * 可以共用同一个 `Ledger`/`TargetGuard`，不需要为字符串键另外分叉一套实现。
 */
final class Ledger
{
    private const SCOPE = 'migration';

    /**
     * @return array{finished_at: string, rows: array<int|string, string>}|null
     */
    public function get(string $step): ?array
    {
        /** @var \think\db\Query $query */
        $query = Db::name('config');
        $row   = $query->where('scope', self::SCOPE)->where('name', self::name($step))->find();

        if ($row === null) {
            return null;
        }

        $value = $row['value'];
        $value = is_string($value) ? json_decode($value, true) : $value;

        if (!is_array($value) || !isset($value['finished_at']) || !is_array($value['rows'] ?? null)) {
            return null;
        }

        $rows = [];
        foreach ($value['rows'] as $id => $hash) {
            $rows[$id] = (string) $hash;
        }

        return [
            'finished_at' => (string) $value['finished_at'],
            'rows'        => $rows,
        ];
    }

    /**
     * @param array<int|string, string> $rowHashes 本次实际写入的 id/code => 写入内容哈希
     * @param array<string, int|string> $extra     附加键，与 `finished_at`/`rows` 并列落库（：字典步骤的
     *                                             `sort_base`，见 `app\common\service\v10\V10DictSort`）；`get()` 不返回它们
     */
    public function markFinished(string $step, array $rowHashes, array $extra = []): void
    {
        $now = date('Y-m-d H:i:s');
        // JSON 对象的 key 必须是字符串，落 json_encode() 前显式转成字符串 key；
        // 读回来 (get()) 时非字符串（数字）key 由 PHP 数组自身的 key 类型转换
        // 规则转回 int，字符串（如 player 的 code）保持字符串，语义上下一致。
        $rows = [];
        foreach ($rowHashes as $id => $hash) {
            $rows[(string) $id] = $hash;
        }

        $value = json_encode(['finished_at' => $now, 'rows' => $rows] + $extra, JSON_UNESCAPED_UNICODE);

        /** @var \think\db\Query $query */
        $query = Db::name('config');
        $query->duplicate(['value', 'updated_at'])->insert([
            'scope'      => self::SCOPE,
            'name'       => self::name($step),
            'value'      => $value,
            'remark'     => 'v10 迁移账本，由 migration/ 步骤自动维护，勿手动编辑',
            'updated_at' => $now,
        ]);
    }

    /**
     * 只替换账本里已有的若干行哈希，`finished_at` 与附加键保持原样。
     * 给「本迁移自己在后续步骤里又改写了这些行」的场景用：不刷新的话，下次重跑时这些行会被误判成站长改过（`target_modified`）。
     * 账本不存在、或某个 key 不在账本里时什么也不做，不会凭空登记成「本迁移写入过」。
     *
     * @param array<int|string, string> $rowHashes id/code => 新哈希
     */
    public function refreshRows(string $step, array $rowHashes): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('config');
        $row   = $query->where('scope', self::SCOPE)->where('name', self::name($step))->find();
        if ($row === null) {
            return;
        }
        $value = is_string($row['value']) ? json_decode($row['value'], true) : $row['value'];
        if (!is_array($value) || !is_array($value['rows'] ?? null)) {
            return;
        }
        $changed = false;
        foreach ($rowHashes as $id => $hash) {
            if (array_key_exists((string) $id, $value['rows']) && $value['rows'][(string) $id] !== $hash) {
                $value['rows'][(string) $id] = $hash;
                $changed                     = true;
            }
        }
        if (!$changed) {
            return;
        }
        /** @var \think\db\Query $update */
        $update = Db::name('config');
        $update->where('scope', self::SCOPE)->where('name', self::name($step))->update([
            'value'      => json_encode($value, JSON_UNESCAPED_UNICODE),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private static function name(string $step): string
    {
        return 'v10.' . $step;
    }

    // ---- 表后端（阶段 2E2 v10 影片迁移计划做法第 1 条）----
    //
    // 上面 get()/markFinished() 是 config 表 JSON 账本，行数几十到几百的步骤
    // （type/admin/user_group、2E1 字典）继续用它。vod 系列行数十万级，
    // 不能整份读进 PHP 数组做 diff，也不能等全部块跑完才一次性 markFinished()
    // 覆盖整个账本——改成下面这组按行读写、分页扫描的方法，backed by
    // `migration_ledger` 表（见同名 migration 的类注释）。

    /**
     * 目标表是否「非空但完全没有账本记录」（TargetGuard 分支 1）：本步骤在
     * 账本表里一行都没有。
     */
    public function tableIsEmpty(string $step): bool
    {
        /** @var \think\db\Query $query */
        $query = Db::name('migration_ledger');

        return $query->where('step', $step)->count() === 0;
    }

    /**
     * 按业务键批量查账本哈希，只返回传入 keys 中确实存在的部分。调用方保证
     * `$keys` 是有界的一页（如 500-2000 个），不会整表一次查出。
     *
     * @param array<int, string> $keys
     *
     * @return array<string, string> rkey => hash
     */
    public function tableGetHashes(string $step, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        /** @var \think\db\Query $query */
        $query = Db::name('migration_ledger');

        /** @var array<string, string> $rows */
        $rows = $query->where('step', $step)->whereIn('rkey', $keys)->column('hash', 'rkey');

        return $rows;
    }

    /**
     * 按业务键批量判断是否存在于账本（不需要哈希值时比 tableGetHashes() 更
     * 直接），同样只查传入的一页 keys。
     *
     * @param array<int, string> $keys
     *
     * @return array<string, bool> rkey => 是否存在
     */
    public function tableExists(string $step, array $keys): array
    {
        $hashes = $this->tableGetHashes($step, $keys);
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = array_key_exists($key, $hashes);
        }

        return $result;
    }

    /**
     * 分页扫描账本（`target_deleted` 检测用，见 `ChunkedTargetGuard`）：按
     * `rkey` 的数据库排序游标翻页，`$afterKey` 传上一页最后一个 `rkey`（首页
     * 传空串）。每页固定 `$limit` 行，调用方处理完一页即可丢弃，不会整表
     * 常驻内存。
     *
     * @return array<int, array{rkey: string, hash: string}>
     */
    public function tablePageAfter(string $step, string $afterKey, int $limit): array
    {
        /** @var \think\db\Query $query */
        $query = Db::name('migration_ledger');
        /** @var array<int, array{rkey: string, hash: string}> $rows */
        $rows = $query->where('step', $step)
            ->where('rkey', '>', $afterKey)
            ->order('rkey', 'asc')
            ->limit($limit)
            ->field('rkey, hash')
            ->select()
            ->toArray();

        return $rows;
    }

    /**
     * 写入/更新一页账本行（`INSERT ... ON DUPLICATE KEY UPDATE`，按
     * `(step, rkey)` 幂等）。调用方在自己的分块事务内调用，一次的 `$keyHashes`
     * 大小等于该块处理的行数（有界）。
     *
     * @param array<string, string> $keyHashes rkey => hash
     */
    public function tablePutRows(string $step, array $keyHashes): void
    {
        if ($keyHashes === []) {
            return;
        }

        $now = date('Y-m-d H:i:s');
        foreach ($keyHashes as $key => $hash) {
            /** @var \think\db\Query $query */
            $query = Db::name('migration_ledger');
            $query->duplicate(['hash', 'updated_at'])->insert([
                'step'       => $step,
                'rkey'       => $key,
                'hash'       => $hash,
                'updated_at' => $now,
            ]);
        }
    }
}
