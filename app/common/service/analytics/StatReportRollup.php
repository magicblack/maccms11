<?php

declare(strict_types=1);

namespace app\common\service\analytics;

use RuntimeException;
use think\db\PDOConnection;
use think\db\Query;
use think\facade\Db;

/**
 * v10 运营统计聚合中 `stat_day`/`stat_day_dim` 之外的部分。
 * 由 {@see StatRollupService} 调用：先在事务外 `compute*()` 算好，再在写 `stat_day` 的同一事务里 `write*()`（先删后插，幂等）。
 * 逐项口径与 v10 行号见 「指标口径」表。
 *
 * 与 v10 的差别：
 * - 内容按日的 `order_cnt`/`order_amount` 读 `content_unlock`（v11 的积分解锁/购买记录，`UlogUnlockStep` 把 v10 `mac_ulog`
 *   里 `ulog_points>0` 的购买迁到这里）。v10 用 `ulog_type=1` 计「购买」，而 v10 的 type 1 是「浏览」（`mac_get_ulog_type_text()`），
 *   影片的浏览记录会被当成购买；这里按 v10 代码注释的本意（积分解锁/购买）取数。
 * - 内容模块号：漫画在 v10/v11 都是 12，v10 聚合代码写成 8（那是演员），这里按 12。
 */
final class StatReportRollup
{
    /** v10 `insertDayDimsBySession()` 的五个会话维度 => `stat_session` 列（channel 是 v11 的 `first_source`）。 */
    public const SESSION_DIMS = ['device' => 'device_type', 'os' => 'os', 'browser' => 'browser', 'channel' => 'first_source', 'region' => 'region_code'];

    public const DIM_CATEGORY = 'category';

    /**
     * 运营日报的身份分组专用维度。
     *
     * 三个键互斥且覆盖全部 PV：`member`（`stat_pv.user_id>0`，优先级最高）、
     * `visitor`（无会员 ID 但 `visitor_id` 非空）、`empty`（两者都为空）。
     * `pv_count` 是浏览记录数；`uv_count` 是会话按 `visitor_id` 去重的人数
     * （空串不计入），`empty.uv_count` 恒为 0，由报表显示「无法识别」。
     * 这三个桶只由日聚合写入，不进入 `AnalyticsReportService::DIM_TYPES`
     * 的通用维度接口。当天有至少一条 PV 或会话时零值也会写，作为
     * 「该日已统计」的标记；完全没有源记录的空日不写维度行（仍视为未统计，
     * 不把没采集当真实 0）；旧日聚合没有这三个桶时报表显示未统计而不是 0。
     */
    public const DIM_IDENTITY = 'identity';

    public const IDENTITY_MEMBER = 'member';

    public const IDENTITY_VISITOR = 'visitor';

    public const IDENTITY_EMPTY = 'empty';

    /** v10 `countPvByDevice()` 的四个具名设备，其余归 other。 */
    private const PV_DEVICES = ['web', 'h5', 'android', 'ios'];

    /** `stat_pv.content_ref` 前缀 => 模块号（v10 内容按日只统计 vod/art/manga）。 */
    private const CONTENT_KINDS = ['vod' => 1, 'art' => 2, 'manga' => 12];

    /** v10 `buildRetentionRates()` 的三个回访间隔。 */
    public const RETENTION_DAYS = [1, 7, 30];

    /**
     * ：行为块的会话级临时表（`CREATE TEMPORARY TABLE`，连接关闭即消失）。
     * 不是迁移、不是持久表，也不写节点本地磁盘。
     */
    private const BEHAVIOR_PATH_STAGE = 'tmp_1962_stat_path_day';

    private const BEHAVIOR_FLOW_STAGE = 'tmp_1962_stat_flow_day';

    /** 每个分片覆盖的主键宽度（行数上界）。测试可用环境变量调小以强制多分片。 */
    private const BEHAVIOR_SHARD_ID_SPAN = 50000;

    /** 分片宽度的环境变量覆盖名（仅测试/极端场景，非法值按默认处理）。 */
    private const BEHAVIOR_SHARD_ENV = 'STAT_1962_SHARD_ID_SPAN';

    public const COHORT_REGISTER = 'register';

