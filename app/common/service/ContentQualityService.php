<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\search\MeiliMid;
use InvalidArgumentException;
use think\facade\Db;

/**
 * 内容质量分（阶段 16「AI 与数据分析」计划任务包 16E； 起总分照 v10）。
 *
 * **总分（`total_score`）是 v10 口径**：行为、互动、完整度、时效四项（`score_behavior`/`score_interact`/
 * `score_complete`/`score_fresh`，打分见 {@see ContentQualityScorer}）按 `analytics.quality_weights` 加权，两位小数；
 * 行为数据取 `stat_content_day` 近 {@see self::BEHAVIOR_WINDOW_DAYS} 天（同 v10 `Timming::content_quality()`）。
 * 下面的六个分项是 v11 原有的诊断项，照算照存，**不再参与总分**。
 *
 * 六个可解释规则分项——字段完整度、简介长度、封面有无、资源数量
 * （vod=播放源数/art=分页数/manga=章节数）、重复率（同模块同名条数，
 * 复用 `VodService`/`ArtService`/`MangaService::list()` 既有的 `$repeat`
 * 查重口径：`name` 用 `=` 比较、`recycled_at IS NULL`——站内已有这套约定，
 * 见三者 `list()` 内 `whereRaw("name IN (SELECT name FROM ... GROUP BY
 * name HAVING COUNT(*) > 1)")`。三张主表的排序规则均为
 * `utf8mb4_0900_ai_ci`（大小写/重音不敏感），因此 `name = ?` 在 MySQL
 * 层面本就按大小写不敏感比较（"Foo" 与 "foo" 判定相同），这是数据库
 * 排序规则决定的既有行为，不是本类新引入的归一化逻辑）、审核历史（本仓库
 * vod/art/manga 均未落地独立的审核流水表，唯一持久信号是内容行自身的
 * `status`，`scoreAudit()` 按 status 映射，是在现有 schema 下可用的
 * 代理指标，不是"审核日志"的完整重现——见类文档尾部「已知限制」）——
 * 权重来自 config scope `content_quality`（`ConfigService::SCOPES`），
 * 分数与各分项一并返回，只给总分无法指导站长该改哪一项。
 *
 * `mid` 复用全站既有约定（`MeiliMid`：1=vod 2=art 12=manga），本类只
 * 覆盖内容三态，不含 topic/actor/role/website。
 *
 * **只由 `php think quality:rebuild` 写入 `content_quality_score`**
 * （`rebuildBatch()`），`GET /admin/content-quality*` 只读该表，不做
 * 即席重算——与阶段 16「聚合一律预计算」同一思路，保证读路径恒定快且
 * 不会被一次误点拖垮。`computeBreakdown()` 是纯读当前内容行 + 当前
 * 权重配置的计算函数，同样输入两次调用结果必然相同（可复现，`total_score`
 * 随权重变化而变化）。
 *
 * **AI 质量分独立**：`ai_score`/`ai_score_updated_at` 是 16C AI 基础
 * 设施接入前的预留字段，`setAiScore()` 只更新这两列，不触碰任何
 * `score_*`/`total_score`，也不参与 `computeBreakdown()` 的计算——
 * 混合成一个数既不可解释也不可复现（计划取舍）。本包不实现任何
 * AI 调用，`setAiScore()` 目前没有任何调用方，只保证列可读可写。
 *
 * **已知限制**（如实记录，供审核/后续任务包参考）：
 * - 审核历史分项只看当前 `status`，站点如果"先驳回、改好后再审核通过"，
 *   本分项看不到这段历史，直接按最终 status 打满分——因为没有独立的
 *   审核流水表可读，这是当前 schema 下唯一可复现的信号。
 * - 内容被回收/物理删除后，`content_quality_score` 里对应行不会被
 *   自动清理，`quality:rebuild` 也不会重新覆盖它（`computeBreakdown()`
 *   对已回收内容返回 null，`rebuildBatch()` 遇到 null 直接跳过，不删除
 *   已有分数行）——旧分数行会变成陈旧数据，只读端点仍能读到。本包不做
 *   自动清理，属于有意不做（见交付报告"范围外"一节）。
 */
