<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\cache\RawRedis;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\TypeVisibilityService;
use RedisException;
use think\facade\Cache;
use think\facade\Db;

/**
 * 追剧日历：按周快照读 API；`buildWeek()` / ensureSnapshot 共用 materializeWeek（自动∪钉−排除）。
 */
final class WatchCalendarService
{
    private const SNAPSHOT_TABLE = 'plugin_kanjutheme_watch_calendar_snapshot';

    private const ITEM_TABLE = 'plugin_kanjutheme_watch_calendar_item';

    /**
     * type_id → content_kind 的本轮记忆。vodKind() 对非根分类要查 pid，排期时对片池逐行调用：
     * 不缓存时 2000 部的池子物化一周要 80 多万条查询、80 余秒（审核实测）。每次 materializeWeek 开头清空。
     *
     * @var array<int, string>
     */
    private array $kindCache = [];

    private const LOCK_KEY = 'kanju:watch_calendar_build';

    private const PREVIEW_LIMIT = 8;

    /** 同片两次出现的最小日差（含冻结日约束） */
    private const MIN_GAP_DAYS = 4;

    /** 可重排日：剧(series+anime) / 电影 / 综艺 各列最少条数 */
    private const COL_MIN = 3;

    /**
     * @return array<string, mixed>
     */
    public function summary(string $week): array
    {
        $weekStart = $this->resolveWeekStart($week);
        $snapshot  = $this->ensureSnapshot($weekStart);
        $snapId    = (int) $snapshot['id'];
        $counts    = $this->dayKindCounts($snapId);

        return [
            'object'             => 'aimovie.watch_calendar.summary',
            'week_start_date'    => $weekStart,
            'snapshot'           => $this->formatSnapshot($snapshot),
            'history_start_date' => $this->historyStartDate(),
            'prediction_only'    => false,
            'schedule_mode'      => 'weekday_only',
            // total = 各频道列 total 相加（含热播）；kinds 仍为全量 kind 分布
            'days' => $this->formatSummaryDays($weekStart, $counts, $snapId),
        ];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    public function calendar(array $query): array
    {
        $weekStart  = $this->resolveWeekStart((string) ($query['week'] ?? 'current'));
        $kind       = $this->normalizeKind((string) ($query['kind'] ?? 'all'));
        $sort       = ($query['sort'] ?? 'heat') === 'year' ? 'year' : 'heat';
        $limit      = max(1, min(50, (int) ($query['limit'] ?? self::PREVIEW_LIMIT)));
        $cursor     = trim((string) ($query['cursor'] ?? ''));
        $dayFilter  = trim((string) ($query['date'] ?? ''));
        $channelKey = trim((string) ($query['channel'] ?? ''));

        $snapshot = $this->ensureSnapshot($weekStart);
        $snapId   = (int) $snapshot['id'];

        $kindKeys      = $kind === 'all' ? ['series', 'anime', 'movie', 'variety'] : [$kind];
        $resolved      = app(KanjuThemeConfig::class)->resolveCalChannels();
        $channelOffset = 0;
        $channelCols   = $resolved;
        if ($channelKey !== '') {
            $channelCols = array_values(array_filter(
                $resolved,
                static fn (array $col): bool => (string) ($col['key'] ?? '') === $channelKey,
            ));
            if ($cursor !== '') {
                $decoded = json_decode(base64_decode($cursor, true) ?: '', true);
                if (is_array($decoded) && isset($decoded['o'])) {
                    $channelOffset = max(0, min(10000, (int) $decoded['o']));
                }
            }
        }
        $daysOut = [];
        for ($i = 0; $i < 7; $i++) {
            $date = self::shiftDate($weekStart, $i);
            if ($dayFilter !== '' && $dayFilter !== $date) {
                continue;
            }
            $groups = [];
            foreach ($kindKeys as $kindKey) {
                $pageCursor       = $kind === 'all' ? '' : $cursor;
                $page             = $this->pageItems($snapId, $date, $kindKey, $sort, $limit, $pageCursor);
                $groups[$kindKey] = [
                    'total'    => $page['total'],
                    'preview'  => $page['items'],
                    'more_url' => $page['next_cursor'] !== null
                        ? '/api/plugins/kanjutheme/watch-calendar?' . http_build_query([
                            'week'   => $weekStart,
                            'kind'   => $kindKey,
                            'sort'   => $sort,
                            'limit'  => $limit,
                            'cursor' => $page['next_cursor'],
                            'date'   => $date,
                        ]) : null,
                ];
            }
            $dayItems = $this->listDayItems($snapId, $date, $sort);
            $channels = WatchCalendarChannels::build(
                $channelCols,
                $dayItems,
                $limit,
                $channelKey !== '' ? $channelOffset : 0,
            );
            // 全日频道定义算四列 total 之和（含热播）；channel 单列分页时仍用全量 resolved
            $dayTotal  = WatchCalendarChannels::contentDayTotal($resolved, $dayItems);
            $daysOut[] = [
                'date'          => $date,
                'weekday'       => self::isoWeekday($date),
                'weekday_label' => $this->weekdayLabel(self::isoWeekday($date)),
                'total'         => $dayTotal,
                'groups'        => $groups,
                'channels'      => $channels,
            ];
        }

        return [
            'object'             => 'aimovie.watch_calendar',
            'snapshot'           => $this->formatSnapshot($snapshot),
            'history_start_date' => $this->historyStartDate(),
            'prediction_only'    => false,
            'schedule_mode'      => 'weekday_only',
            'filters'            => [
                'view'    => (string) ($query['view'] ?? 'weekly'),
                'week'    => $weekStart,
                'kind'    => $kind,
                'sort'    => $sort,
                'channel' => $channelKey !== '' ? $channelKey : null,
            ],
            'days'        => $daysOut,
            'next_cursor' => null,
        ];
    }

    /**
     * `skipped=true`：kanjutheme 插件未启用（含未安装、插件表不存在），不构建。定时任务对所有站点登记，
     * 没装这个插件的站点每天跑到这里也必须正常结束，不能因为表不存在报错。
     *
     * @return array{batches: int, rows: int, locked: bool, skipped: bool}
     */
    public function buildWeek(?string $weekStart = null): array
    {
        if ((int) Db::name('plugin')->where('slug', 'kanjutheme')->where('status', 2)->count() === 0) {
            return ['batches' => 0, 'rows' => 0, 'locked' => true, 'skipped' => true];
        }
        if (!$this->claimBuildLock()) {
            return ['batches' => 0, 'rows' => 0, 'locked' => false, 'skipped' => false];
        }

        try {
            if ($weekStart !== null && $weekStart !== '') {
                $ws   = $this->resolveWeekStart($weekStart);
                $rows = $this->materializeWeek($ws);

                return ['batches' => 1, 'rows' => $rows, 'locked' => true, 'skipped' => false];
            }
            // null：物化 today..today+13 覆盖的每个自然周（测试可传具体周一只跑一周）
            $today   = date('Y-m-d');
            $weekSet = [];
            for ($i = 0; $i <= 13; $i++) {
                $d                                    = self::shiftDate($today, $i);
                $weekSet[$this->resolveWeekStart($d)] = true;
            }
            $total = 0;
            foreach (array_keys($weekSet) as $ws) {
                $total += $this->materializeWeek($ws);
            }

            return ['batches' => count($weekSet), 'rows' => $total, 'locked' => true, 'skipped' => false];
        } finally {
            $this->releaseBuildLock();
        }
    }

    /**
     * 重建一周快照条目（唯一物化入口）：冻今天及以前；可重排 today+1..today+13；
     * 首次无 snapshot / today 无条目时 today 可排一次。钉置顶另抽满至 daily_target；
     * 同片日差 ≥ MIN_GAP_DAYS；列最少 series+anime / movie / variety 各 COL_MIN。
     * CLI / 定时 / ensureSnapshot 共用，禁止第二套逻辑。
     */
    private function materializeWeek(string $weekStart): int
    {
        $now       = date('Y-m-d H:i:s');
        $today     = date('Y-m-d');
        $weekEnd   = self::shiftDate($weekStart, 6);
        $windowEnd = self::shiftDate($today, 13);
        $rules     = app(KanjuThemeConfig::class)->watchCalendarRules();
        $kindMap   = $this->loadRootTypeIds();

        $this->kindCache = [];

        $existing = Db::name(self::SNAPSHOT_TABLE)->where('week_start_date', $weekStart)->find();
        $isNew    = $existing === null;

        if ($isNew) {
            $snapId = (int) Db::name(self::SNAPSHOT_TABLE)->insertGetId([
                'week_start_date' => $weekStart,
                'generated_at'    => $now,
                'item_count'      => 0,
            ]);
            $frozenRows = [];
        } else {
            $snapId     = (int) $existing['id'];
            $allItems   = Db::name(self::ITEM_TABLE)->where('snapshot_id', $snapId)->select()->toArray();
            $frozenRows = [];
            foreach ($allItems as $item) {
                $d = (string) $item['bucket_date'];
                if ($d <= $today && $d >= $weekStart && $d <= $weekEnd) {
                    $frozenRows[] = $item;
                }
            }
        }

        $todayHasFrozen = false;
        foreach ($frozenRows as $fr) {
            if ((string) $fr['bucket_date'] === $today) {
                $todayHasFrozen = true;
                break;
            }
        }
        // 首次：无快照或 today 无条目 → today 可排一次（写入后下次重建即冻）
        $rescheduleToday = $isNew || !$todayHasFrozen;

        /** @var array<string, list<array<string, mixed>>> $frozenByDate */
        $frozenByDate = [];
        foreach ($frozenRows as $fr) {
            $d = (string) $fr['bucket_date'];
            // 若 today 本轮要重排，不把空/旧 today 当冻结约束来源以外的保留行
            if ($d === $today && $rescheduleToday) {
                continue;
            }
            $frozenByDate[$d][] = $fr;
        }

        // 按日删除可重排 / 窗口外；保留冻结日（含已有 today）
        for ($i = 0; $i < 7; $i++) {
            $d      = self::shiftDate($weekStart, $i);
            $freeze = ($d < $today) || ($d === $today && !$rescheduleToday);
            if ($freeze) {
                continue;
            }
            if ($d > $windowEnd) {
                Db::name(self::ITEM_TABLE)->where(['snapshot_id' => $snapId, 'bucket_date' => $d])->delete();
                continue;
            }
            Db::name(self::ITEM_TABLE)->where(['snapshot_id' => $snapId, 'bucket_date' => $d])->delete();
        }

        $scheduled = $this->scheduleReschedulableDays(
            $weekStart,
            $weekEnd,
            $today,
            $windowEnd,
            $rescheduleToday,
            $rules,
            $frozenByDate,
            $kindMap,
        );

        $forecast = json_encode([
            'kind'       => 'scheduled',
            'label'      => '排期',
            'confidence' => 'high',
            'predicted'  => true,
        ], JSON_UNESCAPED_UNICODE);

        $inserted = 0;
        foreach ($scheduled as $entry) {
            $row   = $entry['row'];
            $label = $entry['label'] !== ''
                ? $entry['label']
                : ($entry['source'] === 'pin'
                    ? $this->episodeLabel((string) ($row['remarks'] ?? ''))
                    : '');
            Db::name(self::ITEM_TABLE)->insert([
                'snapshot_id'          => $snapId,
                'vod_id'               => (int) $row['id'],
                'bucket_date'          => $entry['bucket_date'],
                'content_kind'         => $this->vodKind((int) ($row['type_id'] ?? 0), $kindMap),
                'title'                => (string) ($row['name'] ?? ''),
                'poster_url'           => (string) ($row['pic'] ?? ''),
                'year'                 => (int) ($row['year'] ?? 0),
                'heat_score'           => (string) ((int) ($row['hits'] ?? 0)),
                'latest_episode_label' => $label,
                'forecast_json'        => $forecast,
                'source'               => $entry['source'],
                'created_at'           => $now,
            ]);
            ++$inserted;
        }

        $kept = 0;
        foreach ($frozenByDate as $rows) {
            $kept += count($rows);
        }
        $total = $kept + $inserted;
        Db::name(self::SNAPSHOT_TABLE)->where('id', $snapId)->update([
            'generated_at' => $now,
            'item_count'   => $total,
        ]);

        return $total;
    }

    /**
     * 热度池：status=1、未回收、源分类∩、排除类型/片；hits DESC, id ASC。
     *
     * @param array{
     *     auto_enabled: bool,
     *     source_type_ids: list<int>,
     *     exclude_type_ids: list<int>,
     *     max_per_day: int,
     *     daily_target: int,
     *     pins: list<array{bucket_date: string, vod_id: int, label: string}>,
     *     exclude_vod_ids: list<int>
     * } $rules
     *
     * @return list<array<string, mixed>>
     */
    private function loadSchedulePool(array $rules): array
    {
        // ：禁用分类（含父分类禁用的子分类）下的影片不出现（同 #1700）。
        $q = app(TypeVisibilityService::class)->excludeDisabled(Db::name('vod')
            ->where('status', 1)
            ->whereNull('recycled_at'))
            ->field('id,name,pic,type_id,year,hits,remarks,updated_at');

        if ($rules['source_type_ids'] !== []) {
            $q->whereIn('type_id', $rules['source_type_ids']);
        }
        if ($rules['exclude_type_ids'] !== []) {
            $q->whereNotIn('type_id', $rules['exclude_type_ids']);
        }
        if ($rules['exclude_vod_ids'] !== []) {
            $q->whereNotIn('id', $rules['exclude_vod_ids']);
        }
        // 审核补：日历是前台公开区块，与 #1345 公开列表同口径排除午夜分类（根+递归子孙）。
        // 片池改成全站按热度后，不排除的话午夜片会靠热度天天进首页。钉是运营显式指定，不在此过滤。
        $midnight = app(KanjuThemeConfig::class)->publicExcludedTypeIds();
        if ($midnight !== []) {
            $q->whereNotIn('type_id', $midnight);
        }

        return array_values($q->order('hits', 'desc')->order('id', 'asc')->limit(5000)->select()->toArray());
    }

    /**
     * 为本周可重排日生成条目（不含已冻结保留行）。
     *
     * @param array{
     *     auto_enabled: bool,
     *     source_type_ids: list<int>,
     *     exclude_type_ids: list<int>,
     *     max_per_day: int,
     *     daily_target: int,
     *     pins: list<array{bucket_date: string, vod_id: int, label: string}>,
     *     exclude_vod_ids: list<int>
     * } $rules
     * @param array<string, list<array<string, mixed>>> $frozenByDate
     * @param array{series: int, anime: int, movie: int, variety: int} $kindMap
     *
     * @return list<array{bucket_date: string, source: string, row: array<string, mixed>, label: string}>
     */
    private function scheduleReschedulableDays(
        string $weekStart,
        string $weekEnd,
        string $today,
        string $windowEnd,
        bool $rescheduleToday,
        array $rules,
        array $frozenByDate,
        array $kindMap,
    ): array {
        $excludeVod = $rules['exclude_vod_ids'] !== []
            ? array_fill_keys($rules['exclude_vod_ids'], true)
            : [];

        /** @var array<string, array<int, array{bucket_date: string, vod_id: int, label: string}>> $pinsByDate */
        $pinsByDate = [];
        foreach ($rules['pins'] as $pin) {
            $d = $pin['bucket_date'];
            if ($d < $weekStart || $d > $weekEnd) {
                continue;
            }
            if (isset($excludeVod[$pin['vod_id']])) {
                continue;
            }
            // 同日同片后者胜
            $pinsByDate[$d][$pin['vod_id']] = $pin;
        }

        /** @var array<int, list<int>> $placedDays vod_id → 已占用的日序号（self::dayNum） */
        $placedDays = [];
        /** @var array<int, int> $placedCount */
        $placedCount = [];
        foreach ($frozenByDate as $d => $rows) {
            foreach ($rows as $fr) {
                $vid = (int) ($fr['vod_id'] ?? 0);
                if ($vid <= 0) {
                    continue;
                }
                $placedDays[$vid][] = self::dayNum((string) $d);
                $placedCount[$vid]  = ($placedCount[$vid] ?? 0) + 1;
            }
        }
        // 审核补：间隔约束跨自然周——相邻周首尾 MIN_GAP_DAYS-1 天（其它快照）里的条目也算占用，
        // 否则周日与下周一可排同一部（每周各自物化、互相看不见）。
        $neighborRows = Db::name(self::ITEM_TABLE)
            ->where(function ($q) use ($weekStart, $weekEnd): void {
                $q->whereBetween('bucket_date', [self::shiftDate($weekStart, 1 - self::MIN_GAP_DAYS), self::shiftDate($weekStart, -1)])
                    ->whereOr('bucket_date', 'between', [self::shiftDate($weekEnd, 1), self::shiftDate($weekEnd, self::MIN_GAP_DAYS - 1)]);
            })
            ->field('vod_id,bucket_date')
            ->select()
            ->toArray();
        foreach ($neighborRows as $nr) {
            $vid = (int) ($nr['vod_id'] ?? 0);
            if ($vid > 0) {
                $placedDays[$vid][] = self::dayNum((string) $nr['bucket_date']);
            }
        }

        $pool = $rules['auto_enabled'] ? $this->loadSchedulePool($rules) : [];
        /** @var array<int, array<string, mixed>> $poolById */
        $poolById = [];
        foreach ($pool as $row) {
            $poolById[(int) $row['id']] = $row;
        }

        // 钉可能不在池内，按需加载
        $needLoad = [];
        foreach ($pinsByDate as $dayPins) {
            foreach ($dayPins as $vodId => $_pin) {
                if (!isset($poolById[$vodId])) {
                    $needLoad[$vodId] = true;
                }
            }
        }
        if ($needLoad !== []) {
            $rows = app(TypeVisibilityService::class)->excludeDisabled(Db::name('vod')
                ->whereIn('id', array_keys($needLoad))
                ->where('status', 1)
                ->whereNull('recycled_at'))
                ->field('id,name,pic,type_id,year,hits,remarks,updated_at')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                $poolById[(int) $row['id']] = $row;
            }
        }

        $out    = [];
        $target = max(0, (int) $rules['daily_target']);

        for ($i = 0; $i < 7; $i++) {
            $d      = self::shiftDate($weekStart, $i);
            $freeze = ($d < $today) || ($d === $today && !$rescheduleToday);
            if ($freeze) {
                continue;
            }
            if ($d > $windowEnd || $d < $weekStart || $d > $weekEnd) {
                continue;
            }

            /** @var array<int, true> $daySet */
            $daySet   = [];
            $dayKind  = ['series' => 0, 'anime' => 0, 'movie' => 0, 'variety' => 0];
            $dayCount = 0;

            // 1) 钉置顶
            foreach ($pinsByDate[$d] ?? [] as $vodId => $pin) {
                $row = $poolById[$vodId] ?? null;
                if ($row === null) {
                    continue;
                }
                $out[] = [
                    'bucket_date' => $d,
                    'source'      => 'pin',
                    'row'         => $row,
                    'label'       => $pin['label'],
                ];
                $daySet[$vodId] = true;
                $kind           = $this->vodKind((int) ($row['type_id'] ?? 0), $kindMap);
                if (isset($dayKind[$kind])) {
                    $dayKind[$kind]++;
                }
                $dayCount++;
                $placedDays[$vodId][] = self::dayNum($d);
                $placedCount[$vodId]  = ($placedCount[$vodId] ?? 0) + 1;
            }

            // 2) auto=false：只写钉
            if (!$rules['auto_enabled']) {
                continue;
            }

            // 3–5) 列缺口 → 热度补足至 daily_target（钉已计入）
            $fillKinds = [
                ['series', 'anime'],
                ['movie'],
                ['variety'],
            ];
            foreach ($fillKinds as $kindGroup) {
                while ($this->kindGroupCount($dayKind, $kindGroup) < self::COL_MIN && $dayCount < $target) {
                    $picked = $this->pickFromPool($pool, $kindGroup, $d, $daySet, $placedDays, $placedCount, $kindMap);
                    if ($picked === null) {
                        break;
                    }
                    $vid   = (int) $picked['id'];
                    $out[] = [
                        'bucket_date' => $d,
                        'source'      => 'auto',
                        'row'         => $picked,
                        'label'       => '',
                    ];
                    $daySet[$vid] = true;
                    $kind         = $this->vodKind((int) ($picked['type_id'] ?? 0), $kindMap);
                    if (isset($dayKind[$kind])) {
                        $dayKind[$kind]++;
                    }
                    $dayCount++;
                    $placedDays[$vid][] = self::dayNum($d);
                    $placedCount[$vid]  = ($placedCount[$vid] ?? 0) + 1;
                }
            }

            // 热度补足：在列间轮转取最高热，避免单日耗尽某一 kind 导致次日凑不齐列最少
            $rotate = [['series', 'anime'], ['movie'], ['variety']];
            $rotIdx = 0;
            while ($dayCount < $target) {
                $picked = null;
                for ($try = 0; $try < count($rotate); $try++) {
                    $group  = $rotate[($rotIdx + $try) % count($rotate)];
                    $picked = $this->pickFromPool($pool, $group, $d, $daySet, $placedDays, $placedCount, $kindMap);
                    if ($picked !== null) {
                        $rotIdx = ($rotIdx + $try + 1) % count($rotate);
                        break;
                    }
                }
                if ($picked === null) {
                    $picked = $this->pickFromPool($pool, null, $d, $daySet, $placedDays, $placedCount, $kindMap);
                }
                if ($picked === null) {
                    break;
                }
                $vid   = (int) $picked['id'];
                $out[] = [
                    'bucket_date' => $d,
                    'source'      => 'auto',
                    'row'         => $picked,
                    'label'       => '',
                ];
                $daySet[$vid] = true;
                $kind         = $this->vodKind((int) ($picked['type_id'] ?? 0), $kindMap);
                if (isset($dayKind[$kind])) {
                    $dayKind[$kind]++;
                }
                $dayCount++;
                $placedDays[$vid][] = self::dayNum($d);
                $placedCount[$vid]  = ($placedCount[$vid] ?? 0) + 1;
            }
        }

        return $out;
    }

