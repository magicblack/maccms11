<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\auth\LegacyPasswordVerifier;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\AdminAuthMap;
use migration\support\CollationKey;
use migration\support\Convert;
use migration\support\Dedup;
use migration\support\Ledger;
use migration\support\RowHash;
use migration\support\TargetGuard;
use think\facade\Db;

/**
 * `mac_admin` → `admin`。v10 没有唯一约束，`admin_name` 重复时追加 `-<id>` 后缀去重（映射文档第七章第 7 类）。
 *
 * **迁移后可直接登录后台（，推翻独立审核第二轮 P1-4、P2-6，依据作者 2026-10-08 裁定「任何升级后不能
 * 正常使用的问题都是不能接受的」）**：
 * - 口令：按 {@see LegacyPasswordVerifier::tagV10()} 写入（v10 旧形态加 `v10md5$` 前缀，明文先 md5），登录、改密、
 *   锁屏解锁、执行 SQL 的二次确认都用同一个校验器，旧形态登录成功后改写成 bcrypt（照 v10 `Admin.php:134-150`）。
 * - 状态：照 v10，`admin_status = 1` → 1，其余 → 0（不再一律强制禁用）。
 * - 权限：v10 `admin_id = 1` 在 `Base.php:113` 硬编码拥有全部权限 → `auth = ["*"]`；其余管理员按
 *   {@see AdminAuthMap} 把 `admin_auth` 映射成 v11 权限点（不给出比 v10 更大的权限，见该类文档）。不在映射表里、
 *   或映射为空的 token 报 `admin_auth_unmapped`（warn，逐个列出 token），其余 token 照常映射。
 *
 * **列的归属**（同 `UserStep` 的做法）：迁移后 v11 运行期会写 `password`（首登改写、改密）、`status`、`auth`、
 * `lang`、登录记录列；这些列只在本行首次写入时由迁移落库，重跑不覆盖，也不参与「站长改过」的哈希判定
 * （{@see self::MIGRATION_OWNED_COLUMNS}）。否则任何一个管理员登录过一次（口令改写），重跑就会被
 * `target_modified` 拒绝整步。
 */
final class AdminStep implements Step
{
    /** 迁移持续拥有的列：参与 TargetGuard 哈希、重跑时按源库更新；其余列只在首次插入时写入。 */
    private const MIGRATION_OWNED_COLUMNS = ['id', 'name', 'random'];

    // admin.name varchar(30)（database/migrations/20260910000002_create_admin_tables.php）。
    private const NAME_MAX_LENGTH = 30;

    public function name(): string
    {
        return 'admin';
    }

    public function precheck(Report $report): void
    {
        $prepared = $this->transformRows($this->sourceRows(), $report);
        $this->guardTarget($prepared, $report);
    }

    public function run(Report $report): void
    {
        $prepared = $this->transformRows($this->sourceRows(), $report);

        // 独立审核第四轮 P3-4：互斥锁的粒度改为整次 `v10:migrate` 运行一次
        // （在 app\common\command\V10Migrate::execute() 里持锁），不再是每个
        // 步骤各自加锁——这里不再调用 MigrationLock::run()，调用方已经持锁。
        // 独立审核第三轮 P3-7：TargetGuard 的判定仍然放在写入之前。
        if (!$this->guardTarget($prepared, $report)) {
            return;
        }

        Db::transaction(function () use ($prepared, $report): void {
            $hashes = [];
            foreach ($prepared as $attributes) {
                $this->upsertVerified($attributes, $report);
                $hashes[$attributes['id']] = RowHash::compute(self::attributesForHash($attributes));
            }
            (new Ledger())->markFinished($this->name(), $hashes);
        });
    }

    /**
     * 目标库覆盖保护，语义见 `migration\support\TargetGuard` 类文档
     * （独立审核第二轮 P1-1，第三轮 P1-2/P2-3/P2-4 修订）。
     *
     * 比较键改用 `CollationKey::key()`（独立审核第三轮 P1-1a）：`admin.name`
     * 所在 `utf8mb4_0900_ai_ci` 大小写/重音/全角不敏感，纯 PHP 的
     * `mb_strtolower()` 折叠不出这套等价关系。
     *
     * @param array<int, array<string, mixed>> $prepared
     */
    private function guardTarget(array $prepared, Report $report): bool
    {
        /** @var \think\db\Query $query */
        $query = Db::name('admin');
        /** @var array<int, array<string, mixed>> $existing */
        $existing = $query->select()->toArray();

        $keys = CollationKey::keys(array_merge(
            array_column($existing, 'name'),
            array_column($prepared, 'name'),
        ));

        $targetRows = array_map(
            static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'key'        => $keys[(string) $row['name']] ?? '',
                'attributes' => self::attributesForHash($row),
            ],
            $existing,
        );