final class ContentQualityService
{
    public const SCOPE_ALL = 'all';

    /** @var array<int, string> mid => 主表名 */
    private const TABLE_BY_MID = [
        MeiliMid::VOD   => 'vod',
        MeiliMid::ART   => 'art',
        MeiliMid::MANGA => 'manga',
    ];

    /** @var array<string, int> CLI --scope 值 => mid */
    private const SCOPE_TO_MID = [
        'vod'   => MeiliMid::VOD,
        'art'   => MeiliMid::ART,
        'manga' => MeiliMid::MANGA,
    ];

    /**
     * 字段完整度分项检查的字段清单（非空判断；`year` 额外要求 > 0）。
     * 有意排除 `pic`/`blurb`——两者各自单独成分项（`score_cover`/
     * `score_blurb`），放进完整度会重复计分。
     *
     * @var array<int, array<int, string>>
     */
    private const COMPLETENESS_FIELDS = [
        MeiliMid::VOD   => ['en', 'sub', 'area', 'lang', 'year', 'author'],
        MeiliMid::ART   => ['en', 'sub', 'author', 'source_name'],
        MeiliMid::MANGA => ['en', 'sub', 'author', 'source_name'],
    ];

    private const SCORE_MIN = 0;
    private const SCORE_MAX = 100;

    /** v10 `Timming::content_quality()` 的 `days` 默认 30：行为聚合取 `[今天-30 天, 今天]` 的 `stat_content_day`。 */
    public const BEHAVIOR_WINDOW_DAYS = 30;

    /** v10 `ContentQuality::SIDE_LIST_LIMIT`。 */
    public const SIDE_LIST_LIMIT = 10;

    public function __construct(private readonly ConfigService $configService)
    {
    }

    public static function isKnownMid(int $mid): bool
    {
        return array_key_exists($mid, self::TABLE_BY_MID);
    }

    public static function isKnownScope(string $scope): bool
    {
        return $scope === self::SCOPE_ALL || array_key_exists($scope, self::SCOPE_TO_MID);
    }

    /**
     * `quality:rebuild --scope=` 的枚举校验 + 展开。Service 层独立校验
     * （不依赖调用方已经校验过——`StaticBuildService::build()` 同一口径），
     * 非法值抛 `InvalidArgumentException`（CLI 层需同时 catch 这个与
     * `RuntimeException`）。
     *
     * @return array<int, int> 该 scope 对应的 mid 列表，升序
     */
    public static function midsForScope(string $scope): array
    {
        if (!self::isKnownScope($scope)) {
            throw new InvalidArgumentException("--scope 必须是 vod、art、manga、all 之一，收到: {$scope}");
        }

        if ($scope === self::SCOPE_ALL) {
            $mids = array_values(self::SCOPE_TO_MID);
            sort($mids);

            return $mids;
        }

        return [self::SCOPE_TO_MID[$scope]];
    }

    public static function tableFor(int $mid): string
    {
        return self::TABLE_BY_MID[$mid] ?? throw new InvalidArgumentException("未知 mid: {$mid}");
    }

    /**
     * 游标分页取某个 mid 下当前可打分的内容 id（仅未回收行，按 id 升序），
     * 供 `quality:rebuild` 分批入队，避免一次性把全表 id 都拉进内存。
     *
     * @return array<int, int>
     */
    public function idsAfter(int $mid, int $afterId, int $limit): array
    {
        $table = self::tableFor($mid);

        /** @var array<int, int> $ids */
        $ids = Db::name($table)
            ->where('id', '>', $afterId)
            ->whereNull('recycled_at')
            ->order('id', 'asc')
            ->limit($limit)
            ->column('id');

        return array_map('intval', $ids);
    }