    /**
     * @param array{series: int, anime: int, movie: int, variety: int} $dayKind
     * @param list<string> $kindGroup
     */
    private function kindGroupCount(array $dayKind, array $kindGroup): int
    {
        $n = 0;
        foreach ($kindGroup as $k) {
            $n += (int) ($dayKind[$k] ?? 0);
        }

        return $n;
    }

    /**
     * 从池中取未在当日、与已占用各日日差 ≥ MIN_GAP_DAYS、kind 匹配的片；
     * placedCount 升序打散头部热片，同次数按池序（hits DESC, id ASC）。
     *
     * @param list<array<string, mixed>> $pool
     * @param list<string>|null $kindGroup null=不限 kind
     * @param array<int, true> $daySet
     * @param array<int, list<int>> $placedDays
     * @param array<int, int> $placedCount
     * @param array{series: int, anime: int, movie: int, variety: int} $kindMap
     *
     * @return array<string, mixed>|null
     */
    private function pickFromPool(
        array $pool,
        ?array $kindGroup,
        string $day,
        array $daySet,
        array $placedDays,
        array $placedCount,
        array $kindMap,
    ): ?array {
        $dayNum = self::dayNum($day);
        $best   = null;
        $bestPc = null;
        foreach ($pool as $row) {
            $vid = (int) ($row['id'] ?? 0);
            if ($vid <= 0 || isset($daySet[$vid])) {
                continue;
            }
            foreach ($placedDays[$vid] ?? [] as $used) {
                if (abs($dayNum - $used) < self::MIN_GAP_DAYS) {
                    continue 2;
                }
            }
            if ($kindGroup !== null) {
                $kind = $this->vodKind((int) ($row['type_id'] ?? 0), $kindMap);
                if (!in_array($kind, $kindGroup, true)) {
                    continue;
                }
            }
            // 池已按 hits DESC, id ASC 排好：只在 placedCount 严格更小时替换，同次数保留池序靠前者。
            // （原先拼字符串键把 hits 截到 999999，百万级热度的片全部打平、退化成按 id 排。）
            $pc = $placedCount[$vid] ?? 0;
            if ($bestPc === null || $pc < $bestPc) {
                $best   = $row;
                $bestPc = $pc;
                if ($pc === 0) {
                    break;
                }
            }
        }

        return $best;
    }

