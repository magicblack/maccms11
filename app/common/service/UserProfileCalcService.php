<?php

declare(strict_types=1);

namespace app\common\service;

use think\facade\Db;

/**
 * `php think user:profile-calc`（阶段 7 任务包 7D； 起算法照 v10 `common/util/UserProfileBuilder.php::buildForUser()`）：
 * 基于 `user_record` 与 `payment_order` 重算 `user_profile` 每一行。离线批处理，只供后台查看与推荐读取，不发放积分。
 *
 * - **统计窗口**：`analytics.profile_window_days` 天（出厂 30；`<1` 按 30，同 v10 `Timming.php:339-343`），起点 = 现在 − 天数×86400 秒。
 *   `prefer_types`/`prefer_tags`/`avg_completion_rate`/`watch_cnt_window`/`pay_amount_window` 按窗口算；`last_active_at` 取该会员**全部**
 *   `user_record` 的最大 `created_at`（v10 `max(ulog_time)` 不限窗口与类型）。
 * - **播放信号**：窗口内 `type=4`（播放历史/续播）记录，按 `user_record.id` 升序读取（v10 `mac_ulog` 主键顺序）。
 * - **`prefer_types`**：只统计 `mid` 1（影片）、2（文章）（v10 `:66-121`），按内容 `type_id` 计数（查不到或 `<=0` 不计），按计数降序、
 *   并列先出现的在前（v10 `arsort`，PHP 8 稳定排序）取前 5，`w = round(计数 / 全部计数之和, 4)`。
 * - **`prefer_tags`**：窗口内看过的不重复影片（`vod` 表里存在的，按 `vod.id` 升序），每部的标签（`content_tag` `mid=1` ⋈ `tag`，按 `sort`）
 *   各计 1 次，按计数降序、并列先出现的在前取前 5 个标签名（v10 `:138-164` 拆 `vod_tag`）。没有标签存 `null`（同 `prefer_types`）。
 * - **`avg_completion_rate`**：窗口内 `duration>0` 的记录各取 `min(1, position/duration)` 的平均，4 位小数；没有则 0。
 * - **`watch_cnt_window`**：窗口内 `type=4` 记录数（不要求能关联到内容）。
 * - **`activity_level`**：`watch_cnt_window` `>=16` → 3、`>=4` → 2、`>=1` → 1、否则 0（v10 `:55-64`）。
 * - **`pay_amount_window`**：窗口内已支付订单（`payment_order.status=1`，`created_at` 落在窗口内）的 `price` 之和（v10 `:166-175`
 *   `order_status=1`、`order_time >= cutoff`，`OrderStep` 映射 `order_time→created_at`）。
 * - **幂等**：同一份数据同一天重复运行结果相同（`updated_at` 除外）；`user_profile` 按 `user_id` 存在性走 UPDATE/INSERT，`created_at` 只在首次插入写。
 * - **批处理**：按 `user.id` keyset 分批，每批内的明细一次查出在 PHP 里分组，不逐会员查询。
 */
final class UserProfileCalcService
{
    private const DEFAULT_WINDOW_DAYS = 30;
    private const CHUNK_SIZE          = 200;
    private const TYPE_PLAY           = 4;
    private const PREFER_TOP_N        = 5;
    private const MID_VOD             = 1;

    /** `user_record.mid` -> 内容表名，用于回查 `type_id`；v10 只统计影片与文章（`UserProfileBuilder.php:66-121`）。 */
    private const MID_CONTENT_TABLE = [
        1 => 'vod',
        2 => 'art',
    ];

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * @return int 本次处理（写入/更新 user_profile）的会员数
     */
    public function run(): int
    {
        $today       = date('Y-m-d');
        $now         = date('Y-m-d H:i:s');
        $windowStart = date('Y-m-d H:i:s', time() - $this->windowDays() * 86400);
        $processed   = 0;
        $lastId      = 0;

        while (true) {
            $rows = Db::name('user')
                ->where('id', '>', $lastId)
                ->order('id', 'asc')
                ->limit(self::CHUNK_SIZE)
                ->field(['id'])
                ->select()->toArray();

            if ($rows === []) {
                break;
            }

            $userIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            $lastId  = end($userIds);

            $lastActiveByUser = $this->fetchLastActiveAt($userIds);
            $statsByUser      = $this->fetchWindowStats($userIds, $windowStart);
            $payByUser        = $this->fetchPayAmounts($userIds, $windowStart);

            foreach ($userIds as $userId) {
                $stats = $statsByUser[$userId] ?? ['records' => [], 'watchCnt' => 0, 'vodTags' => []];

                $this->upsertProfile(
                    $userId,
                    $this->calcPreferTypes($stats['records']),
                    $this->calcPreferTags($stats['vodTags']),
                    $this->calcAvgCompletionRate($stats['records']),
                    $stats['watchCnt'],
                    $payByUser[$userId] ?? '0.00',
                    $this->calcActivityLevel($stats['watchCnt']),
                    $lastActiveByUser[$userId] ?? null,
                    $today,
                    $now,
                );
                $processed++;
            }
        }

        return $processed;
    }