    /**
     * 纯计算：读当前内容行 + 当前 `content_quality` 权重配置，算出六个
     * 分项与总分。不写库。内容不存在或已在回收站返回 `null`（`detail()`/
     * `rebuildBatch()` 均按"当前不可打分"处理，`rebuildBatch()` 直接跳过
     * 该 id，不清空已有分数行）。
     *
     * 返回的 `total_score` = 六分项按权重加权平均后四舍五入；权重之和为 0
     * （站长把六项权重全部改成 0）时恒为 0，避免除零——各分项分数本身
     * 仍照常计算并返回。
     *
     * @return array{mid:int,rid:int,total_score:int,score_completeness:int,score_blurb:int,score_cover:int,score_resource:int,score_duplicate:int,score_audit:int}|null
     */
    public function computeBreakdown(int $mid, int $rid): ?array
    {
        $table = self::tableFor($mid);

        /** @var array<string, mixed>|null $row */
        $row = Db::name($table)->where('id', $rid)->find();
        if ($row === null || $row['recycled_at'] !== null) {
            return null;
        }

        /** @var array<string, mixed> $cfg */
        $cfg = $this->configService->get('content_quality');

        $dims = [
            'score_completeness' => self::scoreCompleteness($mid, $row),
            'score_blurb'        => self::scoreBlurb((string) ($row['blurb'] ?? ''), (int) $cfg['blurb_target_length']),
            'score_cover'        => trim((string) ($row['pic'] ?? '')) !== '' ? self::SCORE_MAX : self::SCORE_MIN,
            'score_resource'     => self::scoreResource($mid, $rid, $row, (int) $cfg['resource_target_count']),
            'score_duplicate'    => self::scoreDuplicate($table, $rid, (string) ($row['name'] ?? ''), (int) $cfg['duplicate_penalty']),
            'score_audit'        => self::scoreAudit($mid, (int) ($row['status'] ?? 0)),
        ];

        $weights = [
            'score_completeness' => (int) $cfg['weight_completeness'],
            'score_blurb'        => (int) $cfg['weight_blurb'],
            'score_cover'        => (int) $cfg['weight_cover'],
            'score_resource'     => (int) $cfg['weight_resource'],
            'score_duplicate'    => (int) $cfg['weight_duplicate'],
            'score_audit'        => (int) $cfg['weight_audit'],
        ];

        $weightSum = array_sum($weights);
        $total     = 0;
        if ($weightSum > 0) {
            $weighted = 0;
            foreach ($dims as $key => $score) {
                $weighted += $score * $weights[$key];
            }
            $total = (int) round($weighted / $weightSum);
        }

        return array_merge(['mid' => $mid, 'rid' => $rid, 'total_score' => $total], $dims);
    }

    /**
     * 批量重算并 upsert 进 `content_quality_score`（`INSERT ... ON
     * DUPLICATE KEY UPDATE`，同 `UserRecordService::recordProgress()`
     * 既有写法），供 `RebuildJob` 消费。跳过的行（内容不存在/已回收）
     * 不计入返回值、也不删除该 id 已有的旧分数行——"未生效即跳过"，同
     * 8B 幂等范式。
     *
     * @param array<int, int> $rids
     *
     * @return int 实际写入/更新的行数
     */
    public function rebuildBatch(int $mid, array $rids, ?int $nowTs = null): int
    {
        $nowTs    = $nowTs ?? time();
        $now      = date('Y-m-d H:i:s', $nowTs);
        $affected = 0;
        $v10      = $this->v10Scores($mid, array_values(array_map('intval', $rids)), $nowTs);

        foreach ($rids as $rid) {
            $breakdown = $this->computeBreakdown($mid, (int) $rid);
            if ($breakdown === null || !isset($v10[(int) $rid])) {
                continue;
            }
            $score = $v10[(int) $rid];

            $row = [
                'mid'                => $breakdown['mid'],
                'rid'                => $breakdown['rid'],
                'score_behavior'     => round($score['score_behavior'], 2),
                'score_interact'     => round($score['score_interact'], 2),
                'score_complete'     => round($score['score_complete'], 2),
                'score_fresh'        => round($score['score_fresh'], 2),
                'is_cold_start'      => $score['is_cold_start'],
                'score_completeness' => $breakdown['score_completeness'],
                'score_blurb'        => $breakdown['score_blurb'],
                'score_cover'        => $breakdown['score_cover'],
                'score_resource'     => $breakdown['score_resource'],
                'score_duplicate'    => $breakdown['score_duplicate'],
                'score_audit'        => $breakdown['score_audit'],
                'total_score'        => round($score['score_total'], 2),
                'computed_at'        => $now,
                'created_at'         => $now,
                'updated_at'         => $now,
            ];

            /** @var \think\db\Query $query */
            $query = Db::name('content_quality_score');
            $query->duplicate([
                'score_behavior', 'score_interact', 'score_complete', 'score_fresh', 'is_cold_start',
                'score_completeness', 'score_blurb', 'score_cover', 'score_resource',
                'score_duplicate', 'score_audit', 'total_score', 'computed_at', 'updated_at',
            ])->insert($row);

            $affected++;
        }

        return $affected;
    }