    /**
     * 有快照则只读返回；仅当前周且无快照时走 materializeWeek（含 today 首次可排）。
     *
     * @return array<string, mixed>
     */
    private function ensureSnapshot(string $weekStart): array
    {
        $row = Db::name(self::SNAPSHOT_TABLE)->where('week_start_date', $weekStart)->find();
        if ($row !== null) {
            return $row;
        }
        if ($weekStart === $this->resolveWeekStart('current')) {
            $this->materializeWeek($weekStart);
            $row = Db::name(self::SNAPSHOT_TABLE)->where('week_start_date', $weekStart)->find();
        }
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, next_cursor: ?string}
     */
    private function pageItems(int $snapId, string $date, string $kind, string $sort, int $limit, string $cursor): array
    {
        $total = (int) $this->itemScopeQuery($snapId, $date, $kind)->count();
        $q     = $this->itemScopeQuery($snapId, $date, $kind);
        if ($sort === 'year') {
            $q->order('year', 'desc')->order('heat_score', 'desc')->order('id', 'desc');
        } else {
            $q->order('heat_score', 'desc')->order('id', 'desc');
        }
        // 排序键是 heat_score/year 而非 id，游标只能记偏移量（按 id 截断会漏条或重复）
        $offset = 0;
        if ($cursor !== '') {
            $decoded = json_decode(base64_decode($cursor, true) ?: '', true);
            if (is_array($decoded) && isset($decoded['o'])) {
                $offset = max(0, min(10000, (int) $decoded['o']));
            }
        }
        $rows    = $q->limit($offset, $limit + 1)->select()->toArray();
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        $rows  = $this->attachTypeIds($rows);
        $items = array_values(array_map(fn (array $r): array => $this->formatItem($r), $rows));
        $next  = $hasMore ? base64_encode((string) json_encode(['o' => $offset + $limit], JSON_THROW_ON_ERROR)) : null;

        return ['items' => $items, 'total' => $total, 'next_cursor' => $next];
    }

