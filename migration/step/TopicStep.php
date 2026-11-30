<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\TagService;
use app\common\util\CacheKey;
use app\common\util\HtmlSanitizer;
use migration\ChunkConfigurable;
use migration\ProgressReporting;
use migration\Report;
use migration\ReportCode;
use migration\ReportsProgress;
use migration\Step;
use migration\support\ChunkedTargetGuard;
use migration\support\Convert;
use migration\support\ImageErrMarker;
use migration\support\Ledger;
use migration\support\PrecheckLookup;
use migration\support\RowHash;
use think\facade\Db;

/**
 * `mac_topic` → `topic` + `content_tag`/`content_relation`（阶段 4E 计划做法
 * 「topic」段）。公共口径与 `ActorStep` 一致：分块处理、`ChunkedTargetGuard`
 * 覆盖保护、账本按行哈希跳过未变化行。
 *
 * 与 `ArtStep::content_relation` 的关键差异：`topic_rel_vod`/`topic_rel_art`
 * 是**逗号分隔的目标 id 串**（不是名称串），`dst_id` 必须在目标
 * `vod`/`art` 表存在，不存在则**丢弃该条**（不让整行失败），存在则原样
 * 写入解析出的 id，`dst_name` 留空（有真实 id，不需要名称占位）；`sort`
 * 按串内顺序从 0 编号（与 art/manga 从 1 编号不同，此处照抄计划原文）。
 *
 * `topic_extend`：先按 `Convert::unserializeToJson()` 解码（失败写 `{}` 并
 * warn），成功则只保留 `TopicService::EXTEND_FIELDS` 核定的 8 个键
 * （`type`/`area`/`lang`/`year`/`star`/`director`/`state`/`version`），
 * 多余键丢弃并 warn，值统一转字符串（与 `TopicService` 读出时的假设一致）。
 */