    /**
     * v10 口径的四项分与总分，一批内容各一次查询（不 N+1）：
     * - 内容字段：`score`/`up`/`down`/`created_at`（= v10 `*_time_add`，迁移即如此映射）/`blurb`/`pic`/`content`；
     * - 标签：`content_tag` 有行即非空（v10 `*_tag` 文本列）；主演（仅影片）：`vod_person` 有 role=1 行即非空（v10 `vod_actor`）；
     * - 行为：`stat_content_day` 近 30 天按内容汇总，`avg_stay_ms` 取各日平均、其余求和（v10 `Timming.php:281-289`）；
     * - 举报：v10 批量调用方不传 `comment_report`，这里同样不传，不扣分。
     *
     * @param list<int> $rids
     *
     * @return array<int, array{score_total: float, score_behavior: float, score_interact: float, score_complete: float, score_fresh: float, is_cold_start: int}>
     */
    private function v10Scores(int $mid, array $rids, int $nowTs): array
    {
        if ($rids === []) {
            return [];
        }
        $table = self::tableFor($mid);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name($table)->whereIn('id', $rids)->whereNull('recycled_at')
            ->field(['id', 'score', 'up', 'down', 'created_at', 'blurb', 'pic', 'content'])->select()->toArray();
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);

        /** @var \think\db\Query $tagQuery */
        $tagQuery = Db::name('content_tag');
        /** @var array<int, int|string> $tagged */
        $tagged = $tagQuery->where('mid', $mid)->whereIn('rid', $ids)->group('rid')->column('rid');
        $tagged = array_flip(array_map('intval', $tagged));
        $actors = [];
        if ($mid === MeiliMid::VOD) {
            /** @var \think\db\Query $actorQuery */
            $actorQuery = Db::name('vod_person');
            /** @var array<int, int|string> $withActor */
            $withActor = $actorQuery->where('role', 1)->whereIn('vod_id', $ids)->group('vod_id')->column('vod_id');
            $actors    = array_flip(array_map('intval', $withActor));
        }

        /** @var \think\db\Query $aggQuery */
        $aggQuery = Db::name('stat_content_day');
        /** @var array<int, array<string, mixed>> $aggRows */
        $aggRows = $aggQuery->fieldRaw('content_id, SUM(view_pv) AS view_pv, SUM(view_uv) AS view_uv, AVG(avg_stay_ms) AS avg_stay_ms, SUM(bounce_cnt) AS bounce_cnt, '
                . 'SUM(collect_add) AS collect_add, SUM(want_add) AS want_add, SUM(order_cnt) AS order_cnt')
            ->where('mid', $mid)->whereIn('content_id', $ids)
            ->whereBetween('bucket_date', [date('Y-m-d', $nowTs - self::BEHAVIOR_WINDOW_DAYS * 86400), date('Y-m-d', $nowTs)])
            ->group('content_id')->select()->toArray();
        $aggs = [];
        foreach ($aggRows as $agg) {
            $aggs[(int) $agg['content_id']] = $agg;
        }

        /** @var array<string, mixed> $analytics */
        $analytics = $this->configService->get('analytics');
        $weights   = is_array($analytics['quality_weights'] ?? null) ? $analytics['quality_weights'] : ContentQualityScorer::defaultWeights();
        $halflife  = is_numeric($analytics['quality_fresh_halflife_days'] ?? null) ? (float) $analytics['quality_fresh_halflife_days'] : ContentQualityScorer::DEFAULT_HALFLIFE_DAYS;