    /**
     * `stat_day` 的 v10 指标列，以及要写进 `stat_retention` 的注册会员留存格子。
     *
     * @param array{session_count: int, event_counts: array<string, int>} $metrics {@see StatRollupService} 已算好的当日基础指标
     *
     * @return array{columns: array<string, int|float|string>, cohorts: list<array{cohort_date: string, interval_days: int, cohort_size: int, returned_count: int}>}
     */
    public static function computeDayOverview(string $bucketDate, string $from, string $to, array $metrics): array
    {
        $mauFrom = date('Y-m-d 00:00:00', (int) strtotime($bucketDate . ' -29 days'));

        $paid = static fn (): Query => self::q('payment_order')->where('status', 1)->where('paid_at', '>=', $from)->where('paid_at', '<', $to);
        /** @var array{cnt: int|string, amount: string|null} $order */
        $order = $paid()->fieldRaw('COUNT(*) AS cnt, SUM(price) AS amount')->find();
        // 储值订单 = 已付订单去掉现金会员升级订单（`remarks.biz = member_upgrade`，v11 新增；v10 只有储值订单）
        $recharge = (string) $paid()
            ->whereRaw("(remarks IS NULL OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(remarks, '$.biz')), '') <> 'member_upgrade')")
            ->sum('price');

        /** @var array{cnt: int|string, duration: int|string|null, bounce: int|string|null} $session */
        $session = self::q('stat_session')->where('started_at', '>=', $from)->where('started_at', '<', $to)
            ->fieldRaw('COUNT(*) AS cnt, SUM(duration_sec) AS duration, SUM(is_bounce) AS bounce')->find();
        $sessionCount = (int) $session['cnt'];

        $columns = [
            'new_reg'                  => (int) self::q('user')->where('created_at', '>=', $from)->where('created_at', '<', $to)->count(),
            'user_login_dau'           => (int) self::q('user')->where('login_at', '>=', $from)->where('login_at', '<', $to)->count(),
            'user_active_mau'          => (int) self::q('user')->where('login_at', '>=', $mauFrom)->where('login_at', '<', $to)->count(),
            'order_paid_cnt'           => (int) $order['cnt'],
            'order_paid_amount'        => number_format((float) ($order['amount'] ?? 0), 2, '.', ''),
            'recharge_amount'          => number_format((float) $recharge, 2, '.', ''),
            'ad_impression'            => (int) ($metrics['event_counts']['ad_impression'] ?? 0),
            'ad_click'                 => (int) ($metrics['event_counts']['ad_click'] ?? 0),
            'avg_session_duration_sec' => $sessionCount > 0 ? (int) round((int) $session['duration'] / $sessionCount) : 0,
            // 行为块用未四舍五入的合计，避免把逐日平均值再平均。is_bounce 与 bounce_session_count 不是同一口径。
            'session_duration_sec_sum' => (int) ($session['duration'] ?? 0),
            'session_is_bounce_count'  => (int) ($session['bounce'] ?? 0),
        ];

        /** @var array<int, array{device: string, cnt: int|string}> $devices */
        $devices = self::q('stat_pv')->alias('p')->join('stat_session s', 's.session_id = p.session_id', 'left')
            ->fieldRaw("COALESCE(NULLIF(s.device_type, ''), 'other') AS device, COUNT(*) AS cnt")
            ->where('p.created_at', '>=', $from)->where('p.created_at', '<', $to)
            ->group('device')->select()->toArray();
        foreach ([...self::PV_DEVICES, 'other'] as $device) {
            $columns['pv_' . $device] = 0;
        }
        foreach ($devices as $row) {
            $key = in_array($row['device'], self::PV_DEVICES, true) ? $row['device'] : 'other';
            $columns['pv_' . $key] += (int) $row['cnt'];
        }

        $cohorts = [];
        foreach (self::RETENTION_DAYS as $days) {
            $cohort = self::registerCohort($bucketDate, $days, $from, $to);
            // v10 `calcRetentionRate()`：`round(回访 * 100 / 注册数, 2)`，注册数为 0 时 0
            $columns['retention_d' . $days] = $cohort['cohort_size'] > 0 ? number_format(round($cohort['returned_count'] * 100 / $cohort['cohort_size'], 2), 2, '.', '') : '0.00';
            $cohorts[]                      = $cohort;
        }

        return ['columns' => $columns, 'cohorts' => $cohorts];
    }

    /**
     * v10 `calcRetentionRate()`：`$days` 天前注册的会员中，当日有会话的人数。
     *
     * @return array{cohort_date: string, interval_days: int, cohort_size: int, returned_count: int}
     */
    private static function registerCohort(string $bucketDate, int $days, string $from, string $to): array
    {
        $cohortDate = date('Y-m-d', (int) strtotime($bucketDate . " -{$days} days"));
        $cohortFrom = $cohortDate . ' 00:00:00';
        $cohortTo   = date('Y-m-d 00:00:00', (int) strtotime($cohortDate . ' +1 day'));

        $size     = (int) self::q('user')->where('created_at', '>=', $cohortFrom)->where('created_at', '<', $cohortTo)->count();
        $returned = $size === 0 ? 0 : (int) (self::q('stat_session')->alias('s')->join('user u', 'u.id = s.user_id')
            ->where('u.created_at', '>=', $cohortFrom)->where('u.created_at', '<', $cohortTo)
            ->where('s.started_at', '>=', $from)->where('s.started_at', '<', $to)
            ->fieldRaw('COUNT(DISTINCT s.user_id) AS n')->find()['n'] ?? 0);

        return ['cohort_date' => $cohortDate, 'interval_days' => $days, 'cohort_size' => $size, 'returned_count' => $returned];
    }

