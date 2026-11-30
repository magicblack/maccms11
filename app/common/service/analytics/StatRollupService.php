<?php

declare(strict_types=1);

namespace app\common\service\analytics;

use app\common\util\CacheKey;
use DateTime;
use InvalidArgumentException;
use think\facade\Db;

/**
 * `php think stat:rollup --granularity=hour|day [--at=]` 的业务逻辑
 * （阶段 16「AI 与数据分析」计划任务包 16B，取舍 6：「聚合一律预计算」）。
 * 数据源是 16A 交付的 `stat_session`/`stat_pv`/`stat_event` 三张明细表，
 * 写入 `stat_hour`/`stat_day` 两张聚合表。
 *
 * **字段口径**（与 `docs/contracts/admin-analytics.md`「PV/UV/会话数/
 * 跳出率」一节完全一致，此处不重复展开推导）：
 * - `pv_count`：窗口内 `stat_pv` 行数。
 * - `session_count`：`started_at` 落在窗口内的 `stat_session` 行数。
 * - `uv_count`：上述会话按 `visitor_id` 去重后的数量（`NULLIF(visitor_id,'')`，
 *   空串不计入）—— 起不再按 `(ip_truncated, device_category)` 去重：
 *   CGNAT 下大量真人共用一个 /24 会被并成极少数「访客」，现网 PV/UV 比因此失真到数百倍。
 * - `bounce_session_count`：上述会话中，其 `session_id` 在整个
 *   `stat_pv`（不限时间窗口）里出现次数 ≤ 1 的会话数。
 * - `event_counts`：窗口内 `stat_event` 按 `event_name` 分组计数，只含
 *   窗口内真实出现过的事件名。
 *
 * **幂等**：同一个 bucket 的重复计算在**同一事务内先 DELETE 该 bucket
 * 的既有行、再 INSERT 新计算结果**（不是条件更新）——选择这个方案是
 * 因为它不依赖"新值是否恰好等于旧值"，天然规避「MySQL affected rows
 * 按值是否变化计、导致条件更新型幂等测试在守卫被删掉后仍然看起来
 * 通过」的陷阱（见 /派单「陷阱」一节，15E 已实测踩过）。
 * `uk_bucket_start`/`uk_bucket_date` 唯一键是这个方案能正确定位「这一
 * 个 bucket 该覆盖哪一行」的基础。
 *
 * **地区维度**：`rollupDay()` 在写
 * `stat_day` 的同一事务里，先删该日 `dim_type='region'` 的全部 `stat_day_dim` 行、再按
 * `stat_session.region_code` 重写（只做日粒度，v10 后台也只读日表）。`pv_count` 按「PV 所属会话的省份」
 * 归组（`stat_pv` 左连 `stat_session`，会话可以是前一天开始的；找不到会话或省份为空 → `other`，
 * 同 v10 `ifnull(nullif(region_code,''),'other')`）；`session_count` 为 `started_at` 入窗口的会话数、
 * `uv_count` 为该省**组内**按 `visitor_id` 去重（空串不计入，）。`pv_count`/`session_count`
 * 在各省之间互斥穷尽、完整分组下相加等于 `stat_day`；`uv_count` **不可相加**（跨省访客每省各计一次），
 * 完整分组下分项之和 ≥ `stat_day.uv_count`，而 `GET /admin/analytics/dimensions`/`report` 只返回 PV 前 10 条，
 * 截断后连这个不等式也不保证（见 `docs/contracts/admin-analytics.md`「维度」一节的「维度 UV 不可相加」）。
 *
 * **v10 报表指标**：`rollupDay()` 在同一事务里另写
 * `stat_day` 的 v10 指标列（会员/订单/广告/时长/注册留存/分端 PV）、`stat_day_dim` 的六个维度（地区维度为其中之一，口径不变）、
 * `stat_content_day` 与 `stat_retention` 的注册会员留存格子；`rollupHour()` 另写 `stat_hour_dim`。口径与取数见 {@see StatReportRollup}。
 * ：同一事务再覆盖 `stat_path_day` / `stat_flow_day`，并把会话时长、`is_bounce` 的合计写进 `stat_day`，
 * 供后台运营报表的行为块读取。请求路径不再扫 `stat_pv`。
 * ：行为块不再把当日全量 `(prev_path, route)` 分组读进 PHP（旧实现单日 74 万组峰值 965MB、
 * CLI 256M 直接 OOM，`stat_day` 静默缺日）；改为按 `stat_pv.id` 分片在 SQL 侧聚合进会话级临时表，
 * 事务内只做「先删后插」搬运，PHP 峰值与当日组数解耦。
 *
 * **`--at` 未传时的默认 bucket**：取"最近一个已经完整结束"的
 * 小时/天——hour 是 `floor(now, 小时) - 1 小时`，day 是"昨天"。不默认
 * 计算"当前正在进行中"的 bucket，否则同一 bucket 在一天内被反复
 * （用不完整的数据）计算+覆盖，数值会随首次覆盖时点不同而漂移，
 * 不是真正的"最终值"。
 */