        $incomingRows = array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'key' => $keys[(string) $row['name']] ?? ''],
            $prepared,
        );

        return (new TargetGuard())->check(
            $report,
            $this->name(),
            'mac_admin',
            array_column($prepared, 'id'),
            $targetRows,
            $incomingRows,
        );
    }

    /**
     * 见 `TypeStep::attributesForHash()` 的注释：必须与写入时的列集合完全一致，
     * 哈希才可比。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        return array_intersect_key($row, array_flip(self::MIGRATION_OWNED_COLUMNS));
    }

    /** @return array<int, array<string, mixed>> */
    private function sourceRows(): array
    {
        // 见 migration\step\TypeStep::sourceRows() 的注释：显式标注 Connection 再
        // 经 newQuery() 拿到 think\db\Query 类型给 PHPStan。
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query->name('admin')->order('admin_id', 'asc')->select()->toArray();
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    public function transformRows(array $rows, Report $report): array
    {
        /** @var array<int, array{id: int, attributes: array<string, mixed>, name: string}> $candidates */
        $candidates = [];

        foreach ($rows as $row) {
            $id           = (int) $row['admin_id'];
            $originalName = (string) $row['admin_name'];

            // 独立审核第二轮 P3-14：行级边界检查，命中即判 error、不写入。
            if ($id <= 0) {
                $report->error($this->name(), ReportCode::ADMIN_ID_INVALID, 'mac_admin', $id, "admin_id={$id} 不合法（必须 > 0），已跳过、不写入");

                continue;
            }

            if ($originalName === '') {
                $report->error($this->name(), ReportCode::ADMIN_NAME_EMPTY, 'mac_admin', $id, 'admin_name 为空，已跳过、不写入');

                continue;
            }

            // ：v10 admin_id=1 硬编码全权限（Base.php:113）→ `*`；其余按映射表，`*` 只给 id=1。
            if ($id === 1) {
                $auth = ['*'];
            } else {
                $resolved = AdminAuthMap::resolve((string) $row['admin_auth']);
                $auth     = $resolved['points'];
                if ($resolved['unmapped'] !== [] || $resolved['empty'] !== []) {
                    $report->warn($this->name(), ReportCode::ADMIN_AUTH_UNMAPPED, 'mac_admin', $id, self::unmappedDetail($resolved['unmapped'], $resolved['empty']));
                }
            }

            $candidates[] = [
                'id'         => $id,
                'name'       => $originalName,
                'attributes' => [
                    'id'       => $id,
                    'password' => LegacyPasswordVerifier::tagV10((string) $row['admin_pwd']),
                    'random'   => (string) $row['admin_random'],
                    // ：照 v10，1 为启用，其余为禁用。
                    'status'        => (int) $row['admin_status'] === 1 ? 1 : 0,
                    'auth'          => json_encode($auth, JSON_UNESCAPED_UNICODE),
                    'lang'          => '',
                    'login_at'      => Convert::unixToDatetime((int) $row['admin_login_time']),
                    'login_ip'      => Convert::ipToString((int) $row['admin_login_ip']),
                    'login_count'   => (int) $row['admin_login_num'],
                    'last_login_at' => Convert::unixToDatetime((int) $row['admin_last_login_time']),
                    'last_login_ip' => Convert::ipToString((int) $row['admin_last_login_ip']),
                ],
            ];
        }

        // 独立审核第二轮 P1-2/P1-3：批内交叉碰撞循环分配 + 先截断原值再拼后缀，
        // 逻辑与 TypeStep 的 en 去重完全一致，见该处注释；比较键改用
        // CollationKey::key()（独立审核第三轮 P1-1a），不再是 mb_strtolower()。
        $dedupInput = array_map(
            static fn (array $c): array => ['id' => $c['id'], 'value' => $c['name']],
            $candidates,
        );
        $finalName = Dedup::assignUnique($dedupInput, self::NAME_MAX_LENGTH, [], CollationKey::key(...));

        $prepared = [];
        foreach ($candidates as $candidate) {
            $id       = $candidate['id'];
            $original = $candidate['name'];
            $final    = $finalName[$id];

            if ($final !== $original) {
                $report->warn($this->name(), ReportCode::ADMIN_NAME_DEDUPLICATED, 'mac_admin', $id, "admin_name '{$original}' 与已迁移的其它管理员重复（按数据库排序规则比较），已改为 '{$final}'");
            }

            $attributes         = $candidate['attributes'];
            $attributes['name'] = $final;
            $prepared[]         = $attributes;
        }

        return $prepared;
    }

    /**
     * @param list<string> $unmapped
     * @param list<string> $empty
     */
    private static function unmappedDetail(array $unmapped, array $empty): string
    {
        $parts = [];
        if ($unmapped !== []) {
            $parts[] = '不在映射表内：' . implode(',', $unmapped);
        }
        if ($empty !== []) {
            $parts[] = 'v11 没有可单独授予的对应权限点（v10 中从未生效，或对应的 v11 权限点更粗、需同时持有一组 token）：' . implode(',', $empty);
        }

        return '以下 v10 权限 token 迁移后不授予，其余 token 已照常映射；需要时由站点所有者在后台另行授权。' . implode('；', $parts);
    }

    /**
     * 独立审核第三轮 P1-1b：写入后立刻核对，语义同 `TypeStep::upsertVerified()`。
     *
     * @param array<string, mixed> $attributes
     */
    private function upsertVerified(array $attributes, Report $report): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('admin');
        // 见 TypeStep::upsertVerified() 的注释：`id` 故意不放进 ON DUPLICATE KEY
        // UPDATE 列表，否则唯一键（name）冲突时 MySQL 会把冲突行的主键也顺带
        // 改成本次的 id，下面的核对就会"碰巧"通过（独立审核第三轮 P1-1b）。
        // ：重跑只更新迁移持续拥有的列，应用层拥有的列（口令、状态、权限、登录记录）不覆盖。
        $query->duplicate(array_values(array_diff(self::MIGRATION_OWNED_COLUMNS, ['id'])))->insert($attributes);

        /** @var \think\db\Query $verify */
        $verify = Db::name('admin');
        $actual = $verify->where('id', $attributes['id'])->value('name');

        if ($actual !== $attributes['name']) {
            $report->error(
                $this->name(),
                ReportCode::UNIQUE_KEY_COLLISION,
                'mac_admin',
                $attributes['id'],
                "写入 id={$attributes['id']}（name='{$attributes['name']}'）后核对发现该 id 下的 name 不是刚写入的值，"
                . 'ON DUPLICATE KEY UPDATE 疑似顶替了另一行，已整步回滚',
            );

            throw new \RuntimeException('unique key collision on admin id=' . $attributes['id']);
        }
    }
}
