<?php

declare(strict_types=1);

namespace migration\step;

use app\common\util\DefaultUserGroupSeed;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\Convert;
use migration\support\Ledger;
use migration\support\RowHash;
use migration\support\TargetGuard;
use think\facade\Db;

/**
 * `mac_group` → `user_group`（`group` 是保留字，见映射文档表二）。
 * 四组促销积分/时间字段合并为 `activity_points`/`activity_start_at`/`activity_end_at`
 * 三个 `{day,week,month,year}` JSON 对象。`user_group.name` 无唯一约束
 * （见 database/migrations/20260910000008_create_user_tables.php），
 * 目标库覆盖保护只需要 id 维度的检查（TargetGuard 的 key 一律传 null 跳过唯一键检测
 * ——独立审核第四轮 P3-2：null 才是"没有唯一键约束"，空字符串是一个真实取值，
 * 也不需要 TypeStep/AdminStep 那样的写入后唯一键核对）。
 *
 * 阶段 7A 补丁（实现该包时发现并修复）：`database/migrations/
 * 20260913000002_seed_default_user_groups.php` 让全新安装/`migrate:run`
 * 后 `user_group` 表恒有 id=1/2/3 三行出厂默认——`guardTarget()` 原样把它们
 * 当"目标表已有数据"喂给 `TargetGuard`，而这三行从未被本 CLI 写过、账本自然
 * 查无记录，命中 `target_not_empty` 直接把整个步骤挡死，导致 `v10:migrate`
 * 在任何全新安装上永远无法迁移 `user_group`（`tests/Feature/Migration/
 * MigrateCommandTest.php` 等四个既有用例复跑全量测试时暴露）。修复：喂给
 * `TargetGuard` 前先剔除"内容仍与出厂种子逐字段一致"的行
 * （`DefaultUserGroupSeed::matchesRow()`）——这类行只是安装占位值，从未被
 * 站长或本 CLI 真正写过，视同"表是空的"；站长已经通过 `/admin/user-groups`
 * 改过的 id=1/2/3（不再匹配种子值）仍然原样交给 `TargetGuard`，继续触发
 * `target_not_empty` 保护，不会静默覆盖站长的改动。
 *
 * 独立审核 P2 裁定：上面这个"剔除"本身有个残留风险——若某个出厂种子 id
 * 恰好也出现在本次 v10 源库里，剔除之后紧接着的 `upsert()` 会用 v10 真实
 * 数据覆盖它，这一步现在会显式报 `ReportCode::GROUP_SEED_OVERWRITTEN`
 * （warn，含 id 与组名），`precheck()`（`--dry-run`）与 `run()`（真实执行）
 * 的报告都会带上。**已知局限**：若站长在 v10 源库里把这个组的配置恰好也
 * 设成与出厂默认完全一致，本提示无法区分"这是巧合"还是"这就是出厂原值"，
 * 覆盖仍会照常发生——协调者裁定这是可接受的已知风险，不额外实现内容级
 * 差异检测。
 *
 * 阶段 19N 返工：`points_exempt`（v10 `check_user_popedom()` 里
 * `group_id>=3` 天然免积分的 v11 落点，见迁移
 * `20260924002201_add_points_exempt_to_user_group_table.php` 与
 * `app\common\service\UserAccessService::isPointsExempt()`）按源库
 * `group_id` 换算——`group_id>=3` 记 `true`，否则 `false`，与 v10 该处
 * 阈值原样一致（v10 用的就是 `max($group_ids)`，即用户所属各组 id 的
 * 最大值，落到单个组上等价于"这个组自己的 id 是否 >= 3"）。
 */
final class UserGroupStep implements Step
{
    private const PERIODS = ['day', 'week', 'month', 'year'];

    private const MAX_SMALLINT_UNSIGNED = 65535;

    public function name(): string
    {
        return 'user_group';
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

        Db::transaction(function () use ($prepared): void {
            $hashes = [];
            foreach ($prepared as $attributes) {
                $this->upsert($attributes);
                $hashes[$attributes['id']] = RowHash::compute($attributes);
            }
            (new Ledger())->markFinished($this->name(), $hashes);
        });
    }

    /**
     * @param array<int, array<string, mixed>> $prepared
     */
    private function guardTarget(array $prepared, Report $report): bool
    {
        /** @var \think\db\Query $query */
        $query = Db::name('user_group');
        /** @var array<int, array<string, mixed>> $existing */
        $existing = $query->select()->toArray();

        // 独立审核 P2 裁定：仍是出厂种子原值的行会被下面剔除、视同"表里没有
        // 这一行"，但若它的 id 恰好也在本次 v10 源库里，剔除之后紧接着的
        // upsert() 会用 v10 真实数据覆盖它——这一步必须显式提示（含 id 与
        // 组名），不能悄悄发生。precheck()/run() 都调用本方法，--dry-run
        // 报告与真实执行报告因此都会带上这条提示。
        $sourceIdSet = array_flip(array_column($prepared, 'id'));

        $filtered = [];
        foreach ($existing as $row) {
            if (DefaultUserGroupSeed::matchesRow($row)) {
                $id = (int) $row['id'];
                if (isset($sourceIdSet[$id])) {
                    $report->warn(
                        $this->name(),
                        ReportCode::GROUP_SEED_OVERWRITTEN,
                        'mac_group',
                        $id,
                        "user_group id={$id}（{$row['name']}）目前仍是种子迁移的出厂原值，本次将被 v10 源库 group_id={$id} 的真实数据覆盖；"
                        . '若站长在 v10 源库里恰好把这个组配置成与出厂默认完全一致，本提示无法区分两者，覆盖仍会照常发生。',
                    );
                }

                continue;
            }

            $filtered[] = $row;
        }
        $existing = $filtered;

        $targetRows = array_map(
            static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'key'        => null,
                'attributes' => self::attributesForHash($row),
            ],
            $existing,
        );