        $out = [];
        foreach ($rows as $row) {
            $id      = (int) $row['id'];
            $content = [
                'blurb'    => (string) ($row['blurb'] ?? ''),
                'tag'      => isset($tagged[$id]) ? '1' : '',
                'pic'      => (string) ($row['pic'] ?? ''),
                'content'  => (string) ($row['content'] ?? ''),
                'actor'    => isset($actors[$id]) ? '1' : '',
                'score'    => (float) ($row['score'] ?? 0),
                'up'       => (int) ($row['up'] ?? 0),
                'down'     => (int) ($row['down'] ?? 0),
                'time_add' => $row['created_at'] === null ? 0 : (int) strtotime((string) $row['created_at']),
            ];
            $out[$id] = ContentQualityScorer::scoreRow($content, $aggs[$id] ?? null, $mid === MeiliMid::VOD, $weights, $halflife, $nowTs);
        }

        return $out;
    }

    /**
     * `GET /admin/content-quality`：只读 `content_quality_score`（不做
     * 即席重算），可按 `mid` 筛选，按 `total_score` 排序。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listRanking(?int $mid, string $sort, int $page, int $perPage, int|float|null $minScore = null, int|float|null $maxScore = null, bool $excludeColdStart = false): array
    {
        $query = Db::name('content_quality_score');
        if ($mid !== null) {
            $query->where('mid', $mid);
        }
        // ：v10 两个建议侧栏排除冷启动（`ContentQuality::index` `:57-60`），列表主体不排除。
        if ($excludeColdStart) {
            $query->where('is_cold_start', 0);
        }
        // ：照 v10 `ContentQuality::index` 的 `score_total` 闭区间，只作用于列表；`distribution()` 不受影响。
        if ($minScore !== null) {
            $query->where('total_score', '>=', $minScore);
        }
        if ($maxScore !== null) {
            $query->where('total_score', '<=', $maxScore);
        }

        $total = (clone $query)->count();

        $direction = $sort === 'asc' ? 'asc' : 'desc';
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->order('total_score', $direction)->order('mid', 'asc')->order('rid', 'asc')
            ->page($page, $perPage)->select()->toArray();

        return ['items' => self::attachNames($rows), 'total' => $total];
    }

    /**
     * 筛选范围内（不受分页影响）按 20 分一档的总分分布直方图。
     *
     * @return array{"0-19": int, "20-39": int, "40-59": int, "60-79": int, "80-100": int}
     */
    public function distribution(?int $mid): array
    {
        $query = Db::name('content_quality_score');
        if ($mid !== null) {
            $query->where('mid', $mid);
        }

        // Db::name() 的声明返回类型是 think\db\BaseQuery（无 fieldRaw()），实际运行时
        // 是 think\db\Query；同 ArtService::list()/TagService::recount() 的处理，
        // 用 @var 显式标注给 PHPStan，不改变运行时行为。
        // ：不能用 find()——think-orm 的 find() 在没有 where/order 时直接返回空、不发查询
        // （`BaseQuery::find()`），不按 mid 筛选（后台默认视图）时分布恒为全 0。
        /** @var \think\db\Query $query */
        /** @var array<string, mixed>|null $row */
        $row = $query->fieldRaw(
            // ：总分是两位小数，按 [0,20)…[80,100] 分档（整数时与原先 0-19…80-100 等价）。
            'SUM(CASE WHEN total_score < 20 THEN 1 ELSE 0 END) AS b0,'
            . 'SUM(CASE WHEN total_score >= 20 AND total_score < 40 THEN 1 ELSE 0 END) AS b1,'
            . 'SUM(CASE WHEN total_score >= 40 AND total_score < 60 THEN 1 ELSE 0 END) AS b2,'
            . 'SUM(CASE WHEN total_score >= 60 AND total_score < 80 THEN 1 ELSE 0 END) AS b3,'
            . 'SUM(CASE WHEN total_score >= 80 THEN 1 ELSE 0 END) AS b4',
        )->select()->toArray()[0] ?? null;

        return [
            '0-19'   => (int) ($row['b0'] ?? 0),
            '20-39'  => (int) ($row['b1'] ?? 0),
            '40-59'  => (int) ($row['b2'] ?? 0),
            '60-79'  => (int) ($row['b3'] ?? 0),
            '80-100' => (int) ($row['b4'] ?? 0),
        ];
    }

    /**
     * `GET /admin/content-quality/{mid}/{rid}`：单条明细。`mid` 未知
     * 422，尚未被 `quality:rebuild` 计算过（无该行）404。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed|not_found
     */
    public function detail(int $mid, int $rid): array
    {
        if (!self::isKnownMid($mid)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        /** @var array<string, mixed>|null $row */
        $row = Db::name('content_quality_score')->where('mid', $mid)->where('rid', $rid)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $named = self::attachNames([$row]);

        return $named[0];
    }

    /**
     * 「标为推荐」（v10 `ContentQuality::markRecommend()`，）：只确认该内容有质量分行，**不写任何数据**——
     * v10 的产品规则是推荐位只能由人工在内容编辑页确认。
     *
     * @return array{mid: int, rid: int}
     *
     * @throws ApiException validation_failed（mid 未知）|not_found（无质量分行）
     */
    public function markRecommend(int $mid, int $rid): array
    {
        if (!self::isKnownMid($mid)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (Db::name('content_quality_score')->where('mid', $mid)->where('rid', $rid)->count() === 0) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return ['mid' => $mid, 'rid' => $rid];
    }

    /**
     * AI 质量分独立写入（16C 接入前预留，目前没有任何调用方）：只更新
     * `ai_score`/`ai_score_updated_at` 两列，不触碰 `score_*`/
     * `total_score`，与规则分完全独立——`$score` 为 `null` 时清空。
     *
     * @throws ApiException not_found（该 (mid, rid) 尚未有规则分行）
     */
    public function setAiScore(int $mid, int $rid, ?int $score): void
    {
        if ($score !== null) {
            $score = max(self::SCORE_MIN, min(self::SCORE_MAX, $score));
        }

        $affected = Db::name('content_quality_score')
            ->where('mid', $mid)->where('rid', $rid)
            ->update([
                'ai_score'            => $score,
                'ai_score_updated_at' => date('Y-m-d H:i:s'),
                'updated_at'          => date('Y-m-d H:i:s'),
            ]);

        if ($affected === 0) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function scoreCompleteness(int $mid, array $row): int
    {
        $fields = self::COMPLETENESS_FIELDS[$mid] ?? [];
        if ($fields === []) {
            return 0;
        }

        $filled = 0;
        foreach ($fields as $field) {
            $value = $row[$field] ?? null;
            if ($field === 'year') {
                if ((int) $value > 0) {
                    $filled++;
                }

                continue;
            }

            if (trim((string) $value) !== '') {
                $filled++;
            }
        }

        return (int) round($filled / count($fields) * 100);
    }

    private static function scoreBlurb(string $blurb, int $target): int
    {
        $len = mb_strlen(trim($blurb));
        if ($len <= 0) {
            return self::SCORE_MIN;
        }

        if ($target <= 0) {
            $target = 1;
        }

        return min(self::SCORE_MAX, (int) round($len / $target * 100));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function scoreResource(int $mid, int $rid, array $row, int $target): int
    {
        $count = match ($mid) {
            MeiliMid::VOD   => (int) Db::name('vod_play_source')->where('vod_id', $rid)->count(),
            MeiliMid::MANGA => (int) Db::name('manga_chapter')->where('manga_id', $rid)->count(),
            MeiliMid::ART   => self::artPageCount((string) ($row['content'] ?? '')),
            default         => 0,
        };

        if ($target <= 0) {
            $target = 1;
        }

        return min(self::SCORE_MAX, (int) round($count / $target * 100));
    }

    /**
     * 文章分页数：`ArtService::list()` 既有的 `page_count` SQL 表达式的
     * PHP 等价物（按 `$$$` 分隔计数，`content` 为空/`null` 时 0 页）。
     */
    private static function artPageCount(string $content): int
    {
        if ($content === '') {
            return 0;
        }

        return substr_count($content, '$$$') + 1;
    }

    /**
     * 重复率：复用 `VodService`/`ArtService`/`MangaService::list()`
     * 既有 `$repeat` 查重口径——`name = ?`、`recycled_at IS NULL`；三张
     * 主表排序规则 `utf8mb4_0900_ai_ci` 下 `=` 比较本就大小写/重音不敏感
     * （"Foo"/"foo" 判定相同），不是本类额外做的归一化。空名不参与判定
     * （大量缺名内容会互相"匹配"，但那是完整度分项已经覆盖的问题，这里
     * 不重复处罚）。
     */
    private static function scoreDuplicate(string $table, int $rid, string $name, int $penalty): int
    {
        if ($name === '') {
            return self::SCORE_MAX;
        }

        $duplicates = (int) Db::name($table)
            ->where('id', '<>', $rid)
            ->where('name', $name)
            ->whereNull('recycled_at')
            ->count();

        return max(self::SCORE_MIN, self::SCORE_MAX - $duplicates * $penalty);
    }

    /**
     * 审核历史（已知限制，见类文档）：本仓库 vod/art/manga 均无独立的
     * 审核流水表，只能按内容行当前 `status` 映射——vod 五态
     * （0待审 1已审 2驳回 3草稿 4定时），art/manga 两态（0待审 1已审）。
     */
    private static function scoreAudit(int $mid, int $status): int
    {
        if ($mid === MeiliMid::VOD) {
            return match ($status) {
                1       => 100,
                4       => 90,
                0       => 50,
                3       => 40,
                2       => self::SCORE_MIN,
                default => 50,
            };
        }

        return match ($status) {
            1       => 100,
            0       => 50,
            default => 50,
        };
    }

    /**
     * 给分数行批量补 `name`（按 mid 分组一次 `IN()` 查询，不 N+1）。
     * 内容此后被物理删除等极端情况下取不到名称时留空串，不报错——只读
     * 展示字段，不应因为这种边界情况让整个列表 500。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private static function attachNames(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ridsByMid = [];
        foreach ($rows as $row) {
            $ridsByMid[(int) $row['mid']][] = (int) $row['rid'];
        }

        $namesByMidRid = [];
        foreach ($ridsByMid as $mid => $rids) {
            if (!self::isKnownMid($mid)) {
                continue;
            }

            $table = self::tableFor($mid);
            /** @var array<int, array{id:int,name:string}> $found */
            $found = Db::name($table)->whereIn('id', array_unique($rids))->field(['id', 'name'])->select()->toArray();
            foreach ($found as $item) {
                $namesByMidRid[$mid . ':' . $item['id']] = (string) $item['name'];
            }
        }

        return array_map(static function (array $row) use ($namesByMidRid): array {
            $mid = (int) $row['mid'];
            $rid = (int) $row['rid'];

            return [
                'mid'                 => $mid,
                'rid'                 => $rid,
                'name'                => $namesByMidRid[$mid . ':' . $rid] ?? '',
                'total_score'         => (float) $row['total_score'],
                'score_behavior'      => (float) $row['score_behavior'],
                'score_interact'      => (float) $row['score_interact'],
                'score_complete'      => (float) $row['score_complete'],
                'score_fresh'         => (float) $row['score_fresh'],
                'is_cold_start'       => (int) $row['is_cold_start'],
                'score_completeness'  => (int) $row['score_completeness'],
                'score_blurb'         => (int) $row['score_blurb'],
                'score_cover'         => (int) $row['score_cover'],
                'score_resource'      => (int) $row['score_resource'],
                'score_duplicate'     => (int) $row['score_duplicate'],
                'score_audit'         => (int) $row['score_audit'],
                'ai_score'            => $row['ai_score'] !== null ? (int) $row['ai_score'] : null,
                'ai_score_updated_at' => $row['ai_score_updated_at'],
                'computed_at'         => $row['computed_at'],
            ];
        }, $rows);
    }
}