final class TopicStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 500;
    private const MIN_CHUNK     = 1;
    private const MAX_CHUNK     = 2000;

    /** 内容模块 id（`content_tag`/`content_relation.src_mid` 共用同一套枚举）。 */
    public const MID = 3;

    /** `TopicService::EXTEND_FIELDS`（4B 核定的 8 个筛选键）。 */
    private const EXTEND_FIELDS = ['type', 'area', 'lang', 'year', 'star', 'director', 'state', 'version'];

    /** @var array<string, int> v11 topic 表字符串列宽。 */
    private const STRING_MAX_LENGTHS = [
        'name'      => 255, 'en' => 255, 'sub' => 255, 'letter' => 1, 'color' => 6, 'tpl' => 30,
        'mid_scope' => 255, 'pic' => 1024, 'pic_thumb' => 1024, 'pic_slide' => 1024,
        'seo_key'   => 255, 'seo_des' => 255, 'seo_title' => 255, 'blurb' => 255, 'remarks' => 100,
    ];

    /** v11 `topic` 表全部列（guard 阶段读回目标行时的裁剪列集合）。
     *
     * @var array<int, string>
     */
    private const TOPIC_COLUMNS = [
        'id', 'name', 'en', 'sub', 'status', 'sort', 'letter', 'color', 'tpl', 'mid_scope',
        'pic', 'pic_thumb', 'pic_slide', 'seo_key', 'seo_des', 'seo_title', 'blurb', 'remarks',
        'level', 'up', 'down', 'score', 'score_all', 'score_num',
        'hits', 'hits_day', 'hits_week', 'hits_month', 'content', 'extend',
        'hits_at', 'made_at', 'created_at', 'updated_at',
    ];

    private int $chunkSize = self::DEFAULT_CHUNK;

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly TagService $tagService = new TagService(),
        /** 分块失败注入点（仅供测试，同 `ArtStep` 类文档），生产路径永不传入。 */
        private readonly ?\Closure $chunkFailureInjector = null,
    ) {
    }

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(self::MIN_CHUNK, min(self::MAX_CHUNK, $chunkSize));
    }

    public function name(): string
    {
        return 'topic';
    }

    public function precheck(Report $report): void
    {
        $this->guard($report);

        // ：与 run() 同一个逐行转换（transformRow），只是不写库；上游步骤的产出取 PrecheckLookup（目标库此刻可能还是空的）。
        $vodIds   = array_keys(PrecheckLookup::ids('vod'));
        $artIds   = array_keys(PrecheckLookup::ids('art'));
        $counters = self::freshCounters();
        $cursor   = 0;
        while (($rows = $this->fetchSourceChunk($cursor)) !== []) {
            foreach ($rows as $row) {
                $this->transformRow($row, $vodIds, $artIds, $report, $counters);
            }
            $cursor = (int) $rows[array_key_last($rows)]['topic_id'];
        }
        $this->emitAggregatedReports($report, $counters);
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report)) {
            return;
        }

        $vodIds   = $this->loadIds('vod');
        $artIds   = $this->loadIds('art');
        $counters = self::freshCounters();

        $ledger     = new Ledger();
        $cursor     = 0;
        $chunkIndex = 0;

        while (true) {
            $rows = $this->fetchSourceChunk($cursor);
            if ($rows === []) {
                break;
            }
            $this->tickProgress(count($rows));
            ++$chunkIndex;

            $items = [];
            foreach ($rows as $row) {
                $item            = $this->transformRow($row, $vodIds, $artIds, $report, $counters);
                $item['tag_ids'] = $this->tagService->resolveIds($item['tag_names']);
                $items[]         = $item;
            }

            $ids          = array_map(static fn (array $item): string => (string) $item['attributes']['id'], $items);
            $ledgerHashes = $ledger->tableGetHashes($this->name(), $ids);

            $injector = $this->chunkFailureInjector;
            Db::transaction(function () use ($items, $chunkIndex, $ledger, $injector, $ledgerHashes): void {
                if ($injector !== null) {
                    $injector($chunkIndex);
                }

                $hashes = [];
                foreach ($items as $item) {
                    $id          = (string) $item['attributes']['id'];
                    $newHash     = RowHash::compute($item['attributes']);
                    $hashes[$id] = $newHash;

                    if (($ledgerHashes[$id] ?? null) === $newHash) {
                        continue;
                    }

                    $this->writeOne($item);
                }
                $ledger->tablePutRows($this->name(), $hashes);
            });

            $cursor = (int) $rows[array_key_last($rows)]['topic_id'];
        }

        $this->tagService->recount();
        $this->cacheKey->bumpDomain('topic');
        $this->cacheKey->bumpDomain('tag');

        $this->emitAggregatedReports($report, $counters);
    }

    // ---- 目标库覆盖保护（同 ArtStep::guard()，仅表名/步骤名不同）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $pageSize    = 2000;
        $sourceTable = 'mac_topic';

        $targetNonEmpty = Db::name('topic')->count() > 0;
        $ledgerEmpty    = $ledger->tableIsEmpty($this->name());

        if (!ChunkedTargetGuard::checkEmptyLedgerButNonEmptyTarget($report, $this->name(), $sourceTable, $targetNonEmpty, $ledgerEmpty)) {
            return false;
        }

        if ($ledgerEmpty) {
            return true;
        }

        $ok = true;

        $cursor = 0;
        while (true) {
            /** @var array<int, array<string, mixed>> $page */
            $page = Db::name('topic')->where('id', '>', $cursor)->order('id', 'asc')->limit($pageSize)->select()->toArray();
            if ($page === []) {
                break;
            }

            $ids  = array_map(static fn (array $r): int => (int) $r['id'], $page);
            $keys = array_map(static fn (int $id): string => (string) $id, $ids);

            $ledgerHashes = $ledger->tableGetHashes($this->name(), $keys);
            $sourceExists = $this->sourceExistsForIds($ids);

            $targetPage = array_map(static fn (array $r): array => [
                'key'        => (string) $r['id'],
                'id'         => (int) $r['id'],
                'attributes' => array_intersect_key($r, array_flip(self::TOPIC_COLUMNS)),
            ], $page);

            if (!ChunkedTargetGuard::checkTargetPage($report, $this->name(), $sourceTable, $targetPage, $ledgerHashes, $sourceExists)) {
                $ok = false;
            }

            $cursor = $ids[array_key_last($ids)];
        }

        $afterKey = '';
        while (true) {
            $page = $ledger->tablePageAfter($this->name(), $afterKey, $pageSize);
            if ($page === []) {
                break;
            }

            $keys = array_map(static fn (array $r): string => $r['rkey'], $page);
            $ids  = array_map('intval', $keys);

            $sourceExists = $this->sourceExistsForIds($ids);
            $targetExists = $this->targetExistsForIds($ids);

            $ledgerPage = array_map(static fn (array $r): array => ['key' => $r['rkey'], 'id' => (int) $r['rkey']], $page);

            if (!ChunkedTargetGuard::checkLedgerPage($report, $this->name(), $sourceTable, $ledgerPage, $sourceExists, $targetExists)) {
                $ok = false;
            }

            $afterKey = $keys[array_key_last($keys)];
        }

        return $ok;
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, bool>
     */
    private function sourceExistsForIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        /** @var array<int, int|string> $existing */
        $existing    = $query->name('topic')->whereIn('topic_id', $ids)->column('topic_id');
        $existingSet = array_flip(array_map('intval', $existing));

        $result = [];
        foreach ($ids as $id) {
            $result[(string) $id] = isset($existingSet[$id]);
        }

        return $result;
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, bool>
     */
    private function targetExistsForIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<int, int|string> $existing */
        $existing    = Db::name('topic')->whereIn('id', $ids)->column('id');
        $existingSet = array_flip(array_map('intval', $existing));

        $result = [];
        foreach ($ids as $id) {
            $result[(string) $id] = isset($existingSet[$id]);
        }

        return $result;
    }

    // ---- 源库分块读取 / 目标库辅助数据 ----

    /** @return array<int, array<string, mixed>> */
    private function fetchSourceChunk(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query->name('topic')->where('topic_id', '>', $afterId)->order('topic_id', 'asc')->limit($this->chunkSize)->select()->toArray();
    }

    /** @return array<int, int> */
    private function loadIds(string $table): array
    {
        /** @var array<int, int|string> $ids */
        $ids = Db::name($table)->column('id');

        return array_map('intval', $ids);
    }

    // ---- 单行转换（纯函数，不接触数据库）----

    /**
     * @param array<string, mixed> $row v10 mac_topic 一行
     * @param array<int, int>      $vodIds 目标 vod 表现有 id 集合
     * @param array<int, int>      $artIds 目标 art 表现有 id 集合
     * @param array<string, mixed> $counters
     *
     * @return array{
     *   attributes: array<string, mixed>,
     *   tag_names: array<int, string>,
     *   relations: array<int, array{dst_mid:int, dst_id:int, sort:int}>,
     * }
     */
    public function transformRow(array $row, array $vodIds, array $artIds, Report $report, array &$counters): array
    {
        $id = (int) $row['topic_id'];

        $attributes = [
            'id'         => $id,
            'status'     => (int) $row['topic_status'],
            'sort'       => (int) $row['topic_sort'],
            'level'      => (int) $row['topic_level'],
            'up'         => (int) $row['topic_up'],
            'down'       => (int) $row['topic_down'],
            'score'      => (string) $row['topic_score'],
            'score_all'  => (int) $row['topic_score_all'],
            'score_num'  => (int) $row['topic_score_num'],
            'hits'       => (int) $row['topic_hits'],
            'hits_day'   => (int) $row['topic_hits_day'],
            'hits_week'  => (int) $row['topic_hits_week'],
            'hits_month' => (int) $row['topic_hits_month'],
            'hits_at'    => Convert::unixToDatetime((int) $row['topic_time_hits']),
            'made_at'    => Convert::unixToDatetime((int) $row['topic_time_make']),
            'created_at' => Convert::unixToDatetime((int) $row['topic_time_add']),
            'updated_at' => Convert::unixToDatetime((int) $row['topic_time']),
        ];

        $sourceColumnOf = [
            'name'      => 'topic_name', 'en' => 'topic_en', 'sub' => 'topic_sub',
            'letter'    => 'topic_letter', 'color' => 'topic_color', 'tpl' => 'topic_tpl',
            'mid_scope' => 'topic_type', 'pic' => 'topic_pic', 'pic_thumb' => 'topic_pic_thumb',
            'pic_slide' => 'topic_pic_slide', 'seo_key' => 'topic_key', 'seo_des' => 'topic_des',
            'seo_title' => 'topic_title', 'blurb' => 'topic_blurb', 'remarks' => 'topic_remarks',
        ];
        foreach ($sourceColumnOf as $target => $source) {
            $attributes[$target] = self::truncateAndWarn($report, $id, $target, (string) $row[$source], self::STRING_MAX_LENGTHS[$target]);
        }
        // ：v10 的图片同步失败标记（#err / #errYYYY-MM-DD）不进 v11 内容字段，失败态由 image_err_marker 步骤登记。
        $attributes['pic'] = ImageErrMarker::strip((string) $attributes['pic']);

        $rawContent = (string) $row['topic_content'];
        $sanitized  = HtmlSanitizer::purify($rawContent);
        if ($sanitized !== $rawContent) {
            ++$counters['content_sanitized'];
        }
        $attributes['content'] = $sanitized;

        $attributes['extend'] = $this->resolveExtend((string) $row['topic_extend'], $id, $report);

        $tagNames = self::splitByComma((string) $row['topic_tag']);

        $relations = [];
        foreach (['topic_rel_vod' => [1, $vodIds], 'topic_rel_art' => [2, $artIds]] as $sourceCol => [$dstMid, $existingIds]) {
            $sort = 0;
            $seen = [];
            foreach (self::splitByComma((string) $row[$sourceCol]) as $token) {
                $dstId = self::v10RelationId($token);
                if ($dstId === null) {
                    $report->warn($this->name(), ReportCode::TOPIC_RELATION_TOKEN_INVALID, 'mac_topic', $id, "{$sourceCol} 中的「{$token}」不是 v10 能匹配到内容的 id，已跳过");

                    continue;
                }
                if (!ctype_digit($token)) {
                    $report->info($this->name(), ReportCode::TOPIC_RELATION_TOKEN_COERCED, 'mac_topic', $id, "{$sourceCol} 中的「{$token}」按 v10 的匹配结果解析为 id={$dstId}");
                }
                if (isset($seen[$dstId])) {
                    continue;
                }
                $seen[$dstId] = true;

                if (!in_array($dstId, $existingIds, true)) {
                    $report->warn($this->name(), ReportCode::TOPIC_RELATION_DST_MISSING, 'mac_topic', $id, "{$sourceCol} 中的 id={$dstId} 在目标表不存在，已丢弃");
                    ++$counters['relation_dropped'];

                    continue;
                }

                $relations[] = ['dst_mid' => $dstMid, 'dst_id' => $dstId, 'sort' => $sort++];
            }
        }

        return [
            'attributes' => $attributes,
            'tag_names'  => $tagNames,
            'relations'  => $relations,
        ];
    }

    /**
     * `topic_extend` 反序列化：失败写 `{}` 并 warn；成功只保留 8 个核定键，
     * 多余键丢弃并 warn，值统一转字符串。
     */
    private function resolveExtend(string $raw, int $id, Report $report): string
    {
        $decoded = Convert::unserializeToJson($raw);
        if ($decoded === null) {
            $report->warn($this->name(), ReportCode::TOPIC_EXTEND_DECODE_FAILED, 'mac_topic', $id, 'topic_extend 反序列化失败，已写入 {}');

            return '{}';
        }

        $result      = [];
        $droppedKeys = [];
        foreach ($decoded as $key => $value) {
            if (!in_array($key, self::EXTEND_FIELDS, true)) {
                $droppedKeys[] = (string) $key;

                continue;
            }
            $result[$key] = is_scalar($value) ? (string) $value : '';
        }

        if ($droppedKeys !== []) {
            $report->warn($this->name(), ReportCode::TOPIC_EXTEND_KEY_DROPPED, 'mac_topic', $id, 'topic_extend 中不在核定键集合内的键已丢弃：' . implode(',', $droppedKeys));
        }

        return (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // ---- 写入（在调用方的分块事务内执行）----

    /**
     * @param array<string, mixed> $item
     */
    private function writeOne(array $item): void
    {
        $attributes = $item['attributes'];

        /** @var \think\db\Query $query */
        $query = Db::name('topic');
        $query->duplicate(array_diff(array_keys($attributes), ['id']))->insert($attributes);

        $topicId = (int) $attributes['id'];

        $this->writeRelations($topicId, $item['relations']);
        $this->tagService->attachIds(self::MID, $topicId, $item['tag_ids']);
    }

    /**
     * @param array<int, array{dst_mid:int, dst_id:int, sort:int}> $relations
     */
    private function writeRelations(int $topicId, array $relations): void
    {
        Db::name('content_relation')->where('src_mid', self::MID)->where('src_id', $topicId)->delete();

        foreach ($relations as $relation) {
            Db::name('content_relation')->insert([
                'src_mid'  => self::MID,
                'src_id'   => $topicId,
                'dst_mid'  => $relation['dst_mid'],
                'dst_id'   => $relation['dst_id'],
                'dst_name' => '',
                'sort'     => $relation['sort'],
            ]);
        }
    }

    // ---- 聚合报告 ----

    /** @return array<string, mixed> */
    private static function freshCounters(): array
    {
        return [
            'content_sanitized' => 0,
            'relation_dropped'  => 0,
        ];
    }

    /**
     * @param array<string, mixed> $counters
     */
    private function emitAggregatedReports(Report $report, array $counters): void
    {
        if ($counters['content_sanitized'] > 0) {
            $report->info($this->name(), ReportCode::TOPIC_CONTENT_SANITIZED, 'mac_topic', 0, "共 {$counters['content_sanitized']} 条专题正文经 HtmlSanitizer 净化后与原值不同");
        }
    }

    // ---- 纯工具函数 ----

    /**
     * ：v10 读 `topic_rel_vod`/`topic_rel_art` 用 `vod_id IN ('tok',…)`（`application/common/model/Topic.php:322`），
     * 每一项按字符串绑定，MySQL 拿整型列与字符串比较时按 double 取字符串的数字前缀：`12abc`、`+12`、`12.0`、`1e1`
     * 都能匹配到内容，`abc`、`12.9`、`0x1A` 匹配不到。这里按同一规则解析，结果不是正整数就返回 null。
     */
    private static function v10RelationId(string $token): ?int
    {
        if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?/', $token, $matches) !== 1) {
            return null;
        }
        $value = (float) $matches[0];
        if ($value < 1 || $value > 4294967295 || floor($value) !== $value) {
            return null;
        }

        return (int) $value;
    }

    /** @return array<int, string> */
    private static function splitByComma(string $raw): array
    {
        $parts = array_map('trim', explode(',', $raw));

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    private static function truncateAndWarn(Report $report, int $topicId, string $field, string $value, int $maxLength): string
    {
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        $originalLength = mb_strlen($value);
        $report->warn('topic', ReportCode::TOPIC_TEXT_TRUNCATED, 'mac_topic', $topicId, "{$field} 原长度 {$originalLength} 超过 v11 列宽 {$maxLength}，已截断");

        return mb_substr($value, 0, $maxLength);
    }
}
