<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\Convert;
use think\facade\Db;

/**
 * `mac_user_follow` → `user_follow`。复合主键 `(user_id, follow_uid)`，v10 代理键 `follow_id` 不迁。
 * 状态与 `follow_mutual` 原样（v10 自己就读这一列判互关，`common/model/Follow.php:230`）；会员不存在的行照迁（同 plog 口径）。
 *
 * 写完后回填 `user.follow_count`/`fans_count`（{@see self::afterRun()}）：v10 是实时 `COUNT(status=1)`（`Follow.php:263-266`），
 * v11 是只在关注状态跃迁时增减的反规范化列（`20260917000003`），`UserStep` 不写它们，不回填就恒为 0。按目标表 `status=1` 的行重算，
 * 只写出现在 `user_follow` 里的会员。只在覆盖保护通过时执行——此时 `user_follow` 自上次迁移后没被站点改过，重算结果与上次相同。
 */
final class UserFollowStep extends PairKeyedCopyStep
{
    public function name(): string
    {
        return 'user_follow';
    }

    protected function sourceTable(): string
    {
        return 'user_follow';
    }

    protected function sourceKeyColumns(): array
    {
        return ['user_id', 'follow_uid'];
    }

    protected function targetTable(): string
    {
        return 'user_follow';
    }

    protected function targetKeyColumns(): array
    {
        return ['user_id', 'follow_uid'];
    }

    protected function transform(array $row, Report $report): array
    {
        return [
            'user_id'    => (int) $row['user_id'],
            'follow_uid' => (int) $row['follow_uid'],
            'status'     => (int) $row['follow_status'],
            'mutual'     => (int) $row['follow_mutual'],
            'created_at' => Convert::unixToDatetime((int) $row['follow_time']),
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'user_id'    => (int) $row['user_id'],
            'follow_uid' => (int) $row['follow_uid'],
            'status'     => (int) $row['status'],
            'mutual'     => (int) $row['mutual'],
            'created_at' => $row['created_at'] === null ? null : (string) $row['created_at'],
        ];
    }

    protected function afterRun(Report $report): void
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $updated    = $connection->execute(
            'UPDATE `user` u'
            . ' LEFT JOIN (SELECT `user_id` AS uid, COUNT(*) AS n FROM `user_follow` WHERE `status` = 1 GROUP BY `user_id`) f ON f.uid = u.id'
            . ' LEFT JOIN (SELECT `follow_uid` AS uid, COUNT(*) AS n FROM `user_follow` WHERE `status` = 1 GROUP BY `follow_uid`) s ON s.uid = u.id'
            . ' SET u.`follow_count` = COALESCE(f.n, 0), u.`fans_count` = COALESCE(s.n, 0)'
            . ' WHERE u.id IN (SELECT `user_id` FROM `user_follow` UNION SELECT `follow_uid` FROM `user_follow`)',
        );
        $report->info($this->name(), ReportCode::USER_FOLLOW_COUNTS_BACKFILLED, 'mac_user_follow', 0, "按 user_follow 中 status=1 的行重算 user.follow_count/fans_count，更新 {$updated} 个会员");
    }
}