        $incomingRows = array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'key' => null],
            $prepared,
        );

        return (new TargetGuard())->check(
            $report,
            $this->name(),
            'mac_group',
            array_column($prepared, 'id'),
            $targetRows,
            $incomingRows,
        );
    }

    /**
     * 见 `TypeStep::attributesForHash()` 的注释：必须与写入时的列集合完全一致。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'id', 'name', 'status', 'type_rules', 'popedom',
            'points_day', 'points_week', 'points_month', 'points_year', 'points_free',
            'points_exempt',
            'activity_points', 'activity_start_at', 'activity_end_at',
        ]));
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

        return $query->name('group')->order('group_id', 'asc')->select()->toArray();
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    public function transformRows(array $rows, Report $report): array
    {
        $prepared = [];

        foreach ($rows as $row) {
            $id = (int) $row['group_id'];

            // 独立审核第二轮 P3-14：group_id <= 0 判 error、不写入。
            if ($id <= 0) {
                $report->error($this->name(), ReportCode::GROUP_ID_INVALID, 'mac_group', $id, "group_id={$id} 不合法（必须 > 0），已跳过、不写入");

                continue;
            }

            $typeRules = $this->resolveTypeRules((string) $row['group_type'], $id, $report);

            $popedom = Convert::unserializeToJson((string) $row['group_popedom']);
            if ($popedom === null) {
                $report->warn($this->name(), ReportCode::GROUP_POPEDOM_DECODE_FAILED, 'mac_group', $id, 'group_popedom 反序列化失败，已置为空对象');
                $popedom = [];
            }

            $activityPoints = [];
            $activityStart  = [];
            $activityEnd    = [];
            foreach (self::PERIODS as $period) {
                $activityPoints[$period] = (int) $row['group_activity_points_' . $period];
                $activityStart[$period]  = Convert::unixToDatetime((int) $row['group_activity_start_time_' . $period]);
                $activityEnd[$period]    = Convert::unixToDatetime((int) $row['group_activity_end_time_' . $period]);
            }

            $prepared[] = [
                'id'                => $id,
                'name'              => (string) $row['group_name'],
                'status'            => (int) $row['group_status'],
                'type_rules'        => json_encode(array_values($typeRules), JSON_UNESCAPED_UNICODE),
                'popedom'           => json_encode($popedom === [] ? new \stdClass() : $popedom, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'points_day'        => (int) $row['group_points_day'],
                'points_week'       => (int) $row['group_points_week'],
                'points_month'      => (int) $row['group_points_month'],
                'points_year'       => (int) $row['group_points_year'],
                'points_free'       => (int) $row['group_points_free'],
                'points_exempt'     => $id >= 3 ? 1 : 0,
                'activity_points'   => json_encode($activityPoints, JSON_UNESCAPED_UNICODE),
                'activity_start_at' => json_encode($activityStart, JSON_UNESCAPED_UNICODE),
                'activity_end_at'   => json_encode($activityEnd, JSON_UNESCAPED_UNICODE),
            ];
        }

        return $prepared;
    }

    /**
     * 独立审核第二轮 P3-12：`group_type` 逗号串中非整数、或超出 1-65535 范围
     * （对应 type.id 的合法区间）的元素不再默默丢弃，改为报 warn 并在 detail
     * 里列出被丢弃的原始值，处理方式与 TypeStep::resolveUnionIds() 一致。
     *
     * @return array<int, int>
     */
    private function resolveTypeRules(string $raw, int $id, Report $report): array
    {
        $tokens = Convert::csvToJsonArray($raw);

        $valid   = [];
        $invalid = [];
        foreach ($tokens as $token) {
            if (ctype_digit($token) && (int) $token >= 1 && (int) $token <= self::MAX_SMALLINT_UNSIGNED) {
                $valid[] = (int) $token;
            } else {
                $invalid[] = $token;
            }
        }

        if ($invalid !== []) {
            $report->warn($this->name(), ReportCode::GROUP_TYPE_RULE_INVALID, 'mac_group', $id, 'group_type 中以下元素非法（非整数或超出 1-65535），已丢弃：' . implode(',', $invalid));
        }

        return array_values(array_unique($valid));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function upsert(array $attributes): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('user_group');
        $query->duplicate(array_keys($attributes))->insert($attributes);
    }
}
