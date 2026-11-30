<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\KlassService;
use app\common\service\TagService;
use app\common\util\CacheKey;
use app\common\util\HtmlSanitizer;
use app\common\util\UrlSchemeGuard;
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
 * `mac_actor` → `actor` + `content_tag`/`content_class`（阶段 4E「v10 演员/
 * 角色/专题/网址/直播迁移」计划做法「actor」段）。公共口径与 `ArtStep`/
 * `MangaStep` 一致：分块处理（keyset 按 `actor_id` 升序，默认 500，`--chunk`
 * 可调 1-2000）、`ChunkedTargetGuard` 覆盖保护、账本按行哈希跳过未变化行。
 *
 * 与 `ArtStep` 的差异：
 * - `type_id` 直接照写源库原值（不校验是否存在），`type_id_1` 单独重算——
 *   父分类（`type_id` 对应的 `type` 行）不存在时置 0 并 warn；存在但
 *   `mid` 不是 8（演员模块）时仍按其 `pid` 计算 `type_id_1`，只 warn 不中断
 *   （计划原文：「type_id 直搬，type_id_1 重算（父不存在则 warn 并置 0）；
 *   分类 mid 期望为 8，源分类 mid 不符记 warn 不中断」，与 art/manga「mid
 *   不符即视为孤儿、type_id_1 照写原值」的口径不同，这里逐字照抄计划）；
 * - `en`/`letter` 原样搬运，不重新生成拼音；
 * - `actor_tag`/`actor_class` 按逗号切分写 `content_tag`/`content_class`
 *   （mid=8），不做 `normalizeMacFormatText`（与 3D 同一结论）；
 * - 无正文分页、无关联内容、无截图（mac_actor 没有这些列）。
 */