    /** `analytics.profile_window_days`，`<1` 按 30（v10 `Timming.php:339-343`）。 */
    private function windowDays(): int
    {
        $days = (int) ($this->configService->get('analytics')['profile_window_days'] ?? self::DEFAULT_WINDOW_DAYS);

        return $days < 1 ? self::DEFAULT_WINDOW_DAYS : $days;
    }

    /**
     * 窗口内已支付订单金额之和（v10 `order_status=1`、`order_time >= cutoff`），按会员分组，两位小数字符串。
     *
     * @param array<int, int> $userIds
     *
     * @return array<int, string>
     */
    private function fetchPayAmounts(array $userIds, string $windowStart): array
    {
        /** @var \think\db\Query $query */
        $query = Db::name('payment_order');
        $rows  = $query
            ->whereIn('user_id', $userIds)
            ->where('status', 1)
            ->where('created_at', '>=', $windowStart)
            ->field(['user_id', 'SUM(price) AS amount'])
            ->group('user_id')
            ->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['user_id']] = number_format(round((float) $row['amount'], 2), 2, '.', '');
        }

        return $result;
    }

    /**
     * @param array<int, int> $userIds
     *
     * @return array<int, string> user_id -> 全部时间范围内 user_record 的最大 created_at
     */
    private function fetchLastActiveAt(array $userIds): array
    {
        // `Db::name()` 的声明返回类型是 `think\db\BaseQuery`（无 `group()`），
        // 实际运行时是 `think\db\Query`；用 `@var` 显式标注给 PHPStan，不改变
        // 运行时行为（同 `SearchService::resolveOrderedIds()` 既有写法）。
        /** @var \think\db\Query $query */
        $query = Db::name('user_record');
        $rows  = $query
            ->whereIn('user_id', $userIds)
            ->field(['user_id', 'MAX(created_at) AS last_active_at'])
            ->group('user_id')
            ->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            if ($row['last_active_at'] !== null) {
                $result[(int) $row['user_id']] = (string) $row['last_active_at'];
            }
        }

        return $result;
    }

    /**
     * 窗口内 `type=4` 明细，按用户分组；同时把 `mid=1/2/12` 涉及的 `rid`
     * 批量回查一次 `type_id`（不逐条查），拼进每条记录里。
     *
     * @param array<int, int> $userIds
     *
     * `vodTags`：该会员窗口内看过的不重复影片（`vod` 表里存在的，按 `vod.id` 升序）各自的标签名列表。
     *
     * @return array<int, array{records: array<int, array{mid: int, type_id: int|null, position: int, duration: int}>, watchCnt: int, vodTags: array<int, array<int, string>>}>
     */
    private function fetchWindowStats(array $userIds, string $windowStart): array
    {
        $rows = Db::name('user_record')
            ->whereIn('user_id', $userIds)
            ->where('type', self::TYPE_PLAY)
            ->where('created_at', '>=', $windowStart)
            ->field(['user_id', 'mid', 'rid', 'position', 'duration'])
            ->order('id', 'asc')
            ->select()->toArray();

        if ($rows === []) {
            return [];
        }

        // 按 mid 收集需要回查 type_id 的 rid，一次性 whereIn 查出映射表，
        // 避免对每条 user_record 各发一次查询。
        $ridsByMid = [];
        foreach ($rows as $row) {
            $mid = (int) $row['mid'];
            if (!array_key_exists($mid, self::MID_CONTENT_TABLE)) {
                continue;
            }
            $ridsByMid[$mid][(int) $row['rid']] = true;
        }

        $typeIdByMidRid = [];
        foreach ($ridsByMid as $mid => $ridSet) {
            $table = self::MID_CONTENT_TABLE[$mid];
            $ids   = array_keys($ridSet);

            $contentRows = Db::name($table)->whereIn('id', $ids)->field(['id', 'type_id'])->select()->toArray();
            foreach ($contentRows as $contentRow) {
                $typeIdByMidRid[$mid][(int) $contentRow['id']] = (int) $contentRow['type_id'];
            }
        }

        $tagsByVod = $this->fetchVodTags(array_keys($typeIdByMidRid[self::MID_VOD] ?? []));

        $result = [];
        foreach ($rows as $row) {
            $userId = (int) $row['user_id'];
            $mid    = (int) $row['mid'];
            $rid    = (int) $row['rid'];
            if ($mid === self::MID_VOD && isset($typeIdByMidRid[$mid][$rid])) {
                $result[$userId]['vodTags'][$rid] = $tagsByVod[$rid] ?? [];
            }

            $result[$userId]['records'][] = [
                'mid'      => $mid,
                'type_id'  => $typeIdByMidRid[$mid][$rid] ?? null,
                'position' => (int) $row['position'],
                'duration' => (int) $row['duration'],
            ];
            $result[$userId]['watchCnt'] = ($result[$userId]['watchCnt'] ?? 0) + 1;
            $result[$userId]['vodTags'] ??= [];
        }
        foreach ($result as &$stats) {
            ksort($stats['vodTags']);
        }
        unset($stats);

        return $result;
    }

    /**
     * @param array<int, int> $vodIds
     *
     * @return array<int, array<int, string>> vod_id -> 标签名（按 `content_tag.sort`）
     */
    private function fetchVodTags(array $vodIds): array
    {
        if ($vodIds === []) {
            return [];
        }
        /** @var \think\db\Query $query */
        $query = Db::name('content_tag');
        $rows  = $query->alias('ct')
            ->join('tag t', 't.id = ct.tag_id')
            ->where('ct.mid', self::MID_VOD)
            ->whereIn('ct.rid', $vodIds)
            ->field(['ct.rid', 't.name'])
            ->order(['ct.rid' => 'asc', 'ct.sort' => 'asc', 'ct.tag_id' => 'asc'])
            ->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $name = trim((string) $row['name']);
            if ($name !== '') {
                $result[(int) $row['rid']][] = $name;
            }
        }

        return $result;
    }

    /**
     * v10 `UserProfileBuilder.php:104-136`：按 `type_id` 计数，降序（并列先出现的在前）取前 5，`w` 为占全部计数的比例。
     *
     * @param array<int, array{mid: int, type_id: int|null, position: int, duration: int}> $records
     *
     * @return array<int, array{type_id: int, w: float}>
     */
    private function calcPreferTypes(array $records): array
    {
        $counts = [];
        foreach ($records as $record) {
            if ($record['type_id'] === null || $record['type_id'] <= 0) {
                continue;
            }
            $counts[$record['type_id']] = ($counts[$record['type_id']] ?? 0) + 1;
        }

        if ($counts === []) {
            return [];
        }

        $total = array_sum($counts);
        arsort($counts);

        $result = [];
        foreach (array_slice($counts, 0, self::PREFER_TOP_N, true) as $typeId => $count) {
            $result[] = ['type_id' => $typeId, 'w' => round($count / $total, 4)];
        }

        return $result;
    }

    /**
     * v10 `UserProfileBuilder.php:138-164`：每部影片的每个标签计 1 次，降序（并列先出现的在前）取前 5 个标签名。
     *
     * @param array<int, array<int, string>> $vodTags
     *
     * @return array<int, string>
     */
    private function calcPreferTags(array $vodTags): array
    {
        $counts = [];
        foreach ($vodTags as $tags) {
            foreach ($tags as $tag) {
                $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            }
        }
        arsort($counts);

        return array_map('strval', array_keys(array_slice($counts, 0, self::PREFER_TOP_N, true)));
    }

    /**
     * @param array<int, array{mid: int, type_id: int|null, position: int, duration: int}> $records
     */
    private function calcAvgCompletionRate(array $records): float
    {
        $rates = [];
        foreach ($records as $record) {
            if ($record['duration'] <= 0) {
                continue;
            }
            $rates[] = min(1.0, $record['position'] / $record['duration']);
        }

        if ($rates === []) {
            return 0.0;
        }

        return round(array_sum($rates) / count($rates), 4);
    }

    private function calcActivityLevel(int $watchCntWindow): int
    {
        return match (true) {
            $watchCntWindow >= 16 => 3,
            $watchCntWindow >= 4  => 2,
            $watchCntWindow >= 1  => 1,
            default               => 0,
        };
    }

    /**
     * @param array<int, array{type_id: int, w: float}> $preferTypes
     * @param array<int, string>                         $preferTags
     */
    private function upsertProfile(
        int $userId,
        array $preferTypes,
        array $preferTags,
        float $avgCompletionRate,
        int $watchCntWindow,
        string $payAmountWindow,
        int $activityLevel,
        ?string $lastActiveAt,
        string $today,
        string $now,
    ): void {
        $fields = [
            'prefer_types'        => $preferTypes === [] ? null : json_encode($preferTypes, JSON_THROW_ON_ERROR),
            'prefer_tags'         => $preferTags  === [] ? null : json_encode($preferTags, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'avg_completion_rate' => number_format($avgCompletionRate, 4, '.', ''),
            'watch_cnt_window'    => $watchCntWindow,
            'pay_amount_window'   => $payAmountWindow,
            'activity_level'      => $activityLevel,
            'last_active_at'      => $lastActiveAt,
            'calc_date'           => $today,
            'updated_at'          => $now,
        ];

        $exists = Db::name('user_profile')->where('user_id', $userId)->count() > 0;

        if ($exists) {
            Db::name('user_profile')->where('user_id', $userId)->update($fields);

            return;
        }

        Db::name('user_profile')->insert(array_merge($fields, [
            'user_id'    => $userId,
            'created_at' => $now,
        ]));
    }
}
