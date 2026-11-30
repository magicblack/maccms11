<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\trade\InviteCommissionService;
use think\facade\Db;

/**
 * 后台邀请统计与三级分销统计。
 *
 * - {@see self::invites()}：v10 `admin/controller/User.php::invite()`（`:145`）——邀请人排行与每人前 5 个被邀会员，
 *   附全站邀请汇总；
 * - {@see self::reward()}：v10 `admin/controller/User.php::reward()`（`:64`）——某会员的一/二/三级下线列表，
 *   附各级下线数与各级累计返佣积分。
 *
 * 级次：v10 把一/二/三级佣金写成 `plog_type` 4/5/6；v11 合并成 `points_log.biz_type='invite_commission'`，
 * 级次只在 `remarks` 前缀里，判据见 {@see InviteCommissionService::whereCommissionLevel()}（原生行看备注前缀，从 v10 迁来的行看 `type` 列）。只汇总 `invite_commission` 行，
 * 不扣 `invite_commission_reversal`（冲正行的备注没有级次，v10 也没有冲正）。
 *
 * 全部查询显式列白名单，不返回 `password` 等敏感列。
 */
final class AdminInviteStatsService
{
    /** v10 `array_slice($invited, 0, 5)`。 */
    private const INVITED_USERS_PER_INVITER = 5;

    /** `reward` 的 `level` 允许值。 */
    private const LEVELS = [1, 2, 3];