final class ActorStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 500;
    private const MIN_CHUNK     = 1;
    private const MAX_CHUNK     = 2000;

    /** 内容模块 id（`content_tag`/`content_class`/`type.mid` 共用同一套枚举：1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga，见 `WebsiteStep` 类文档关于 9/11 的核对说明）。 */
    public const MID = 8;

    /** @var array<string, int> v11 actor 表字符串列宽，用于「超列宽→截断+警告」的通用处理。 */
    private const STRING_MAX_LENGTHS = [
        'name'  => 255, 'en' => 255, 'alias' => 255, 'letter' => 1, 'sex' => 1, 'color' => 6,
        'pic'   => 1024, 'blurb' => 255, 'remarks' => 100,
        'area'  => 20, 'height' => 10, 'weight' => 10, 'birthday' => 10, 'birth_area' => 20,
        'blood' => 10, 'starsign' => 10, 'school' => 20, 'works' => 255,
        'tpl'   => 30, 'jump_url' => 150,
    ];

    /** v11 `actor` 表全部列（guard 阶段读回目标行时的裁剪列集合，同 `ArtStep::ART_COLUMNS`）。
     *
     * @var array<int, string>
     */
    private const ACTOR_COLUMNS = [
        'id', 'type_id', 'type_id_1', 'name', 'en', 'alias', 'status', 'is_locked',
        'letter', 'sex', 'color', 'pic', 'blurb', 'remarks', 'area', 'height', 'weight',
        'birthday', 'birth_area', 'blood', 'starsign', 'school', 'works', 'level',
        'hits', 'hits_day', 'hits_week', 'hits_month', 'score', 'score_all', 'score_num',
        'up', 'down', 'tpl', 'jump_url', 'content', 'hits_at', 'made_at', 'created_at', 'updated_at',
    ];

    private int $chunkSize = self::DEFAULT_CHUNK;

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly TagService $tagService = new TagService(),
        private readonly KlassService $klassService = new KlassService(),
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
        return 'actor';
    }

    public function precheck(Report $report): void
    {
        $this->guard($report);

        // ：与 run() 同一个逐行转换（transformRow），只是不写库；上游步骤的产出取 PrecheckLookup（目标库此刻可能还是空的）。
        $typeInfo = PrecheckLookup::typeInfo();
        $counters = self::freshCounters();
        $cursor   = 0;
        while (($rows = $this->fetchSourceChunk($cursor)) !== []) {
            foreach ($rows as $row) {
                $this->transformRow($row, $typeInfo, $report, $counters);
            }
            $cursor = (int) $rows[array_key_last($rows)]['actor_id'];
        }
        $this->emitAggregatedReports($report, $counters);
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report)) {
            return;
        }

        $typeInfo = $this->loadTypeInfo();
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
                $item              = $this->transformRow($row, $typeInfo, $report, $counters);
                $item['tag_ids']   = $this->tagService->resolveIds($item['tag_names']);
                $item['class_ids'] = $this->klassService->resolveIds(self::MID, $item['class_names']);
                $items[]           = $item;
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

            $cursor = (int) $rows[array_key_last($rows)]['actor_id'];
        }

        $this->tagService->recount();
        $this->klassService->recount();
        $this->cacheKey->bumpDomain('actor');
        $this->cacheKey->bumpDomain('tag');

        $this->emitAggregatedReports($report, $counters);
    }

    // ---- 目标库覆盖保护（同 ArtStep::guard()，仅表名/步骤名不同）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $pageSize    = 2000;
        $sourceTable = 'mac_actor';

        $targetNonEmpty = Db::name('actor')->count() > 0;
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
            $page = Db::name('actor')->where('id', '>', $cursor)->order('id', 'asc')->limit($pageSize)->select()->toArray();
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
                'attributes' => array_intersect_key($r, array_flip(self::ACTOR_COLUMNS)),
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
        $existing    = $query->name('actor')->whereIn('actor_id', $ids)->column('actor_id');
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
        $existing    = Db::name('actor')->whereIn('id', $ids)->column('id');
        $existingSet = array_flip(array_map('intval', $existing));

        $result = [];
        foreach ($ids as $id) {
            $result[(string) $id] = isset($existingSet[$id]);
        }

        return $result;
    }

    // ---- 源库分块读取 ----

    /** @return array<int, array<string, mixed>> */
    private function fetchSourceChunk(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query->name('actor')->where('actor_id', '>', $afterId)->order('actor_id', 'asc')->limit($this->chunkSize)->select()->toArray();
    }

    /** @return array<int, array{pid:int, mid:int}> id => [pid, mid] */
    private function loadTypeInfo(): array
    {
        /** @var \think\db\Query $query */
        $query = Db::name('type');
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->field(['id', 'pid', 'mid'])->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['id']] = ['pid' => (int) $row['pid'], 'mid' => (int) $row['mid']];
        }

        return $result;
    }

    // ---- 单行转换（纯函数，不接触数据库）----

    /**
     * @param array<string, mixed>                $row v10 mac_actor 一行
     * @param array<int, array{pid:int, mid:int}> $typeInfo
     * @param array<string, mixed>                $counters
     *
     * @return array{
     *   attributes: array<string, mixed>,
     *   tag_names: array<int, string>,
     *   class_names: array<int, string>,
     * }
     */
    public function transformRow(array $row, array $typeInfo, Report $report, array &$counters): array
    {
        $id = (int) $row['actor_id'];

        $typeId = (int) $row['type_id'];
        $info   = $typeInfo[$typeId] ?? null;
        if ($info === null) {
            $report->warn($this->name(), ReportCode::ACTOR_TYPE_ORPHAN, 'mac_actor', $id, "type_id={$typeId} 对应的父分类在目标 type 表不存在，type_id_1 已置 0");
            $typeId1 = 0;
        } else {
            if ($info['mid'] !== self::MID) {
                $report->warn($this->name(), ReportCode::ACTOR_TYPE_MID_MISMATCH, 'mac_actor', $id, "type_id={$typeId} 的 mid={$info['mid']}，期望 8，不中断，type_id_1 仍按其 pid 计算");
            }
            $typeId1 = $info['pid'];
        }

        $birthday = (string) $row['actor_birthday'];
        if ($birthday !== '' && !preg_match('/^\d{4}(-\d{2}){0,2}$/', $birthday)) {
            $report->warn($this->name(), ReportCode::ACTOR_BIRTHDAY_INVALID, 'mac_actor', $id, "actor_birthday='{$birthday}' 不是常见日期格式，仍原样搬运");
        }

        $attributes = [
            'id'         => $id,
            'type_id'    => $typeId,
            'type_id_1'  => $typeId1,
            'status'     => (int) $row['actor_status'],
            'is_locked'  => (int) $row['actor_lock'],
            'level'      => (int) $row['actor_level'],
            'hits'       => (int) $row['actor_hits'],
            'hits_day'   => (int) $row['actor_hits_day'],
            'hits_week'  => (int) $row['actor_hits_week'],
            'hits_month' => (int) $row['actor_hits_month'],
            'score'      => (string) $row['actor_score'],
            'score_all'  => (int) $row['actor_score_all'],
            'score_num'  => (int) $row['actor_score_num'],
            'up'         => (int) $row['actor_up'],
            'down'       => (int) $row['actor_down'],
            'hits_at'    => Convert::unixToDatetime((int) $row['actor_time_hits']),
            'made_at'    => Convert::unixToDatetime((int) $row['actor_time_make']),
            'created_at' => Convert::unixToDatetime((int) $row['actor_time_add']),
            'updated_at' => Convert::unixToDatetime((int) $row['actor_time']),
        ];

        $sourceColumnOf = [
            'name'     => 'actor_name', 'en' => 'actor_en', 'alias' => 'actor_alias',
            'letter'   => 'actor_letter', 'sex' => 'actor_sex', 'color' => 'actor_color',
            'pic'      => 'actor_pic', 'blurb' => 'actor_blurb', 'remarks' => 'actor_remarks',
            'area'     => 'actor_area', 'height' => 'actor_height', 'weight' => 'actor_weight',
            'birthday' => 'actor_birthday', 'birth_area' => 'actor_birtharea', 'blood' => 'actor_blood',
            'starsign' => 'actor_starsign', 'school' => 'actor_school', 'works' => 'actor_works',
            'tpl'      => 'actor_tpl',
        ];
        foreach ($sourceColumnOf as $target => $source) {
            $attributes[$target] = self::truncateAndWarn($report, $id, $target, (string) $row[$source], self::STRING_MAX_LENGTHS[$target]);
        }
        // ：v10 的图片同步失败标记（#err / #errYYYY-MM-DD）不进 v11 内容字段，失败态由 image_err_marker 步骤登记。
        $attributes['pic'] = ImageErrMarker::strip((string) ($attributes['pic'] ?? ''));

        $jumpUrl = self::truncateAndWarn($report, $id, 'jump_url', (string) $row['actor_jumpurl'], self::STRING_MAX_LENGTHS['jump_url']);
        if ($jumpUrl !== '' && !UrlSchemeGuard::isAllowedScheme($jumpUrl, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
            $report->warn($this->name(), ReportCode::ACTOR_URL_SCHEME_REJECTED, 'mac_actor', $id, '协议不合规，原值前 100 字符：' . mb_substr($jumpUrl, 0, 100) . '，已置空');
            $jumpUrl = '';
        }
        $attributes['jump_url'] = $jumpUrl;

        $rawContent = (string) $row['actor_content'];
        $sanitized  = HtmlSanitizer::purify($rawContent);
        if ($sanitized !== $rawContent) {
            ++$counters['content_sanitized'];
        }
        $attributes['content'] = $sanitized;

        $tagNames   = self::splitByComma((string) $row['actor_tag']);
        $classNames = self::splitByComma((string) $row['actor_class']);

        return [
            'attributes'  => $attributes,
            'tag_names'   => $tagNames,
            'class_names' => $classNames,
        ];
    }

    // ---- 写入（在调用方的分块事务内执行）----

    /**
     * @param array<string, mixed> $item
     */
    private function writeOne(array $item): void
    {
        $attributes = $item['attributes'];

        /** @var \think\db\Query $query */
        $query = Db::name('actor');
        $query->duplicate(array_diff(array_keys($attributes), ['id']))->insert($attributes);

        $actorId = (int) $attributes['id'];

        $this->tagService->attachIds(self::MID, $actorId, $item['tag_ids']);
        $this->klassService->attachIds(self::MID, $actorId, $item['class_ids']);
    }

    // ---- 聚合报告 ----

    /** @return array<string, mixed> */
    private static function freshCounters(): array
    {
        return [
            'content_sanitized' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $counters
     */
    private function emitAggregatedReports(Report $report, array $counters): void
    {
        if ($counters['content_sanitized'] > 0) {
            $report->info($this->name(), ReportCode::ACTOR_CONTENT_SANITIZED, 'mac_actor', 0, "共 {$counters['content_sanitized']} 条演员简介经 HtmlSanitizer 净化后与原值不同");
        }
    }

    // ---- 纯工具函数 ----

    /** @return array<int, string> */
    private static function splitByComma(string $raw): array
    {
        $parts = array_map('trim', explode(',', $raw));

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    private static function truncateAndWarn(Report $report, int $actorId, string $field, string $value, int $maxLength): string
    {
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        $originalLength = mb_strlen($value);
        $report->warn('actor', ReportCode::ACTOR_TEXT_TRUNCATED, 'mac_actor', $actorId, "{$field} 原长度 {$originalLength} 超过 v11 列宽 {$maxLength}，已截断");

        return mb_substr($value, 0, $maxLength);
    }
}