    /**
     * 日维度：五个会话维度 + category。会话维度口径同 #334 的地区维度（PV 按所属会话的取值归组；会话数、近似 UV 按当日开始的会话），
     * 每个会话只编入一个桶，所以五个会话维度的完整分组下 `pv_count`/`session_count` 可回加；
     * `uv_count` 是**组内** `visitor_id` 去重（`sessionDim()` 各桶内 `COUNT(DISTINCT NULLIF(visitor_id,''))`，
     * 不跨桶去重），同一访客跨桶各计一次，完整分组下也**不可相加**；同一天、同一会话集合的完整五维分组下，
     * 分项之和仍 ≥ `stat_day.uv_count`（跨桶重复计数），而含 Top 10 截断、`category` 或不同时间窗口的
     * 比较则没有固定大小关系（见 `docs/contracts/admin-analytics.md`「维度 UV 不可相加」）。
     * category 按 `stat_pv.type_id>0`，键 `type_<id>`（v10 `insertDayDimsByCategory()`）——只收有分类 PV 的会话，
     * 同一会话可跨分类各计一次（`COUNT(DISTINCT p.session_id)` 仅组内去重），因此 category 的 pv/session/uv 均**不可相加**。
     * 另写 `identity` 专用桶：会员/访客/空值三类，PV 互斥可回加，UV 按会话
     * `visitor_id` 去重但会员与游客可能共用同一访客标识，因此分项 UV **不可相加**，空值不参与 UV。
     *
     * @return array<string, array<string, array{pv_count: int, uv_count: int, session_count: int}>> dim_type => dim_key => 计数
     */
    public static function computeDayDims(string $from, string $to): array
    {
        $out = [];
        foreach (self::SESSION_DIMS as $dimType => $column) {
            $out[$dimType] = self::sessionDim($column, $from, $to);
        }
        $out[self::DIM_IDENTITY] = self::identityDaily($from, $to);

        /** @var array<int, array{type_id: int|string, pv_cnt: int|string, session_cnt: int|string, uv_cnt: int|string}> $rows */
        $rows = self::q('stat_pv')->alias('p')->join('stat_session s', 's.session_id = p.session_id', 'left')
            ->fieldRaw('p.type_id, COUNT(*) AS pv_cnt, COUNT(DISTINCT p.session_id) AS session_cnt, COUNT(DISTINCT NULLIF(s.visitor_id, \'\')) AS uv_cnt')
            ->where('p.created_at', '>=', $from)->where('p.created_at', '<', $to)->where('p.type_id', '>', 0)
            ->group('p.type_id')->select()->toArray();
        $out[self::DIM_CATEGORY] = [];
        foreach ($rows as $row) {
            $out[self::DIM_CATEGORY]['type_' . (int) $row['type_id']] = ['pv_count' => (int) $row['pv_cnt'], 'uv_count' => (int) $row['uv_cnt'], 'session_count' => (int) $row['session_cnt']];
        }

        return $out;
    }

    /**
     * 身份分组：PV 按 `stat_pv` 记录会员优先、其次非空访客标识、最后空值；
     * UV 按 `stat_session` 当日会话的非空 `visitor_id` 去重，并按会话上的
     * `user_id` 分组。空值 UV 不是一个人，固定写 0 并让报表显示「无法识别」。
     *
     * @return array<string, array{pv_count: int, uv_count: int, session_count: int}>
     */
    private static function identityDaily(string $from, string $to): array
    {
        /** @var array{total_pv: int|string, member_pv: int|string|null, visitor_pv: int|string|null, empty_pv: int|string|null}|null $pv */
        $pv = self::q('stat_pv')
            ->fieldRaw("COUNT(*) AS total_pv, SUM(CASE WHEN user_id > 0 THEN 1 ELSE 0 END) AS member_pv, SUM(CASE WHEN user_id = 0 AND visitor_id <> '' THEN 1 ELSE 0 END) AS visitor_pv, SUM(CASE WHEN user_id = 0 AND visitor_id = '' THEN 1 ELSE 0 END) AS empty_pv")
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)->find();

        /** @var array{session_cnt: int|string, member_uv: int|string|null, visitor_uv: int|string|null}|null $uv */
        $uv = self::q('stat_session')
            ->fieldRaw("COUNT(*) AS session_cnt, COUNT(DISTINCT CASE WHEN user_id > 0 THEN NULLIF(visitor_id, '') END) AS member_uv, COUNT(DISTINCT CASE WHEN user_id = 0 THEN NULLIF(visitor_id, '') END) AS visitor_uv")
            ->where('started_at', '>=', $from)->where('started_at', '<', $to)->find();

        // 完全没有源记录时保留「无维度行」：否则无法区分「真实 0」与「没采集」，
        // 也会破坏既有空日不写维度的约定。只要有任一会话/PV，零值照写。
        if ((int) ($pv['total_pv'] ?? 0) === 0 && (int) ($uv['session_cnt'] ?? 0) === 0) {
            return [];
        }

