<?php

declare(strict_types=1);

namespace app\common\service\admin;

use app\common\model\Admin;
use think\db\BaseQuery;
use think\db\PDOConnection;
use think\facade\Db;

/**
 * 后台顶栏未读提醒。
 *
 * 四类：
 * - `comment`：`comment` 表；`gbook`：`gbook.rid = 0` 的普通留言；`report`：`gbook.rid > 0` 的视频报错（v10 三类，
 *   与后台留言列表 `type=1/2` 同口径）——未读 = 主键大于该管理员该类的 `last_id`。
 * - `playfail`（v11 新增）：`vod_play_fail` 是累计统计表，同一线路再次失败只 UPSERT 同一行、主键不增长，
 *   用主键水位会「报 100 次只亮 1 次、看完后同线路再报不亮」，所以按 `last_fail_at > last_read_at` 判。
 *
 * 读游标存表 `admin_unread_cursor`（v10 存本地 json 文件，违反无状态）。某类第一次被查询时建游标：主键类取
 * 「创建时间早于 7 天前的最大主键」，`playfail` 取 7 天前——照 v10 只提示最近一周，不把全部历史算未读。
 *
 * 权限只决定「看得到哪几类」，接口本身所有登录管理员可调（同 v10 `index/unread` 人人可用）。
 */
final class AdminUnreadService
{
    /** @var list<string> */
    public const KINDS = ['comment', 'gbook', 'report', 'playfail'];

    /** kind → 需要的权限点（v10 `comment/data`、`gbook/data`；`playfail` 对应后台播放失败列表）。 */
    private const PERMISSIONS = [
        'comment'  => 'comment.read',
        'gbook'    => 'gbook.read',
        'report'   => 'gbook.read',
        'playfail' => 'playfail.read',
    ];

    /** 首次使用只提示最近 7 天（v10 `FIRST_RUN_WINDOW`）。 */
    private const FIRST_RUN_WINDOW = 604800;

    /**
     * 当前管理员看得到的类别（按 {@see KINDS} 顺序）。
     *
     * @return list<string>
     */
    public function allowedKinds(Admin $admin): array
    {
        $kinds = [];
        foreach (self::KINDS as $kind) {
            if ($admin->hasPermission(self::PERMISSIONS[$kind])) {
                $kinds[] = $kind;
            }
        }

        return $kinds;
    }

    /**
     * 各类未读数，只含有权限的类别。
     *
     * @return array{counts: array<string, int>, total: int}
     */
    public function counts(Admin $admin): array
    {
        $kinds   = $this->allowedKinds($admin);
        $cursors = $this->cursors((int) $admin->id, $kinds);

        $counts = [];
        foreach ($kinds as $kind) {
            $cursor        = $cursors[$kind];
            $counts[$kind] = $kind === 'playfail'
                ? (int) Db::name('vod_play_fail')->where('last_fail_at', '>', $cursor['last_read_at'])->count()
                : (int) $this->query($kind)->where('id', '>', $cursor['last_id'])->count();
        }

        return ['counts' => $counts, 'total' => array_sum($counts)];
    }