    private function itemScopeQuery(int $snapId, string $date, string $kind): \think\db\Query
    {
        /** @var \think\db\Query $q */
        $q = Db::name(self::ITEM_TABLE)->where('snapshot_id', $snapId)->where('bucket_date', $date);
        if ($kind !== 'all') {
            $q->where('content_kind', $kind);
        }

        return $q;
    }

    /**
     * @return array<string, int>
     */
    private function dayKindCounts(int $snapId): array
    {
        /** @var \think\db\Query $query */
        $query = Db::name(self::ITEM_TABLE);
        $rows  = $query
            ->where('snapshot_id', $snapId)
            ->field('bucket_date, content_kind, COUNT(*) AS cnt')
            ->group('bucket_date, content_kind')
            ->select()
            ->toArray();
        $out = [];
        foreach ($rows as $row) {
            $key       = (string) $row['bucket_date'] . ':' . (string) $row['content_kind'];
            $out[$key] = (int) $row['cnt'];
        }

        return $out;
    }

    /**
     * @param array<string, int> $counts
     *
     * @return list<array<string, mixed>>
     */
    private function formatSummaryDays(string $weekStart, array $counts, int $snapId): array
    {
        $resolved = app(KanjuThemeConfig::class)->resolveCalChannels();
        $days     = [];
        for ($i = 0; $i < 7; $i++) {
            $date  = self::shiftDate($weekStart, $i);
            $kinds = ['series', 'anime', 'movie', 'variety'];
            $group = [];
            foreach ($kinds as $k) {
                $group[$k] = $counts[$date . ':' . $k] ?? 0;
            }
            $dayItems = $this->listDayItems($snapId, $date, 'heat');
            $days[]   = [
                'date'          => $date,
                'weekday'       => self::isoWeekday($date),
                'weekday_label' => $this->weekdayLabel(self::isoWeekday($date)),
                'total'         => WatchCalendarChannels::contentDayTotal($resolved, $dayItems),
                'kinds'         => $group,
            ];
        }

        return $days;
    }

