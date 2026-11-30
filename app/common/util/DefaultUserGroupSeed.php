<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * `user_group` 默认播种数据（阶段 7A 协调者裁定：对齐 v10 `install.sql`
 * "安装即全部开放，站长自行收紧"）。
 *
 * 供两处复用同一份定义，避免写两份口径不一致的种子数据：
 *   - `database/migrations/20260913000002_seed_default_user_groups.php`
 *     （全新安装/`migrate:run` 时落库）；
 *   - `tests/Pest.php` `resetDbState()`（每个测试 `TRUNCATE user_group` 后
 *     重新播种，让既有测试恢复"内容默认可访问"，不用逐个测试文件手工建组）。
 *
 * 三组：1 游客、2 默认会员（注册默认）、3 VIP——`id` 与
 * `UserAccessService::GUEST_GROUP_ID`/`DEFAULT_GROUP_ID`、
 * `UserGroupService::PROTECTED_IDS` 一致。三组的 `type_rules`/`popedom`
 * 均为通配 `*`（`UserAccessService` 支持：`type_rules` 含 `*` 视为命中全部
 * 分类；`popedom` 找不到具体 `type_id` 键时回退查 `*` 键），即安装后全部
 * 分类的 list/detail/play/down/trysee 五个动作对三组均放行，站长按需通过
 * `/admin/user-groups` 收紧。
 *
 * 积分定价：1/2 是免费默认组，`points_*` 保持 schema 默认 0；3（VIP）按
 * 协调者裁定给出 `points_day/week/month/year = 10/70/300/3600` 作为出厂
 * 定价示例（购买语义本身归阶段 11，本阶段只落数据不接入购买流程）。
 * `points_free`/`activity_points`/`activity_start_at`/`activity_end_at`
 * 三组均不设（沿用 schema 默认 0/null），与 `UserGroupService::create()`
 * 不指定这些字段时的行为一致。
 *
 * `points_exempt`（阶段 19N 返工新增，v10 `check_user_popedom()` 里
 * `group_id>=3` 天然免积分的 v11 落点，见迁移
 * `20260924002201_add_points_exempt_to_user_group_table.php`）：3 号 VIP
 * 组照 v10 该阈值给 `true`；1/2 两组给 `false`——与新增该列前的行为一致
 * （新增前系统里没有这条豁免路径，等价于全部不豁免）。
 */
final class DefaultUserGroupSeed
{
    /** 五个动作（list/detail/play/down/trysee）对通配分类键 `*` 全部放行。 */
    private const POPEDOM_ALL = ['1' => true, '2' => true, '3' => true, '4' => true, '5' => true];

    /**
     * 参与幂等比对的列（`up`/`down` 与测试夹具共用）：不含 `id`/`created_at`/
     * `updated_at`——`id` 是比对的主键本身，时间戳每次播种都会不同、不代表
     * "内容被改过"。
     *
     * @var array<int, string>
     */
    public const COMPARABLE_COLUMNS = [
        'name', 'status', 'type_rules', 'popedom',
        'points_day', 'points_week', 'points_month', 'points_year', 'points_free',
        'points_exempt',
    ];

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function rows(): array
    {
        // 固定的字面量输入，json_encode() 恒成功；显式 (string) 只是满足
        // phpstan level 8 对 json_encode() 返回类型 string|false 的要求。
        $wildcardTypeRules = (string) json_encode(['*'], JSON_UNESCAPED_UNICODE);
        $wildcardPopedom   = (string) json_encode(['*' => self::POPEDOM_ALL], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            self::row(1, '游客', $wildcardTypeRules, $wildcardPopedom, 0, 0, 0, 0, false),
            self::row(2, '默认会员', $wildcardTypeRules, $wildcardPopedom, 0, 0, 0, 0, false),
            self::row(3, 'VIP', $wildcardTypeRules, $wildcardPopedom, 10, 70, 300, 3600, true),
        ];
    }

    /**
     * `$row`（`user_group` 某一行，如从 `Db::name('user_group')->select()`
     * 取到的关联数组，键至少覆盖 `id` 与 `COMPARABLE_COLUMNS`）是否与本类给
     * 出的种子值逐列一致——即"仍是安装时的出厂默认，站长/CLI 都还没碰过"。
     * `id` 不在种子集合（1/2/3）里一律视为不匹配。
     *
     * 供两处复用：本迁移 `down()`（决定该行能不能删）与
     * `migration\step\UserGroupStep::guardTarget()`（决定 `v10:migrate`
     * 能不能把它当"空表"覆盖——`type_rules`/`popedom` 是 JSON 列，MySQL
     * 读出来会被规范化成带空格的文本，跟这里给的紧凑字符串逐字节比对必然
     * 不相等，即便语义相同，两列改成解码后按结构比较）。
     *
     * 阶段 19N 返工新增 `points_exempt` 列（迁移
     * `20260924002201_add_points_exempt_to_user_group_table.php`）后：本迁移
     * 的版本号（`20260913000002`）早于那个 ALTER，全新安装从零跑
     * `migrate:run` 时会先执行本迁移再执行那条 ALTER——`$row`（来自当时的
     * 数据库真实列）此时还没有 `points_exempt` 键。缺键的列**不参与比较**
     * （视为"这一列此刻无法判断，不因此判不匹配"），避免 `array_key_exists`
     * 的缺键访问报错，也避免把"列还没加"误判成"内容被改过"。
     *
     * @param array<string, mixed> $row
     */
    public static function matchesRow(array $row): bool
    {
        $seed = null;
        foreach (self::rows() as $candidate) {
            if ((int) $candidate['id'] === (int) $row['id']) {
                $seed = $candidate;

                break;
            }
        }

        if ($seed === null) {
            return false;
        }

        $jsonColumns = ['type_rules', 'popedom'];

        foreach (self::COMPARABLE_COLUMNS as $column) {
            if (!array_key_exists($column, $row)) {
                continue;
            }

            if (in_array($column, $jsonColumns, true)) {
                if (json_decode((string) $row[$column], true) != json_decode((string) $seed[$column], true)) {
                    return false;
                }

                continue;
            }

            if ((string) $row[$column] !== (string) $seed[$column]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(
        int $id,
        string $name,
        string $typeRules,
        string $popedom,
        int $pointsDay,
        int $pointsWeek,
        int $pointsMonth,
        int $pointsYear,
        bool $pointsExempt,
    ): array {
        return [
            'id'            => $id,
            'name'          => $name,
            'status'        => 1,
            'type_rules'    => $typeRules,
            'popedom'       => $popedom,
            'points_day'    => $pointsDay,
            'points_week'   => $pointsWeek,
            'points_month'  => $pointsMonth,
            'points_year'   => $pointsYear,
            'points_free'   => 0,
            'points_exempt' => $pointsExempt ? 1 : 0,
        ];
    }
}