final class StatRollupService
{
    /**
     * ：rollup 写完聚合表之后，运营报表缓存（`analytics` 域）必须失效，
     * 否则后台报表会继续读到做 rollup 之前的结果（TTL 最长 600 秒）。
     */
    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    /**
     * @return array{bucket_start: string, pv_count: int, uv_count: int, session_count: int, bounce_session_count: int, event_counts: array<string, int>}
     *
     * @throws InvalidArgumentException `--at` 格式非法
     */
    public function rollupHour(?string $at): array
    {
        $bucketStart = self::resolveHourBucket($at);
        $from        = $bucketStart;
        $to          = date('Y-m-d H:i:s', (int) strtotime($bucketStart) + 3600);

        $metrics  = self::computeMetrics($from, $to);
        $hourDims = StatReportRollup::computeHourDims($from, $to);
        $now      = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            StatReportRollup::writeHour($bucketStart, $hourDims, $now);
            Db::name('stat_hour')->where('bucket_start', $bucketStart)->delete();
            Db::name('stat_hour')->insert([
                'bucket_start'         => $bucketStart,
                'pv_count'             => $metrics['pv_count'],
                'uv_count'             => $metrics['uv_count'],
                'session_count'        => $metrics['session_count'],
                'bounce_session_count' => $metrics['bounce_session_count'],
                'event_counts'         => json_encode($metrics['event_counts'], JSON_THROW_ON_ERROR),
                'computed_at'          => $now,
                'created_at'           => $now,
                'updated_at'           => $now,
            ]);
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();

            throw $e;
        }

        $this->cacheKey->bumpDomain(AnalyticsReportService::CACHE_DOMAIN);

