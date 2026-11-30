<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\service\metric\MetricsService;
use app\common\util\Clock;
use think\facade\Db;

/**
 * v10 `biz.online`/`biz.pv5m`（，照 v10 `MonitorCron::collectBiz()`，`application/common/util/MonitorCron.php:224-247`）：
 * 近 5 分钟浏览的去重访客数与浏览数。v10 读 `mac_analytics_pageview`（`visitor_id`、`ts`），v11 对应统计采集的 `stat_pv`
 * （`visitor_id`、`created_at`，）。v10 在埋点表不存在时回退到请求数估算；v11 的 `stat_pv` 由迁移建好、恒存在，
 * 不需要回退。由 `metric:sample-resources` 的采样主锁节点与 `api.php/monitor/cron` 的 `biz` 阶段调用，同一分钟重复调用只多一次样本
 * （分钟值取均值，结果相同）。
 *
 * （身份口径）：`stat_pv.visitor_id` 可能为空（`AnalyticsVisitor` 对缺失/非法 Cookie 返回空串，
 * v10 兼容接口也接受空 `visitor_id`）。空串不是「一个访客」：`biz.online` 只对**有效标识**去重，
 * 否则所有未知请求会被 `COUNT(DISTINCT)` 并成 1 个人。`biz.pv5m` 仍统计全部浏览行（PV 与人数本来就是两个指标），
 * 未知量另写两个**请求量诊断**（`biz.online_unknown_pv` / `biz.online_unknown_sessions`），不冒充人数、
 * 不生成身份、不按 IP/会话折算人数。实现者提供的生产只读聚合（审核者未复核）显示未知 PV 占比较高；
 * 聚合不能证明具体请求入口或排除浏览器丢失标识，未知来源仍待验证。
 *
 * 这是对 v10 `COUNT(DISTINCT visitor_id)`（`MonitorCron.php:224-247`）的**有意偏离**（v10 明显 bug，
 * 类别 3）：空串不代表可识别身份，不能作为一个访客。正常访客采集链路不变；本改动仅修正计数语义。
 */
final class MonitorBizSampler
{
    public function __construct(private readonly MetricsService $metrics, private readonly Clock $clock)
    {
    }

    /** @return array{online: int, pv5m: int} */
    public function run(): array
    {
        $since = date('Y-m-d H:i:s', (int) $this->clock->now() - 300);
        // `Db::name()` 声明返回 `think\db\BaseQuery`（无 `fieldRaw()`），实际运行时是 `think\db\Query`；
        // 同 `StatRollupService`/`ContentQualityService` 的写法，用 `@var` 标注给 PHPStan。
        /** @var \think\db\Query $query */
        $query = Db::name('stat_pv');
        /** @var array{uv: int|string|null, pv: int|string|null, unknown_pv: int|string|null, unknown_sessions: int|string|null}|null $row */
        $row = $query->where('created_at', '>=', $since)->fieldRaw(
            "COUNT(DISTINCT NULLIF(visitor_id, '')) AS uv,"
            . ' COUNT(*) AS pv,'
            . " COALESCE(SUM(CASE WHEN visitor_id IS NULL OR visitor_id = '' THEN 1 ELSE 0 END), 0) AS unknown_pv,"
            . " COUNT(DISTINCT CASE WHEN visitor_id IS NULL OR visitor_id = '' THEN session_id END) AS unknown_sessions"
        )->find();

        $uv              = (int) ($row['uv'] ?? 0);
        $pv              = (int) ($row['pv'] ?? 0);
        $unknownPv       = (int) ($row['unknown_pv'] ?? 0);
        $unknownSessions = (int) ($row['unknown_sessions'] ?? 0);
        $this->metrics->recordMany([
            ['g', 'biz.online', '', $uv],
            ['g', 'biz.pv5m', '', $pv],
            ['g', 'biz.online_unknown_pv', '', $unknownPv],
            ['g', 'biz.online_unknown_sessions', '', $unknownSessions],
        ]);

        return ['online' => $uv, 'pv5m' => $pv];
    }
}