    /**
     * @param array<string, mixed> $snapshot
     *
     * @return array<string, mixed>
     */
    private function formatSnapshot(array $snapshot): array
    {
        return [
            'id'              => 'watch-calendar-snapshot:' . (int) $snapshot['id'],
            'week_start_date' => (string) $snapshot['week_start_date'],
            'generated_at'    => (string) $snapshot['generated_at'],
            'item_count'      => (int) $snapshot['item_count'],
        ];
    }

    /**
     * 当日全部条目（上限 500），批量补 type_id 后 format。
     *
     * @return list<array<string, mixed>>
     */
    private function listDayItems(int $snapId, string $date, string $sort): array
    {
        $q = $this->itemScopeQuery($snapId, $date, 'all');
        if ($sort === 'year') {
            $q->order('year', 'desc')->order('heat_score', 'desc')->order('id', 'desc');
        } else {
            $q->order('heat_score', 'desc')->order('id', 'desc');
        }
        $rows = $q->limit(500)->select()->toArray();
        $rows = $this->attachTypeIds($rows);

        return array_values(array_map(fn (array $r): array => $this->formatItem($r), $rows));
    }

    /**
     * 读路径批量 join vod.type_id（不改物化 schema）；缺失为 0。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function attachTypeIds(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $vodIds = [];
        foreach ($rows as $row) {
            $id = (int) ($row['vod_id'] ?? 0);
            if ($id > 0) {
                $vodIds[$id] = true;
            }
        }
        $map = [];
        if ($vodIds !== []) {
            /** @var list<array{id: int|string, type_id: int|string|null}> $vodRows */
            $vodRows = Db::name('vod')->whereIn('id', array_keys($vodIds))->field('id,type_id')->select()->toArray();
            foreach ($vodRows as $vr) {
                $map[(int) $vr['id']] = (int) ($vr['type_id'] ?? 0);
            }
        }
        foreach ($rows as &$row) {
            $vid            = (int) ($row['vod_id'] ?? 0);
            $row['type_id'] = $map[$vid] ?? 0;
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatItem(array $row): array
    {
        $forecast = null;
        if (!empty($row['forecast_json'])) {
            $decoded = json_decode((string) $row['forecast_json'], true);
            if (is_array($decoded)) {
                $forecast = $decoded;
            }
        }

        $out = [
            'id'                   => (string) $row['vod_id'],
            'vod_id'               => (int) $row['vod_id'],
            'type_id'              => (int) ($row['type_id'] ?? 0),
            'title'                => (string) $row['title'],
            'content_kind'         => (string) $row['content_kind'],
            'year'                 => (int) $row['year'],
            'heat_score'           => (float) $row['heat_score'],
            'poster_url'           => (string) $row['poster_url'],
            'latest_episode_label' => (string) $row['latest_episode_label'],
            'forecast'             => $forecast,
        ];
        if (array_key_exists('source', $row) && $row['source'] !== null && (string) $row['source'] !== '') {
            $out['source'] = (string) $row['source'];
        }

        return $out;
    }

    private function resolveWeekStart(string $week): string
    {
        if ($week === 'current' || $week === '') {
            $today = date('Y-m-d');

            return self::shiftDate($today, 1 - self::isoWeekday($today));
        }
        // 不存在的日期（如 2026-13-45）strtotime 返回 false，会被 date() 当成 1970-01-01 静默放行
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $week);
        if ($parsed === false || $parsed->format('Y-m-d') !== $week) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return self::shiftDate($week, 1 - self::isoWeekday($week));
    }

    /** 自然日序号（UTC 零点 / 86400），用于日差比较，避免在热循环里构造 DateTime。 */
    private static function dayNum(string $ymd): int
    {
        return intdiv((int) strtotime($ymd . ' 00:00:00 UTC'), 86400);
    }

    private static function shiftDate(string $ymd, int $days): string
    {
        return (new \DateTimeImmutable($ymd))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }

    private static function isoWeekday(string $ymd): int
    {
        return (int) (new \DateTimeImmutable($ymd))->format('N');
    }

    private function normalizeKind(string $kind): string
    {
        $kind = strtolower(trim($kind));
        if (!in_array($kind, ['all', 'series', 'anime', 'movie', 'variety'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $kind;
    }

    private function historyStartDate(): string
    {
        $row = Db::name(self::SNAPSHOT_TABLE)->order('week_start_date', 'asc')->find();

        return $row !== null ? (string) $row['week_start_date'] : $this->resolveWeekStart('current');
    }

    private function weekdayLabel(int $n): string
    {
        return ['', '周一', '周二', '周三', '周四', '周五', '周六', '周日'][$n] ?? '';
    }

    private function episodeLabel(string $remarks): string
    {
        $remarks = trim($remarks);
        if ($remarks === '' || $remarks === '正片') {
            return '';
        }

        return $remarks;
    }

    /**
     * @return array{series: int, anime: int, movie: int, variety: int}
     */
    private function loadRootTypeIds(): array
    {
        $rows = Db::name('type')->where('mid', 1)->where('status', 1)->where('pid', 0)->field('id,name')->select()->toArray();
        $map  = ['series' => 0, 'anime' => 0, 'movie' => 0, 'variety' => 0];
        foreach ($rows as $row) {
            $name = (string) ($row['name'] ?? '');
            $id   = (int) ($row['id'] ?? 0);
            // 现网根类名常见「电视剧/电影/综艺/动漫」，本库与部分站为「连续剧/电影片/综艺片/动漫片」
            if (in_array($name, ['电视剧', '连续剧'], true)) {
                $map['series'] = $id;
            } elseif (in_array($name, ['电影', '电影片'], true)) {
                $map['movie'] = $id;
            } elseif (in_array($name, ['综艺', '综艺片'], true)) {
                $map['variety'] = $id;
            } elseif (in_array($name, ['动漫', '动漫片'], true)) {
                $map['anime'] = $id;
            }
        }

        return $map;
    }

    /**
     * @param array{series: int, anime: int, movie: int, variety: int} $map
     */
    private function vodKind(int $typeId, array $map): string
    {
        if (isset($this->kindCache[$typeId])) {
            return $this->kindCache[$typeId];
        }

        return $this->kindCache[$typeId] = $this->resolveVodKind($typeId, $map);
    }

    /**
     * @param array{series: int, anime: int, movie: int, variety: int} $map
     */
    private function resolveVodKind(int $typeId, array $map): string
    {
        if ($typeId <= 0) {
            return 'series';
        }
        if ($typeId === $map['movie']) {
            return 'movie';
        }
        if ($typeId === $map['variety']) {
            return 'variety';
        }
        if ($typeId === $map['anime']) {
            return 'anime';
        }
        // 子分类：向上找根 — 简化：非 movie/variety/anime 归 series
        $pid = (int) (Db::name('type')->where('id', $typeId)->value('pid') ?? 0);
        if ($pid > 0) {
            return $this->vodKind($pid, $map);
        }

        return 'series';
    }

    private function claimBuildLock(): bool
    {
        $store = Cache::store('redis');
        $key   = $store->getCacheKey(self::LOCK_KEY);
        try {
            $claimed = RawRedis::run($store, static function (\Redis $redis) use ($key) {
                return $redis->set($key, '1', ['nx', 'ex' => 300]);
            });
        } catch (RedisException) {
            return true;
        }

        return $claimed !== false;
    }

    private function releaseBuildLock(): void
    {
        try {
            Cache::store('redis')->delete(self::LOCK_KEY);
        } catch (RedisException) {
        }
    }
}