    /**
     * 标记某类已读：主键类把游标推到 `max(旧游标, 当前最大主键)`（单调，不回退），`playfail` 把读时刻置为现在。
     * 调用方须先确认 `$kind` 在 {@see allowedKinds()} 内。
     *
     * @return array{counts: array<string, int>, total: int} 已读后的最新计数
     */
    public function markRead(Admin $admin, string $kind): array
    {
        $now   = date('Y-m-d H:i:s');
        $table = Db::name('admin_unread_cursor')->getTable();
        /** @var PDOConnection $connection */
        $connection = Db::connect();

        if ($kind === 'playfail') {
            $connection->execute(
                "INSERT INTO `{$table}` (`admin_id`, `kind`, `last_id`, `last_read_at`, `updated_at`) VALUES (?, ?, 0, ?, ?)"
                . ' AS `incoming`'
                . " ON DUPLICATE KEY UPDATE `last_read_at` = GREATEST(COALESCE(`{$table}`.`last_read_at`, `incoming`.`last_read_at`), `incoming`.`last_read_at`),"
                . ' `updated_at` = `incoming`.`updated_at`',
                [(int) $admin->id, $kind, $now, $now],
            );
        } else {
            $maxId = (int) $this->query($kind)->max('id');
            $connection->execute(
                "INSERT INTO `{$table}` (`admin_id`, `kind`, `last_id`, `last_read_at`, `updated_at`) VALUES (?, ?, ?, NULL, ?)"
                . ' AS `incoming`'
                . " ON DUPLICATE KEY UPDATE `last_id` = GREATEST(`{$table}`.`last_id`, `incoming`.`last_id`),"
                . ' `updated_at` = `incoming`.`updated_at`',
                [(int) $admin->id, $kind, $maxId, $now],
            );
        }

        return $this->counts($admin);
    }

    /**
     * 取（缺则建）各类读游标。并发首访时两边都可能判定「没有游标」，用 `INSERT IGNORE` 让后到的静默落空，再统一回读。
     *
     * @param list<string> $kinds
     *
     * @return array<string, array{last_id: int, last_read_at: string}>
     */
    private function cursors(int $adminId, array $kinds): array
    {
        if ($kinds === []) {
            return [];
        }

        $rows    = $this->readCursors($adminId, $kinds);
        $missing = array_values(array_diff($kinds, array_keys($rows)));
        if ($missing !== []) {
            $since = date('Y-m-d H:i:s', time() - self::FIRST_RUN_WINDOW);
            $now   = date('Y-m-d H:i:s');
            $table = Db::name('admin_unread_cursor')->getTable();
            /** @var PDOConnection $connection */
            $connection = Db::connect();
            foreach ($missing as $kind) {
                $lastId = $kind === 'playfail' ? 0 : (int) $this->query($kind)->where('created_at', '<', $since)->max('id');
                $connection->execute(
                    "INSERT IGNORE INTO `{$table}` (`admin_id`, `kind`, `last_id`, `last_read_at`, `updated_at`) VALUES (?, ?, ?, ?, ?)",
                    [$adminId, $kind, $lastId, $since, $now],
                );
            }
            $rows = $this->readCursors($adminId, $kinds);
        }

        return $rows;
    }

    /**
     * @param list<string> $kinds
     *
     * @return array<string, array{last_id: int, last_read_at: string}>
     */
    private function readCursors(int $adminId, array $kinds): array
    {
        /** @var list<array{kind: string, last_id: int|string, last_read_at: ?string}> $list */
        $list = Db::name('admin_unread_cursor')->where('admin_id', $adminId)->whereIn('kind', $kinds)
            ->field(['kind', 'last_id', 'last_read_at'])->select()->toArray();

        $rows = [];
        foreach ($list as $row) {
            $rows[(string) $row['kind']] = [
                'last_id' => (int) $row['last_id'],
                // 主键类的行 last_read_at 不参与判定；playfail 行由建游标或已读写入，不会为 NULL，兜底取 7 天前。
                'last_read_at' => (string) ($row['last_read_at'] ?? date('Y-m-d H:i:s', time() - self::FIRST_RUN_WINDOW)),
            ];
        }

        return $rows;
    }

    /** 主键类的数据源（`gbook`/`report` 按 `rid` 分流，同后台留言列表 `type=1/2`）。 */
    private function query(string $kind): BaseQuery
    {
        return match ($kind) {
            'comment' => Db::name('comment'),
            'gbook'   => Db::name('gbook')->where('rid', 0),
            'report'  => Db::name('gbook')->where('rid', '>', 0),
            default   => throw new \InvalidArgumentException('unknown unread kind: ' . $kind),
        };
    }
}