    /** 级次 => `user` 表上的上级列（v10 `user_pid`/`user_pid_2`/`user_pid_3`）。 */
    private const PID_COLUMNS = [1 => 'pid', 2 => 'pid_2', 3 => 'pid_3'];

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int, summary: array{total_invite_count: int, total_invite_users: int}}
     */
    public function invites(string $wd, int $page, int $perPage): array
    {
        $builder = Db::name('user')->where('invite_count', '>', 0);
        if ($wd !== '') {
            $builder->whereLike('name', '%' . self::escapeLike($wd) . '%');
        }

        $total = (clone $builder)->count();
        $rows  = $builder
            ->field(['id', 'name', 'nick_name', 'status', 'invite_code', 'invite_count', 'created_at'])
            ->order('invite_count', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        $ids       = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $groups    = $this->groupsByUser($ids);
        $invitedBy = $this->invitedUsers($ids);

        $items = array_map(static fn (array $row): array => [
            'id'            => (int) $row['id'],
            'name'          => (string) $row['name'],
            'nick_name'     => (string) $row['nick_name'],
            'status'        => (int) $row['status'],
            'group_ids'     => $groups[(int) $row['id']]['ids']   ?? [],
            'group_names'   => $groups[(int) $row['id']]['names'] ?? [],
            'invite_code'   => (string) $row['invite_code'],
            'invite_count'  => (int) $row['invite_count'],
            'created_at'    => $row['created_at'] === null ? null : (string) $row['created_at'],
            'invited_users' => $invitedBy[(int) $row['id']] ?? [],
        ], $rows);

        // 汇总是全站口径，不受 `wd` 影响（v10 同）。
        $summary = [
            'total_invite_count' => (int) Db::name('user')->sum('invite_count'),
            'total_invite_users' => Db::name('user')->where('invite_count', '>', 0)->count(),
        ];

        return ['items' => $items, 'total' => $total, 'summary' => $summary];
    }

    /**
     * @param int|null $level null = 三级任一（v10 `level` 为空）
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, summary: array<string, array{count: int, points: int}>}
     *
     * @throws ApiException validation_failed（`level` 不在 1/2/3）/ not_found（会员不存在）
     */
    public function reward(int $uid, ?int $level, string $wd, int $page, int $perPage): array
    {
        if ($level !== null && !in_array($level, self::LEVELS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (Db::name('user')->where('id', $uid)->count() === 0) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $builder = Db::name('user');
        if ($level !== null) {
            $builder->where(self::PID_COLUMNS[$level], $uid);
        } else {
            $builder->where(static function ($query) use ($uid): void {
                $query->where('pid', $uid)->whereOr('pid_2', $uid)->whereOr('pid_3', $uid);
            });
        }
        if ($wd !== '') {
            $builder->whereLike('name', '%' . self::escapeLike($wd) . '%');
        }

        $total = (clone $builder)->count();
        $rows  = $builder
            ->field(['id', 'name', 'nick_name', 'status', 'pid', 'pid_2', 'created_at'])
            ->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        $groups = $this->groupsByUser(array_map(static fn (array $row): int => (int) $row['id'], $rows));

        $items = array_map(static fn (array $row): array => [
            'id'          => (int) $row['id'],
            'name'        => (string) $row['name'],
            'nick_name'   => (string) $row['nick_name'],
            'status'      => (int) $row['status'],
            'group_ids'   => $groups[(int) $row['id']]['ids']   ?? [],
            'group_names' => $groups[(int) $row['id']]['names'] ?? [],
            // v10 视图：`pid` 命中算一级，否则 `pid_2` 命中算二级，否则三级。
            'level'      => (int) $row['pid']  === $uid ? 1 : ((int) $row['pid_2'] === $uid ? 2 : 3),
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ], $rows);

        $summary = [];
        foreach (self::LEVELS as $lv) {
            $summary['level_' . $lv] = [
                'count'  => Db::name('user')->where(self::PID_COLUMNS[$lv], $uid)->count(),
                'points' => $this->commissionPoints($uid, $lv),
            ];
        }

        return ['items' => $items, 'total' => $total, 'summary' => $summary];
    }

    /**
     * 某会员某一级的累计返佣积分（v10 `sum(plog_points)` 按 `plog_type` 4/5/6）。
     *
     * 两类行分开认级次：v11 原生写入的佣金行 `type` 列恒为默认值 1，级次只在备注前缀里；
     * 从 v10 迁来的行（`biz_id` 以 `v10:plog:` 开头，）备注是 v10 原文、不带前缀，但 `type` 列原样保留了
     * `plog_type`（4/5/6），按 `type` = 3 + 级次计入。
     */
    private function commissionPoints(int $uid, int $level): int
    {
        return (int) InviteCommissionService::whereCommissionLevel(Db::name('points_log')->where('user_id', $uid), $level)->sum('points');
    }

    /**
     * 每个邀请人 `id` 最小的前 5 个被邀会员（v10 取出全部再 `array_slice`，这里在库里用窗口函数只取需要的）。
     *
     * @param array<int, int> $inviterIds
     *
     * @return array<int, array<int, array<string, mixed>>> inviter id => 被邀会员列表
     */
    private function invitedUsers(array $inviterIds): array
    {
        if ($inviterIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($inviterIds), '?'));
        // `Db::query()` 是 `DbManager::__call()` 转发给连接的方法，PHPStan 看不到，同 `MigrationLock` 的既定标注写法。
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $connection->query(
            'SELECT id, name, created_at, invite_code, pid FROM ('
            . 'SELECT id, name, created_at, invite_code, pid, ROW_NUMBER() OVER (PARTITION BY pid ORDER BY id ASC) AS rn '
            . 'FROM `user` WHERE pid IN (' . $placeholders . ')'
            . ') t WHERE rn <= ' . self::INVITED_USERS_PER_INVITER . ' ORDER BY pid ASC, id ASC',
            $inviterIds,
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['pid']][] = [
                'id'          => (int) $row['id'],
                'name'        => (string) $row['name'],
                'created_at'  => $row['created_at'] === null ? null : (string) $row['created_at'],
                'invite_code' => (string) $row['invite_code'],
                'pid'         => (int) $row['pid'],
            ];
        }

        return $result;
    }

    /**
     * @param array<int, int> $userIds
     *
     * @return array<int, array{ids: array<int, int>, names: array<int, string>}> 按 `user_group_map.sort` 升序
     */
    private function groupsByUser(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        // `Db::name()` 声明返回 `BaseQuery`（无 `join()`），运行时是 `think\db\Query`，同 `CouponService` 的既定标注写法。
        /** @var \think\db\Query $query */
        $query = Db::name('user_group_map');
        $rows  = $query
            ->alias('m')
            ->join('user_group g', 'g.id = m.group_id')
            ->whereIn('m.user_id', $userIds)
            ->order('m.user_id', 'asc')->order('m.sort', 'asc')->order('m.group_id', 'asc')
            ->field(['m.user_id', 'm.group_id', 'g.name'])
            ->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['user_id']]['ids'][]   = (int) $row['group_id'];
            $result[(int) $row['user_id']]['names'][] = (string) $row['name'];
        }

        return $result;
    }

    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }
}
