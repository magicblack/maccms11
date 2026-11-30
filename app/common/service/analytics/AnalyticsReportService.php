<?php

declare(strict_types=1);

namespace app\common\service\analytics;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\IpRegionService;
use app\common\util\CacheKey;
use think\db\Query;
use think\facade\Db;
use think\facade\Log;

/**
 * 后台运营统计报表：概览、维度、行为、内容四块。
 *
 * - 四块都读 `stat:rollup` 日汇总：概览 / 维度 / 内容读 `stat_day` / `stat_day_dim` / `stat_content_day`，
 *   行为块读 `stat_path_day` / `stat_flow_day` 以及 `stat_day` 上的会话合计。
 *   请求里不扫 `stat_pv` / `stat_session`：线上 7 天分组超过 Web 的 8 秒读超时，连接被断开后整页 500。
 * - 热门路径与流转的日期窗口仍封顶为区间最后 31 天。明细扫描的下界若不是当天 0 点，日桶从下一天起算
 *   （那一天在旧查询里只覆盖最后 1 秒）。平均停留与跳出率仍用整个 `from..to` 的会话合计，不套这 31 天。
 *
 * 与 v10 的差别：
 * - 概览的跳出率按区间 `SUM(bounce_session_count) / SUM(session_count)` 现算（v11 不落库派生值），与总览及区间契约同口径，不再逐日平均；
 * - 维度的 `name`：region 为省份名、category 为分类名（v10 显示原始键）；
 * - 内容 `content_key` 的漫画前缀按模块号 12（v10 `midText()` 把 8 当漫画，那是演员）。
 */
final class AnalyticsReportService
{
    public const MAX_RANGE_DAYS = 366;

    /**
     * L1 缓存域。整份报表结果存 Valkey，key 带内容域版本号，
     * `stat:rollup`/`stat:prune` 与内容域 `bumpDomain()` 都会让它失效。
     */
    public const CACHE_DOMAIN = 'analytics';

    /** 区间含今天：报表会随当日实时数据变化，只缓存 60 秒。 */
    public const CACHE_TTL_TODAY = 60;

    /** 纯历史区间（`to` 早于今天）：当天不会再变，缓存 600 秒。 */
    public const CACHE_TTL_HISTORY = 600;

    /** 报表结果随这些域的 `bumpDomain()` 失效（key 里的版本号段）。 */
    private const CACHE_VERSION_DOMAINS = ['type', 'vod', 'art', 'manga', 'actor'];

    public function __construct(private readonly ?CacheKey $cacheKey = null)
    {
    }

    /**
     * L1 缓存依赖。可空构造是为了让 `tests/fixtures/AnalyticsExportNoZipProbe.php`
     * 这种「`php -n` 子进程探针」能不带容器直接 new（它在读库之前就被 guard
     * 拦下，根本不会走到缓存路径）。正常请求里由容器自动注入。
     */
    private function cacheKey(): CacheKey
    {
        return $this->cacheKey ?? app(CacheKey::class);
    }

    /** v10 `Analytics::index()` 的 `$allowDims`，缺省 device。 */
    public const DIM_TYPES = ['device', 'region', 'category', 'channel', 'os', 'browser'];

    /** v10 行为块的扫描窗口上限（秒）。 */
    private const BEHAVIOR_WINDOW = 31 * 86400;

    /** 模块号 => [表, content_key 前缀]。 */
    private const CONTENT = [1 => ['vod', 'vod'], 2 => ['art', 'art'], 12 => ['manga', 'manga']];

    /** 只认名称、不进冷门候选的模块号：v10 内容按日表的 `mid=8` 是演员页。 */
    private const NAME_ONLY = [8 => ['actor', 'actor']];