        return array_merge(['bucket_start' => $bucketStart], $metrics);
    }

    /**
     * @return array{bucket_date: string, pv_count: int, uv_count: int, session_count: int, bounce_session_count: int, event_counts: array<string, int>}
     *
     * @throws InvalidArgumentException `--at` 格式非法
     */
    public function rollupDay(?string $at): array
    {
        $bucketDate = self::resolveDayBucket($at);
        $from       = $bucketDate . ' 00:00:00';
        $to         = date('Y-m-d 00:00:00', (int) strtotime($bucketDate . ' +1 day'));

        $metrics  = self::computeMetrics($from, $to);
        $overview = StatReportRollup::computeDayOverview($bucketDate, $from, $to, $metrics);
        $dims     = StatReportRollup::computeDayDims($from, $to);
        $content  = StatReportRollup::computeContentDay($bucketDate, $from, $to);

        // ：行为块改为 SQL 侧分片聚合 + 会话级临时表。
        // 同一个连接贯穿「建临时表 → 分片写 → 事务内搬运」，不重连（临时表是连接级的）；
        // 建表/写分片在事务外，drop 在 commit/rollback 之后，DDL 不进事务。
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $now        = date('Y-m-d H:i:s');

        try {
            $staged = StatReportRollup::computeBehavior($from, $to, $connection);

            $connection->startTrans();
            try {
                StatReportRollup::writeDay($bucketDate, $dims, $content, $overview['cohorts'], $now);
                StatReportRollup::writeBehavior($bucketDate, $now, $staged, $connection);

                Db::name('stat_day')->where('bucket_date', $bucketDate)->delete();
                Db::name('stat_day')->insert($overview['columns'] + [
                    'bucket_date'          => $bucketDate,
                    'pv_count'             => $metrics['pv_count'],
                    'uv_count'             => $metrics['uv_count'],
                    'session_count'        => $metrics['session_count'],
                    'bounce_session_count' => $metrics['bounce_session_count'],
                    'event_counts'         => json_encode($metrics['event_counts'], JSON_THROW_ON_ERROR),
                    'computed_at'          => $now,
                    'created_at'           => $now,
                    'updated_at'           => $now,
                ]);
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollback();

                throw $e;
            }
        } finally {
            // 无论成功、失败还是分片中途异常，临时表都在事务外丢弃；连接上不留残留。
            StatReportRollup::discardBehaviorStage($connection);
        }

        $this->cacheKey->bumpDomain(AnalyticsReportService::CACHE_DOMAIN);

        return array_merge(['bucket_date' => $bucketDate], $metrics);
    }

    /**
     * 会话数、UV、跳出数全部在 SQL 侧聚合：不把窗口内的会话读进 PHP、不拼 `whereIn(<几十万个 session_id>)`
     * ——官网一天 26.7 万会话时，旧写法 RSS 约 470MB、单核跑 40 多分钟仍未结束。
     * - UV：`COUNT(DISTINCT NULLIF(visitor_id, ''))`；
     * - 跳出数：窗口内会话里，相关子查询 `(SELECT COUNT(*) FROM stat_pv WHERE stat_pv.session_id = s.session_id) <= 1` 成立的行数
     *   （按会话走 `stat_pv.idx_session_id`；PV 不限时间窗口，口径同旧写法与 `docs/contracts/admin-analytics.md`）。
     * 用查询构造器 + `fieldRaw()` 表达（`Db::name()` 声明的返回类型是 `think\db\BaseQuery`，用 `@var` 标注成 `Query`，同本类其它查询）。
     *
     * @return array{pv_count: int, uv_count: int, session_count: int, bounce_session_count: int, event_counts: array<string, int>}
     */
    private static function computeMetrics(string $from, string $to): array
    {
        $pvCount = (int) Db::name('stat_pv')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->count();

        /** @var \think\db\Query $sessionQuery */
        $sessionQuery = Db::name('stat_session');
        /** @var array{session_count: int|string|null, uv_count: int|string|null}|null $agg */
        $agg = $sessionQuery
            ->where('started_at', '>=', $from)
            ->where('started_at', '<', $to)
            ->fieldRaw("COUNT(*) AS session_count, COUNT(DISTINCT NULLIF(`visitor_id`, '')) AS uv_count")
            ->find();
        $sessionCount = (int) ($agg['session_count'] ?? 0);
        $uvCount      = (int) ($agg['uv_count'] ?? 0);

        $pvTable = Db::name('stat_pv')->getTable();
        /** @var \think\db\Query $bounceQuery */
        $bounceQuery = Db::name('stat_session');
        $bounceCount = (int) $bounceQuery->alias('s')
            ->where('s.started_at', '>=', $from)
            ->where('s.started_at', '<', $to)
            ->whereRaw('(SELECT COUNT(*) FROM `' . $pvTable . '` p WHERE p.session_id = s.session_id) <= 1')
            ->count();

        /** @var \think\db\Query $eventQuery */
        $eventQuery = Db::name('stat_event');
        /** @var array<int, array{event_name: string, cnt: int}> $eventRows */
        $eventRows = $eventQuery
            ->fieldRaw('event_name, COUNT(*) AS cnt')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->group('event_name')
            ->select()
            ->toArray();

        $eventCounts = [];
        foreach ($eventRows as $row) {
            $eventCounts[(string) $row['event_name']] = (int) $row['cnt'];
        }

        return [
            'pv_count'             => $pvCount,
            'uv_count'             => $uvCount,
            'session_count'        => $sessionCount,
            'bounce_session_count' => $bounceCount,
            'event_counts'         => $eventCounts,
        ];
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function resolveHourBucket(?string $at): string
    {
        if ($at === null) {
            return date('Y-m-d H:00:00', (int) strtotime('-1 hour'));
        }

        $parsed = DateTime::createFromFormat('Y-m-d H:i', $at) ?: DateTime::createFromFormat('Y-m-d H:i:s', $at);
        if ($parsed === false) {
            throw new InvalidArgumentException('--at 格式非法，hour 粒度需要 "Y-m-d H:i" 形如 2026-09-20 13:00');
        }

        return $parsed->format('Y-m-d H:00:00');
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function resolveDayBucket(?string $at): string
    {
        if ($at === null) {
            return date('Y-m-d', (int) strtotime('-1 day'));
        }

        $parsed = DateTime::createFromFormat('Y-m-d', $at);
        if ($parsed === false || $parsed->format('Y-m-d') !== $at) {
            throw new InvalidArgumentException('--at 格式非法，day 粒度需要 "Y-m-d" 形如 2026-09-20');
        }

        return $at;
    }
}