        return [
            self::IDENTITY_MEMBER  => ['pv_count' => (int) ($pv['member_pv'] ?? 0), 'uv_count' => (int) ($uv['member_uv'] ?? 0), 'session_count' => 0],
            self::IDENTITY_VISITOR => ['pv_count' => (int) ($pv['visitor_pv'] ?? 0), 'uv_count' => (int) ($uv['visitor_uv'] ?? 0), 'session_count' => 0],
            self::IDENTITY_EMPTY   => ['pv_count' => (int) ($pv['empty_pv'] ?? 0), 'uv_count' => 0, 'session_count' => 0],
        ];
    }

    /**
     * @return array<string, array{pv_count: int, uv_count: int, session_count: int}>
     */
    private static function sessionDim(string $column, string $from, string $to): array
    {
        $dims = [];
        /** @var array<int, array{dim_key: string, session_cnt: int|string, uv_cnt: int|string}> $sessionRows */
        $sessionRows = self::q('stat_session')
            ->fieldRaw("IFNULL(NULLIF(`{$column}`, ''), 'other') AS dim_key, COUNT(*) AS session_cnt, COUNT(DISTINCT NULLIF(visitor_id, '')) AS uv_cnt")
            ->where('started_at', '>=', $from)->where('started_at', '<', $to)
            ->group('dim_key')->select()->toArray();
        foreach ($sessionRows as $row) {
            $dims[(string) $row['dim_key']] = ['pv_count' => 0, 'uv_count' => (int) $row['uv_cnt'], 'session_count' => (int) $row['session_cnt']];
        }

        /** @var array<int, array{dim_key: string, pv_cnt: int|string}> $pvRows */
        $pvRows = self::q('stat_pv')->alias('p')->join('stat_session s', 's.session_id = p.session_id', 'left')
            ->fieldRaw("IFNULL(NULLIF(s.`{$column}`, ''), 'other') AS dim_key, COUNT(*) AS pv_cnt")
            ->where('p.created_at', '>=', $from)->where('p.created_at', '<', $to)
            ->group('dim_key')->select()->toArray();
        foreach ($pvRows as $row) {
            $key = (string) $row['dim_key'];
            $dims[$key] ??= ['pv_count' => 0, 'uv_count' => 0, 'session_count' => 0];
            $dims[$key]['pv_count'] = (int) $row['pv_cnt'];
        }

        return $dims;
    }

    /**
     * v10 `aggregateHour()`：该小时 PV 的 all 与 device 两种维度，`uv` 为去重访客（`visitor_id`，空串不计入，
     * ）、`session` 为去重会话。
     *
     * @return list<array{dim_type: string, dim_key: string, pv_count: int, uv_count: int, session_count: int}>
     */
    public static function computeHourDims(string $from, string $to): array
    {
        $base = static fn (): Query => self::q('stat_pv')->alias('p')->join('stat_session s', 's.session_id = p.session_id', 'left')
            ->where('p.created_at', '>=', $from)->where('p.created_at', '<', $to);
        $agg = 'COUNT(*) AS pv_cnt, COUNT(DISTINCT NULLIF(p.visitor_id, \'\')) AS uv_cnt, COUNT(DISTINCT p.session_id) AS session_cnt';

        /** @var array{pv_cnt: int|string, uv_cnt: int|string, session_cnt: int|string} $all */
        $all  = $base()->fieldRaw($agg)->find();
        $rows = [['dim_type' => 'all', 'dim_key' => '', 'pv_count' => (int) $all['pv_cnt'], 'uv_count' => (int) $all['uv_cnt'], 'session_count' => (int) $all['session_cnt']]];

        /** @var array<int, array{dim_key: string, pv_cnt: int|string, uv_cnt: int|string, session_cnt: int|string}> $devices */
        $devices = $base()->fieldRaw("IFNULL(NULLIF(s.device_type, ''), 'other') AS dim_key, " . $agg)->group('dim_key')->select()->toArray();
        foreach ($devices as $row) {
            $rows[] = ['dim_type' => 'device', 'dim_key' => (string) $row['dim_key'], 'pv_count' => (int) $row['pv_cnt'], 'uv_count' => (int) $row['uv_cnt'], 'session_count' => (int) $row['session_cnt']];
        }

        return $rows;
    }

    /**
     * v10 内容按日效果：当日有浏览的 vod/art/manga（`content_ref`），并上当日有收藏/想看/购买的内容（v10「互动可能发生在列表页」）。
     *
     * @return list<array<string, int|string>>
     */
    public static function computeContentDay(string $bucketDate, string $from, string $to): array
    {
        $rows  = [];
        $blank = ['type_id' => 0, 'view_pv' => 0, 'view_uv' => 0, 'play_or_read_cnt' => 0, 'avg_stay_ms' => 0, 'bounce_cnt' => 0, 'collect_add' => 0, 'want_add' => 0, 'order_cnt' => 0, 'order_amount' => '0.00'];

        /** @var array<int, array{content_ref: string, type_id: int|string, pv_cnt: int|string, uv_cnt: int|string, stay: string|null, bounce: int|string|null}> $views */
        $views = self::q('stat_pv')->alias('p')->join('stat_session s', 's.session_id = p.session_id', 'left')
            ->fieldRaw('p.content_ref, MAX(p.type_id) AS type_id, COUNT(*) AS pv_cnt, COUNT(DISTINCT NULLIF(p.visitor_id, \'\')) AS uv_cnt, AVG(p.stay_ms) AS stay, SUM(CASE WHEN s.is_bounce = 1 THEN 1 ELSE 0 END) AS bounce')
            ->where('p.created_at', '>=', $from)->where('p.created_at', '<', $to)
            ->where(static function (Query $q): void {
                foreach (array_keys(self::CONTENT_KINDS) as $kind) {
                    $q->whereOr('p.content_ref', 'like', $kind . ':%');
                }
            })
            ->group('p.content_ref')->select()->toArray();
        foreach ($views as $row) {
            [$kind, $id] = array_pad(explode(':', (string) $row['content_ref'], 2), 2, '');
            if (!isset(self::CONTENT_KINDS[$kind]) || (int) $id <= 0) {
                continue;
            }
            $key        = self::CONTENT_KINDS[$kind] . ':' . (int) $id;
            $rows[$key] = ['bucket_date' => $bucketDate, 'mid' => self::CONTENT_KINDS[$kind], 'content_id' => (int) $id] + array_merge($blank, [
                'type_id'          => (int) $row['type_id'],
                'view_pv'          => (int) $row['pv_cnt'],
                'view_uv'          => (int) $row['uv_cnt'],
                'play_or_read_cnt' => (int) $row['pv_cnt'],
                'avg_stay_ms'      => (int) round((float) ($row['stay'] ?? 0)),
                'bounce_cnt'       => (int) ($row['bounce'] ?? 0),
            ]);
        }

        // 收藏（type 2）与想看（type 3）：`user_record.created_at` 是最近一次发生时间（同 v10 `ulog_time`）
        /** @var array<int, array{mid: int|string, rid: int|string, type: int|string, cnt: int|string}> $records */
        $records = self::q('user_record')->fieldRaw('mid, rid, type, COUNT(*) AS cnt')
            ->whereIn('type', [2, 3])->where('rid', '>', 0)->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->group('mid, rid, type')->select()->toArray();
        foreach ($records as $r) {
            $key = (int) $r['mid'] . ':' . (int) $r['rid'];
            $rows[$key] ??= ['bucket_date' => $bucketDate, 'mid' => (int) $r['mid'], 'content_id' => (int) $r['rid']] + $blank;
            $rows[$key][(int) $r['type'] === 2 ? 'collect_add' : 'want_add'] = (int) $r['cnt'];
        }

        /** @var array<int, array{mid: string, target_id: int|string, cnt: int|string, points: int|string|null}> $unlocks */
        $unlocks = self::q('content_unlock')->fieldRaw('mid, target_id, COUNT(*) AS cnt, SUM(points) AS points')
            ->whereIn('mid', array_keys(self::CONTENT_KINDS))->where('target_id', '>', 0)->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->group('mid, target_id')->select()->toArray();
        foreach ($unlocks as $u) {
            $mid = self::CONTENT_KINDS[(string) $u['mid']];
            $key = $mid . ':' . (int) $u['target_id'];
            $rows[$key] ??= ['bucket_date' => $bucketDate, 'mid' => $mid, 'content_id' => (int) $u['target_id']] + $blank;
            $rows[$key]['order_cnt']    = (int) $u['cnt'];
            $rows[$key]['order_amount'] = number_format((float) ($u['points'] ?? 0), 2, '.', '');
        }

        // 只有互动、当天没有浏览的内容：按模块批量回填分类（v10 `lookupContentTypeIds()`）
        $missing = [];
        foreach ($rows as $key => $row) {
            if ((int) $row['view_pv'] === 0 && ($kind = array_search((int) $row['mid'], self::CONTENT_KINDS, true)) !== false) {
                $missing[$kind][$key] = (int) $row['content_id'];
            }
        }
        foreach ($missing as $kind => $ids) {
            /** @var array<int|string, int|string> $types */
            $types = self::q($kind)->whereIn('id', array_values(array_unique($ids)))->column('type_id', 'id');
            foreach ($ids as $key => $id) {
                $rows[$key]['type_id'] = (int) ($types[$id] ?? 0);
            }
        }

        return array_values($rows);
    }

    /**
     * 当日路径与流转。在事务外算完，由 {@see writeBehavior()} 在写 `stat_day`
     * 的同一事务里覆盖。
     *
     * 原实现是两条无 LIMIT 的 `GROUP BY` 后 `select()->toArray()`：单日 74 万组时 PHP 峰值 965MB，CLI
     * 256M 直接 OOM（`stat_day` 静默缺日）。这里改为按 `stat_pv.id` 分片、**在 SQL 侧**聚合，结果只落在
     * 会话级临时表里，PHP 一行结果集都不取：
     * - 分片按主键互斥切分（`[lo, hi]` 无缝覆盖 `[MIN(id), MAX(id)]`），`COUNT(*)`/`SUM(stay_ms)`
     *   可跨片相加，最终由 {@see writeBehavior()} 的 `GROUP BY` 合并；
     * - 每个分片的行数/组数有上界（默认 5 万个 id），与「当日组数」解耦；
     * - 分片循环以上一片的上界推进，直到 `id > MAX(id)`，**不设片数上限**，不会静默丢尾段。
     *
     * 临时表与后续 `startTrans()` 必须同一条 PDO 连接：调用方须把同一个 `$connection` 传给
     * {@see writeBehavior()} 与 {@see discardBehaviorStage()}（{@see \think\DbManager::connect()}
     * 对同一配置缓存实例，`Db::name()` 也走这条实例；本类显式持有它，避免重连后临时表消失）。
     *
     * @return array{path_staged: int, flow_staged: int} 临时表里的暂存行数（供搬运后校验）
     */
    public static function computeBehavior(string $from, string $to, ?PDOConnection $connection = null): array
    {
        $connection ??= self::connection();
        self::discardBehaviorStage($connection);

        $pvTable = self::q('stat_pv')->getTable();
        $connection->execute(self::stageDdl(self::BEHAVIOR_PATH_STAGE, '`route` varchar(255) NOT NULL DEFAULT \'\', `pv` bigint unsigned NOT NULL, `stay_sum` bigint unsigned NOT NULL'));
        $connection->execute(self::stageDdl(self::BEHAVIOR_FLOW_STAGE, '`prev_path` varchar(512) NOT NULL DEFAULT \'\', `route` varchar(255) NOT NULL DEFAULT \'\', `flow_cnt` bigint unsigned NOT NULL'));

        // 一次扫描拿全量边界与行数（同一快照）：用于分片覆盖校验与「搬 0 行」校验。
        $bounds = $connection->query(
            'SELECT COUNT(*) AS row_cnt,'
            . ' COALESCE(SUM(CASE WHEN `prev_path` <> \'\' THEN 1 ELSE 0 END), 0) AS flow_row_cnt,'
            . ' MIN(`id`) AS min_id, MAX(`id`) AS max_id'
            . ' FROM `' . $pvTable . '` WHERE `created_at` >= ? AND `created_at` < ?',
            [$from, $to],
        );
        $rowCount     = (int) ($bounds[0]['row_cnt'] ?? 0);
        $flowRowCount = (int) ($bounds[0]['flow_row_cnt'] ?? 0);
        $minId        = $bounds[0]['min_id'] ?? null;
        $maxId        = $bounds[0]['max_id'] ?? null;

        if ($rowCount > 0 && ($minId === null || $maxId === null)) {
            throw new RuntimeException('：stat_pv 当日有行但取不到 MIN/MAX(id)，拒绝写入空的 stat_path_day/stat_flow_day');
        }

        if ($rowCount > 0) {
            $windows = self::behaviorIdWindows((int) $minId, (int) $maxId);
            $lastTo  = $windows === [] ? null : $windows[count($windows) - 1][1];
            if ($lastTo !== (int) $maxId) {
                throw new RuntimeException(sprintf(
                    '：分片未覆盖到当日 MAX(id)（最后一片到 %s，MAX(id)=%d），拒绝静默漏算',
                    $lastTo === null ? 'null' : (string) $lastTo,
                    (int) $maxId,
                ));
            }

            $pathSql = 'INSERT INTO `' . self::BEHAVIOR_PATH_STAGE . '` (`route`, `pv`, `stay_sum`)'
                . ' SELECT `route`, COUNT(*), COALESCE(SUM(`stay_ms`), 0) FROM `' . $pvTable . '`'
                . ' WHERE `created_at` >= ? AND `created_at` < ? AND `id` BETWEEN ? AND ? GROUP BY `route`';
            $flowSql = 'INSERT INTO `' . self::BEHAVIOR_FLOW_STAGE . '` (`prev_path`, `route`, `flow_cnt`)'
                . ' SELECT `prev_path`, `route`, COUNT(*) FROM `' . $pvTable . '`'
                . ' WHERE `created_at` >= ? AND `created_at` < ? AND `id` BETWEEN ? AND ? AND `prev_path` <> \'\''
                . ' GROUP BY `prev_path`, `route`';

            foreach ($windows as [$lo, $hi]) {
                $connection->execute($pathSql, [$from, $to, $lo, $hi]);
                $connection->execute($flowSql, [$from, $to, $lo, $hi]);
            }

            // 覆盖自检：分片聚合出的 PV 总数不得少于同一快照的当日行数（少了说明漏片/分片写失败）。
            $pathSum = (int) ($connection->query('SELECT COALESCE(SUM(`pv`), 0) AS total FROM `' . self::BEHAVIOR_PATH_STAGE . '`')[0]['total'] ?? 0);
            if ($pathSum < $rowCount) {
                throw new RuntimeException(sprintf('：分片聚合 PV 合计 %d < 当日 stat_pv 行数 %d，拒绝写入不完整的行为块', $pathSum, $rowCount));
            }
            $flowSum = (int) ($connection->query('SELECT COALESCE(SUM(`flow_cnt`), 0) AS total FROM `' . self::BEHAVIOR_FLOW_STAGE . '`')[0]['total'] ?? 0);
            if ($flowSum < $flowRowCount) {
                throw new RuntimeException(sprintf('：分片聚合流转合计 %d < 当日 prev_path 非空的 stat_pv 行数 %d', $flowSum, $flowRowCount));
            }
        }

        $pathStaged = (int) ($connection->query('SELECT COUNT(*) AS total FROM `' . self::BEHAVIOR_PATH_STAGE . '`')[0]['total'] ?? 0);
        $flowStaged = (int) ($connection->query('SELECT COUNT(*) AS total FROM `' . self::BEHAVIOR_FLOW_STAGE . '`')[0]['total'] ?? 0);

        if ($rowCount > 0 && $pathStaged === 0) {
            throw new RuntimeException('：当日有 stat_pv 行但行为块临时表为空，拒绝写入空的 stat_path_day');
        }

        return ['path_staged' => $pathStaged, 'flow_staged' => $flowStaged];
    }

    /**
     * 在调用方的事务里覆盖当日路径与流转（先删后插，重复 rollup 不累加）。
     *
     * ：只做「删旧行 + 从临时表 `INSERT…SELECT` 搬运」，不做 PHP 循环；
     * 搬运后按 {@see computeBehavior()} 记录的暂存行数校验，临时表消失/被清空时**抛异常回滚**，
     * 不会把空行为块 commit 出去。
     *
     * @param array{path_staged: int, flow_staged: int} $staged
     */
    public static function writeBehavior(string $bucketDate, string $now, array $staged, ?PDOConnection $connection = null): void
    {
        $connection ??= self::connection();
        $pathTable = self::q('stat_path_day')->getTable();
        $flowTable = self::q('stat_flow_day')->getTable();

        $connection->execute('DELETE FROM `' . $pathTable . '` WHERE `bucket_date` = ?', [$bucketDate]);
        $movedPaths = $connection->execute(
            'INSERT INTO `' . $pathTable . '` (`bucket_date`, `route`, `pv_count`, `stay_ms_sum`, `computed_at`, `created_at`, `updated_at`)'
            . ' SELECT ?, `route`, SUM(`pv`), SUM(`stay_sum`), ?, ?, ? FROM `' . self::BEHAVIOR_PATH_STAGE . '` GROUP BY `route`',
            [$bucketDate, $now, $now, $now],
        );

        $connection->execute('DELETE FROM `' . $flowTable . '` WHERE `bucket_date` = ?', [$bucketDate]);
        $movedFlows = $connection->execute(
            'INSERT INTO `' . $flowTable . '` (`bucket_date`, `prev_path`, `route`, `flow_cnt`, `computed_at`, `created_at`, `updated_at`)'
            . ' SELECT ?, `prev_path`, `route`, SUM(`flow_cnt`), ?, ?, ? FROM `' . self::BEHAVIOR_FLOW_STAGE . '` GROUP BY `prev_path`, `route`',
            [$bucketDate, $now, $now, $now],
        );

        self::assertMoved($movedPaths, $staged['path_staged'], 'stat_path_day');
        self::assertMoved($movedFlows, $staged['flow_staged'], 'stat_flow_day');
    }

    /**
     * 丢弃行为块临时表。必须在事务外调用（调用方在 commit/rollback 之后）：
     * 临时表 DDL 虽不隐式提交，但放在事务里会让「失败整体回滚」的边界难讲清，异常路径也容易漏 drop。
     */
    public static function discardBehaviorStage(?PDOConnection $connection = null): void
    {
        $connection ??= self::connection();
        $connection->execute('DROP TEMPORARY TABLE IF EXISTS `' . self::BEHAVIOR_PATH_STAGE . '`');
        $connection->execute('DROP TEMPORARY TABLE IF EXISTS `' . self::BEHAVIOR_FLOW_STAGE . '`');
    }

    /** 写入行数与暂存行数必须同为零或同为正；否者说明临时表丢失/被清空。 */
    private static function assertMoved(int $moved, int $staged, string $table): void
    {
        if ($moved === $staged && $moved === 0) {
            return;
        }
        if ($moved > 0 && $staged > 0) {
            return;
        }

        throw new RuntimeException(sprintf(
            '：%s 搬运行数 %d 与暂存行数 %d 不一致（临时表可能丢失/被清空），拒绝提交空行为块',
            $table,
            $moved,
            $staged,
        ));
    }

    /**
     * 按主键把 `[minId, maxId]` 切成互不重叠、无缝隙的分片。
     *
     * 不设片数上限：窗口宽度在 `BEHAVIOR_SHARD_ID_SPAN` 与 `ceil(span/512)` 之间取大，
     * 片数通常 ≤512；即便主键空洞极大，也由「以上一片上界推进」保证覆盖到 `maxId`。
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function behaviorIdWindows(int $minId, int $maxId): array
    {
        $span   = $maxId - $minId + 1;
        $span   = max(1, $span);
        $window = max(self::behaviorShardSpan(), (int) ceil($span / 512));

        $windows = [];
        for ($lo = $minId; $lo <= $maxId; $lo += $window) {
            $windows[] = [$lo, min($maxId, $lo + $window - 1)];
        }

        return $windows;
    }

    /** 分片主键宽度；环境变量只给测试与极端场景用，非法值按默认处理。 */
    private static function behaviorShardSpan(): int
    {
        $raw = getenv(self::BEHAVIOR_SHARD_ENV);
        if ($raw === false || preg_match('/^[0-9]{1,7}$/', $raw) !== 1) {
            return self::BEHAVIOR_SHARD_ID_SPAN;
        }

        $value = (int) $raw;

        return $value < 1 ? self::BEHAVIOR_SHARD_ID_SPAN : $value;
    }

    /**
     * 与 `writeBehavior()` 的事务同一条连接：`DbManager::connect()` 对同一配置缓存实例，
     * `Db::name()` 也解析到这条实例；这里显式持有，避免中间重连导致临时表丢失。
     */
    private static function connection(): PDOConnection
    {
        /** @var PDOConnection $connection */
        $connection = Db::connect();

        return $connection;
    }

    /** 临时表建表语句：字符集/排序规则与 `stat_pv`/目标表一致，保证 GROUP BY 的合并口径相同。 */
    private static function stageDdl(string $table, string $columns): string
    {
        return 'CREATE TEMPORARY TABLE `' . $table . '` (' . $columns . ')'
            . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci';
    }

    /**
     * 在调用方的事务里写入日汇总的维度、内容按日与注册会员留存（先删该日/该格子的既有行再插，幂等）。
     *
     * @param array<string, array<string, array{pv_count: int, uv_count: int, session_count: int}>> $dims
     * @param list<array<string, int|string>>                                                       $content
     * @param list<array{cohort_date: string, interval_days: int, cohort_size: int, returned_count: int}> $cohorts
     */
    public static function writeDay(string $bucketDate, array $dims, array $content, array $cohorts, string $now): void
    {
        self::q('stat_day_dim')->where('bucket_date', $bucketDate)->whereIn('dim_type', array_keys($dims))->delete();
        $dimRows = [];
        foreach ($dims as $dimType => $values) {
            foreach ($values as $dimKey => $dim) {
                $dimRows[] = ['bucket_date' => $bucketDate, 'dim_type' => $dimType, 'dim_key' => mb_substr((string) $dimKey, 0, 100)] + $dim
                                                                                                                                      + ['computed_at' => $now, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach (array_chunk($dimRows, 500) as $chunk) {
            self::q('stat_day_dim')->insertAll($chunk);
        }

        self::q('stat_content_day')->where('bucket_date', $bucketDate)->delete();
        foreach (array_chunk($content, 500) as $chunk) {
            self::q('stat_content_day')->insertAll(array_map(static fn (array $r): array => $r + ['computed_at' => $now], $chunk));
        }

        foreach ($cohorts as $cohort) {
            self::q('stat_retention')->where('cohort_date', $cohort['cohort_date'])->where('cohort_type', self::COHORT_REGISTER)
                ->where('interval_days', $cohort['interval_days'])->delete();
            self::q('stat_retention')->insert($cohort + ['cohort_type' => self::COHORT_REGISTER, 'computed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /**
     * @param list<array{dim_type: string, dim_key: string, pv_count: int, uv_count: int, session_count: int}> $rows
     */
    public static function writeHour(string $bucketStart, array $rows, string $now): void
    {
        self::q('stat_hour_dim')->where('bucket_start', $bucketStart)->delete();
        if ($rows !== []) {
            self::q('stat_hour_dim')->insertAll(array_map(static fn (array $r): array => ['bucket_start' => $bucketStart] + $r
                                                                                                                          + ['computed_at' => $now, 'created_at' => $now, 'updated_at' => $now], $rows));
        }
    }

    /** `Db::name()` 声明的返回类型是 `BaseQuery`，这里统一标成 `Query`（同 `StatRollupService` 的 `@var` 写法）。 */
    private static function q(string $table): Query
    {
        /** @var Query $query */
        $query = Db::name($table);

        return $query;
    }
}