    /**
     * @return array{overview: array<string, mixed>, dimension: list<array<string, mixed>>, behavior: array<string, mixed>, content: array{hot: list<array<string, mixed>>, cold: list<array<string, mixed>>}}
     *
     * @throws ApiException validation_failed（区间非法、超过上限或维度不在白名单）
     */
    public function build(string $from, string $to, string $dimType): array
    {
        self::assertRange($from, $to);
        if (!in_array($dimType, self::DIM_TYPES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        //  L1：7 天区间一次约 27 秒，而运营报表是「同一个区间反复刷新」
        // 的典型读多写少场景。整份结果入 Valkey，key 带内容域版本号（改了影片/分类
        // 就不再命中旧结果）、TTL 按区间是否含今天分两档。
        // 字面量域名：`CacheShapeDomainRegistryScanTest` 的正/反向防线都靠扫字面量
        // `make('analytics', …)`；写成常量会让它认不出这个域。
        $key    = $this->cacheKey()->make('analytics', '_', $this->cacheRest($from, $to, $dimType));
        $cached = $this->cacheKey()->get($key);
        if (is_array($cached)) {
            /** @var array{overview: array<string, mixed>, dimension: list<array<string, mixed>>, behavior: array<string, mixed>, content: array{hot: list<array<string, mixed>>, cold: list<array<string, mixed>>}} $cached */
            return $cached;
        }

        // 行为块放最后：它若把连接读超时打成 2006，后面的查询也会失败。概览、维度、内容先算进内存。
        $overview  = $this->overview($from, $to);
        $dimension = $this->dimension($from, $to, $dimType);
        $content   = $this->content($from, $to);
        $cacheable = true;
        try {
            $behavior = $this->behavior($from, $to);
        } catch (\Throwable $e) {
            $cacheable = false;
            $this->logBehaviorDegraded($e);
            $behavior = self::emptyBehavior();
        }

        /** @var array{overview: array<string, mixed>, dimension: list<array<string, mixed>>, behavior: array<string, mixed>, content: array{hot: list<array<string, mixed>>, cold: list<array<string, mixed>>}} $result */
        $result = [
            'overview'  => $overview,
            'dimension' => $dimension,
            'behavior'  => $behavior,
            'content'   => $content,
        ];

        // 降级结果不进缓存，下一请求还能再读一次聚合表。
        if ($cacheable) {
            $this->cacheKey()->put($key, $result, $this->cacheTtl($to));
        }

        return $result;
    }

    /**
     * 缓存 key 的 `rest` 段：区间 + 维度 + 内容域版本号。
     *
     * 版本号用一次 `MGET` 取全（{@see CacheKey::versions()}），不随域数
     * 叠加往返。
     */
    private function cacheRest(string $from, string $to, string $dimType): string
    {
        $versions = $this->cacheKey()->versions(self::CACHE_VERSION_DOMAINS);
        $tag      = implode('-', array_map(static fn (string $d): string => (string) ($versions[$d] ?? 1), self::CACHE_VERSION_DOMAINS));

        return sprintf('report:%s:%s:%s:%s', $from, $to, $dimType, $tag);
    }

    /**
     * 区间含今天（或覆盖未来）→ 60 秒；纯历史 → 600 秒。
     */
    private function cacheTtl(string $to): int
    {
        return $to >= date('Y-m-d') ? self::CACHE_TTL_TODAY : self::CACHE_TTL_HISTORY;
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(string $from, string $to): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = self::q('stat_day')->where('bucket_date', '>=', $from)->where('bucket_date', '<=', $to)->order('bucket_date', 'asc')->select()->toArray();

        $out = ['total_pv'    => 0, 'total_uv' => 0, 'total_session_cnt' => 0, 'total_order_amount' => 0.0, 'avg_bounce_rate' => 0.0, 'avg_session_duration_sec' => 0,
            'trend_days'      => [], 'trend_pv' => [], 'trend_uv' => [], 'trend_order_amount' => [],
            'trend_pv_member' => [], 'trend_pv_visitor' => [], 'trend_pv_empty' => [],
            'trend_uv_member' => [], 'trend_uv_visitor' => [], 'trend_uv_empty' => [], 'trend_identity_counted' => []];
        $bounceCount = 0;
        $durationSum = 0;

        // ：identity 专用桶只有在日聚合写入后才存在。旧日聚合没有
        // 这三个桶，必须返回 null（未统计），不能把「没有行」当成 0。
        /** @var array<int, array{bucket_date: string, dim_key: string, pv_count: int|string, uv_count: int|string}> $identityRows */
        $identityRows = self::q('stat_day_dim')
            ->fieldRaw('bucket_date, dim_key, pv_count, uv_count')
            ->where('dim_type', StatReportRollup::DIM_IDENTITY)
            ->whereIn('dim_key', [StatReportRollup::IDENTITY_MEMBER, StatReportRollup::IDENTITY_VISITOR, StatReportRollup::IDENTITY_EMPTY])
            ->where('bucket_date', '>=', $from)->where('bucket_date', '<=', $to)
            ->select()->toArray();
        $identityByDate = [];
        foreach ($identityRows as $identityRow) {
            $identityByDate[(string) $identityRow['bucket_date']][(string) $identityRow['dim_key']] = [
                'pv_count' => (int) $identityRow['pv_count'],
                'uv_count' => (int) $identityRow['uv_count'],
            ];
        }

        foreach ($rows as $row) {
            $sessions                    = (int) $row['session_count'];
            $out['trend_days'][]         = (string) $row['bucket_date'];
            $out['trend_pv'][]           = (int) $row['pv_count'];
            $out['trend_uv'][]           = (int) $row['uv_count'];
            $out['trend_order_amount'][] = (float) $row['order_paid_amount'];
            $date                        = (string) $row['bucket_date'];
            $identity                    = $identityByDate[$date] ?? [];
            // 三个桶必须同时存在才算已统计；空值 UV 不是人数，计数为 0，但报表显示「无法识别」。
            $identityCounted = isset(
                $identity[StatReportRollup::IDENTITY_MEMBER],
                $identity[StatReportRollup::IDENTITY_VISITOR],
                $identity[StatReportRollup::IDENTITY_EMPTY],
            );
            if ($identityCounted) {
                $out['trend_pv_member'][]  = $identity[StatReportRollup::IDENTITY_MEMBER]['pv_count'];
                $out['trend_pv_visitor'][] = $identity[StatReportRollup::IDENTITY_VISITOR]['pv_count'];
                $out['trend_pv_empty'][]   = $identity[StatReportRollup::IDENTITY_EMPTY]['pv_count'];
                $out['trend_uv_member'][]  = $identity[StatReportRollup::IDENTITY_MEMBER]['uv_count'];
                $out['trend_uv_visitor'][] = $identity[StatReportRollup::IDENTITY_VISITOR]['uv_count'];
                $out['trend_uv_empty'][]   = null;
            } else {
                $out['trend_pv_member'][]  = null;
                $out['trend_pv_visitor'][] = null;
                $out['trend_pv_empty'][]   = null;
                $out['trend_uv_member'][]  = null;
                $out['trend_uv_visitor'][] = null;
                $out['trend_uv_empty'][]   = null;
            }
            $out['trend_identity_counted'][] = $identityCounted;
            $out['total_pv']           += (int) $row['pv_count'];
            $out['total_uv']           += (int) $row['uv_count'];
            $out['total_session_cnt']  += $sessions;
            $out['total_order_amount'] += (float) $row['order_paid_amount'];
            $bounceCount               += (int) $row['bounce_session_count'];
            $durationSum               += (int) $row['avg_session_duration_sec'];
        }
        if ($rows !== []) {
            $out['avg_bounce_rate'] = $out['total_session_cnt'] > 0
                ? round($bounceCount * 100 / $out['total_session_cnt'], 2)
                : 0.0;
            $out['avg_session_duration_sec'] = (int) round($durationSum / count($rows));
        }
        $out['total_order_amount'] = round($out['total_order_amount'], 2);

        return $out;
    }

    /**
     * v10：区间内按 `dim_key` 汇总，PV 降序取前 10（同值按键升序，v10 未定义同值次序）。v10 维度表的订单金额恒写 0，形状保留。
     *
     * @return list<array<string, mixed>>
     */
    private function dimension(string $from, string $to, string $dimType): array
    {
        /** @var array<int, array{dim_key: string, pv: int|string, uv: int|string, sessions: int|string}> $rows */
        $rows = self::q('stat_day_dim')
            ->fieldRaw('dim_key, SUM(pv_count) AS pv, SUM(uv_count) AS uv, SUM(session_count) AS sessions')
            ->where('dim_type', $dimType)->where('bucket_date', '>=', $from)->where('bucket_date', '<=', $to)
            ->group('dim_key')->order('pv', 'desc')->order('dim_key', 'asc')->limit(10)->select()->toArray();

        $typeNames = [];
        if ($dimType === StatReportRollup::DIM_CATEGORY) {
            $ids = array_map(static fn (array $r): int => (int) substr($r['dim_key'], 5), $rows);
            /** @var array<int|string, string> $typeNames */
            $typeNames = $ids === [] ? [] : self::q('type')->whereIn('id', $ids)->column('name', 'id');
        }

        return array_values(array_map(static function (array $row) use ($dimType, $typeNames): array {
            $key  = (string) $row['dim_key'];
            $name = match ($dimType) {
                'region'                       => IpRegionService::PROVINCES[$key] ?? $key,
                StatReportRollup::DIM_CATEGORY => (string) ($typeNames[(int) substr($key, 5)] ?? $key),
                default                        => $key,
            };

            return ['key' => $key, 'name' => $name, 'pv' => (int) $row['pv'], 'uv' => (int) $row['uv'], 'session_cnt' => (int) $row['sessions'], 'order_paid_amount' => 0.0];
        }, $rows));
    }

    /**
     * 热门路径、流转读日聚合；停留与跳出率读 `stat_day` 的会话合计。都不再碰明细表。
     *
     * @return array<string, mixed>
     */
    private function behavior(string $from, string $to): array
    {
        $pathFrom = $this->pathBucketFrom($from, $to);

        /** @var array<int, array{route: string, pv: int|string, stay_sum: int|string|null}> $paths */
        $paths = self::q('stat_path_day')->fieldRaw('route, SUM(pv_count) AS pv, SUM(stay_ms_sum) AS stay_sum')
            ->where('bucket_date', '>=', $pathFrom)->where('bucket_date', '<=', $to)
            ->group('route')->order('pv', 'desc')->order('route', 'asc')->limit(15)->select()->toArray();

        /** @var array<int, array{prev_path: string, route: string, flow_cnt: int|string}> $flows */
        $flows = self::q('stat_flow_day')->fieldRaw('prev_path, route, SUM(flow_cnt) AS flow_cnt')
            ->where('bucket_date', '>=', $pathFrom)->where('bucket_date', '<=', $to)
            ->group('prev_path, route')->order('flow_cnt', 'desc')->order('prev_path', 'asc')->order('route', 'asc')->limit(15)->select()->toArray();

        /** @var array{cnt: int|string|null, duration: int|string|null, bounce: int|string|null}|null $session */
        $session = self::q('stat_day')->fieldRaw('SUM(session_count) AS cnt, SUM(session_duration_sec_sum) AS duration, SUM(session_is_bounce_count) AS bounce')
            ->where('bucket_date', '>=', $from)->where('bucket_date', '<=', $to)->find();
        $count    = is_array($session) ? (int) ($session['cnt'] ?? 0) : 0;
        $duration = is_array($session) ? (int) ($session['duration'] ?? 0) : 0;
        $bounce   = is_array($session) ? (int) ($session['bounce'] ?? 0) : 0;

        return [
            'top_paths' => array_map(static function (array $row): array {
                $pv = (int) $row['pv'];

                return ['path' => (string) $row['route'], 'pv' => $pv, 'avg_stay_ms' => $pv > 0 ? (int) ((int) $row['stay_sum'] / $pv) : 0];
            }, $paths),
            'top_flows'    => array_map(static fn (array $r): array => ['from' => (string) $r['prev_path'], 'to' => (string) $r['route'], 'flow_cnt' => (int) $r['flow_cnt']], $flows),
            'avg_stay_sec' => $count > 0 ? round($duration / $count, 2) : 0,
            'bounce_rate'  => $count > 0 ? round($bounce * 100 / $count, 2) : 0,
        ];
    }

    /**
     * 与改前 `created_at >= max(from, 区间末端往前 31 天)` 对齐的日桶下界。
     * 下界时刻不是 0 点时，那一天只会被旧查询扫到最后 1 秒，日桶整日纳入会多出将近一天，故从下一天起算。
     */
    private function pathBucketFrom(string $from, string $to): string
    {
        $start      = (int) strtotime($from . ' 00:00:00');
        $endExcl    = (int) strtotime($to . ' +1 day');
        $scanFromTs = max($start, $endExcl - 1 - self::BEHAVIOR_WINDOW);
        if (date('H:i:s', $scanFromTs) !== '00:00:00') {
            $scanFromTs += 86400;
        }

        return date('Y-m-d', $scanFromTs);
    }

    /**
     * @return array{top_paths: list<empty>, top_flows: list<empty>, avg_stay_sec: int, bounce_rate: int}
     */
    private static function emptyBehavior(): array
    {
        return ['top_paths' => [], 'top_flows' => [], 'avg_stay_sec' => 0, 'bounce_rate' => 0];
    }

    private function logBehaviorDegraded(\Throwable $e): void
    {
        Log::warning(sprintf(
            '运营报表行为块读取失败，已降级为空：trace_id=%s %s %s',
            (string) (request()->traceId ?? ''),
            $e::class,
            $e->getMessage(),
        ));
    }

    /**
     * v10：热门 15（PV 降序）、冷门 10（PV 升序，`exposure=1`）后接零曝光 10（区间内没有任何按日效果行的已上架内容，最新优先）。
     *
     * @return array{hot: list<array<string, mixed>>, cold: list<array<string, mixed>>}
     */
    private function content(string $from, string $to): array
    {
        $base = fn (): Query => self::q('stat_content_day')
            ->fieldRaw('mid, content_id, SUM(view_pv) AS view_pv, SUM(view_uv) AS view_uv, SUM(order_cnt) AS order_cnt, SUM(order_amount) AS order_amount')
            ->where('bucket_date', '>=', $from)->where('bucket_date', '<=', $to)->group('mid, content_id');

        /** @var array<int, array<string, mixed>> $hotRows */
        $hotRows = $base()->order('view_pv', 'desc')->order('mid', 'asc')->order('content_id', 'asc')->limit(15)->select()->toArray();
        /** @var array<int, array<string, mixed>> $coldRows */
        $coldRows = $base()->order('view_pv', 'asc')->order('mid', 'asc')->order('content_id', 'asc')->limit(10)->select()->toArray();

        $cold = array_map(static fn (array $i): array => $i + ['exposure' => 1], $this->items($coldRows));

        return ['hot' => $this->items($hotRows), 'cold' => [...$cold, ...$this->zeroExposure($from, $to, 10)]];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function items(array $rows): array
    {
        $names = [];
        foreach (self::CONTENT + self::NAME_ONLY as $mid => [$table]) {
            $ids = [];
            foreach ($rows as $row) {
                if ((int) $row['mid'] === $mid) {
                    $ids[] = (int) $row['content_id'];
                }
            }
            if ($ids !== []) {
                /** @var array<int|string, string> $map */
                $map         = self::q($table)->whereIn('id', $ids)->column('name', 'id');
                $names[$mid] = $map;
            }
        }

        $items = [];
        foreach ($rows as $row) {
            $mid     = (int) $row['mid'];
            $id      = (int) $row['content_id'];
            $orders  = (int) $row['order_cnt'];
            $items[] = [
                'content_key'     => ((self::CONTENT + self::NAME_ONLY)[$mid][1] ?? 'other') . '-' . $id,
                'content_name'    => (string) ($names[$mid][$id] ?? ''),
                'view_pv'         => (int) $row['view_pv'],
                'view_uv'         => (int) $row['view_uv'],
                'order_cnt'       => $orders,
                'order_amount'    => (float) $row['order_amount'],
                'conversion_rate' => round($orders * 100 / max(1, (int) $row['view_uv']), 2),
            ];
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function zeroExposure(string $from, string $to, int $limit): array
    {
        $candidates = [];
        foreach (self::CONTENT as $mid => [$table, $prefix]) {
            $contentDay = Db::name('stat_content_day')->getTable();
            /** @var array<int, array{id: int|string, name: string, created_at: string|null}> $list */
            $list = self::q($table)->alias('c')->field('c.id, c.name, c.created_at')
                ->where('c.status', 1)
                ->whereNotExists(static function (Query $q) use ($contentDay, $mid, $from, $to): void {
                    $q->table($contentDay)->alias('d')->where('d.mid', $mid)->where('d.bucket_date', '>=', $from)->where('d.bucket_date', '<=', $to)
                        ->whereColumn('d.content_id', '=', 'c.id');
                })
                ->order('c.created_at', 'desc')->order('c.id', 'desc')->limit($limit)->select()->toArray();
            foreach ($list as $row) {
                $candidates[] = ['key' => $prefix . '-' . (int) $row['id'], 'name' => (string) $row['name'], 'time' => (string) ($row['created_at'] ?? '')];
            }
        }
        usort($candidates, static fn (array $a, array $b): int => strcmp($b['time'], $a['time']));

        return array_map(static fn (array $c): array => ['content_key' => $c['key'], 'content_name' => $c['name'], 'view_pv' => 0, 'view_uv' => 0,
            'order_cnt'                                                => 0, 'order_amount' => 0.0, 'conversion_rate' => 0.0, 'exposure' => 0], array_slice($candidates, 0, $limit));
    }

    /**
     * 拒绝式范围上限，同 {@see AnalyticsQueryService} 的其它端点。
     *
     * @throws ApiException validation_failed
     */
    private static function assertRange(string $from, string $to): void
    {
        $fromTs = strtotime($from . ' 00:00:00');
        $toTs   = strtotime($to . ' 00:00:00');
        if ($fromTs === false || $toTs === false || $toTs < $fromTs || (int) round(($toTs - $fromTs) / 86400) + 1 > self::MAX_RANGE_DAYS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    private static function q(string $table): Query
    {
        /** @var Query $query */
        $query = Db::name($table);

        return $query;
    }
}
