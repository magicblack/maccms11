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
use migration\support\ByteBoundedChunk;
use migration\support\ChunkedTargetGuard;
use migration\support\Convert;
use migration\support\ImageErrMarker;
use migration\support\Ledger;
use migration\support\PrecheckLookup;
use migration\support\RowHash;
use migration\support\V10ListParser;
use think\facade\Db;

/**
 * `mac_art` → `art` + `content_tag`/`content_class`/`content_relation`
 * （阶段 3D「v10 文章与漫画迁移」计划做法第 2/3 条）。公共口径与阶段 2E2
 * 的 `VodStep` 一致：分块处理（keyset 按 `art_id` 升序，默认 500，`--chunk`
 * 可调 1-2000）、`ChunkedTargetGuard` 覆盖保护、账本按行哈希跳过未变化行。
 *
 * 与 `VodStep` 的差异集中在：文章正文是 `title`/`note`/`content` 三列各自
 * `$$$` 分页（`ArtService::splitPages()` 同一口径）；tag/class 只按英文
 * 逗号拆分，不调用 `normalizeMacFormatText()`（v10 `mac_format_text()` 只
 * 作用于 vod 四列，见 `VodStep` 类文档 P1-1）；`type_id` 孤儿时 `type_id_1`
 * 照写源库原值（不是置 0）。
 */
final class ArtStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 500;
    private const MIN_CHUNK     = 1;
    private const MAX_CHUNK     = 2000;

    private const MID = 2;

    private const MAX_PAGES = 500;

    /** @var array<string, int> v11 art 表字符串列宽，用于「超列宽→截断+警告」的通用处理。 */
    private const STRING_MAX_LENGTHS = [
        'name'        => 255, 'sub' => 255, 'en' => 255, 'letter' => 1, 'color' => 6,
        'source_name' => 30, 'author' => 30,
        'pic'         => 1024, 'pic_thumb' => 1024, 'pic_slide' => 1024,
        'blurb'       => 255, 'remarks' => 100, 'tpl' => 30,
        'pwd'         => 10, 'pwd_url' => 255, 'jump_url' => 150,
    ];

    /** 需要 `UrlSchemeGuard::GENERIC_URL_SCHEMES` 校验的裸 url 主表列：v11 列名 => v10 源列名。
     *  与 `VodStep::GENERIC_URL_COLUMNS` 同一口径：只校验「裸 url」列，不含
     *  pic/pic_thumb/pic_slide/pic_screenshot（VodStep 现有口径对这些封面/
     *  截图列不做协议校验，见其类文档）。
     *
     * @var array<string, string>
     */
    private const GENERIC_URL_COLUMNS = [
        'jump_url' => 'art_jumpurl',
        'pwd_url'  => 'art_pwd_url',
    ];

    /** v11 `art` 表全部列（guard 阶段读回目标行时的裁剪列集合，同 `VodStep::VOD_COLUMNS`）。
     *
     * @var array<int, string>
     */
    private const ART_COLUMNS = [
        'id', 'type_id', 'type_id_1', 'group_id', 'name', 'sub', 'en', 'status',
        'letter', 'color', 'source_name', 'author', 'pic', 'pic_thumb', 'pic_slide',
        'pic_screenshot', 'blurb', 'remarks', 'jump_url', 'tpl', 'level', 'is_locked',
        'points', 'points_detail', 'up', 'down', 'hits', 'hits_day', 'hits_week',
        'hits_month', 'score', 'score_all', 'score_num', 'pwd', 'pwd_url',
        'title', 'note', 'content', 'hits_at', 'made_at', 'recycled_at', 'created_at', 'updated_at',
        'seo_title', 'seo_des', 'check_state', 'check_reason', 'check_time',
    ];

    private int $chunkSize = self::DEFAULT_CHUNK;

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly TagService $tagService = new TagService(),
        private readonly KlassService $klassService = new KlassService(),
        /** 分块失败注入点（仅供测试，同 `VodStep` 类文档），生产路径永不传入。 */
        private readonly ?\Closure $chunkFailureInjector = null,
    ) {
    }

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(self::MIN_CHUNK, min(self::MAX_CHUNK, $chunkSize));
    }

    public function name(): string
    {
        return 'art';
    }

    public function precheck(Report $report): void
    {
        $this->reportLegacyTables($report);
        $this->guard($report);

        // ：与 run() 同一个逐行转换（transformRow），只是不写库；上游步骤的产出取 PrecheckLookup（目标库此刻可能还是空的）。
        $typeInfo = PrecheckLookup::typeInfo();
        $counters = self::freshCounters();
        $cursor   = 0;
        while (($rows = $this->fetchSourceChunk($cursor)) !== []) {
            foreach ($rows as $row) {
                $this->transformRow($row, $typeInfo, $report, $counters);
            }
            $cursor = (int) $rows[array_key_last($rows)]['art_id'];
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

            $cursor = (int) $rows[array_key_last($rows)]['art_id'];
        }

        $this->tagService->recount();
        $this->klassService->recount();
        $this->cacheKey->bumpDomain('art');
        $this->cacheKey->bumpDomain('tag');

        $this->emitAggregatedReports($report, $counters);
    }

    // ---- 目标库覆盖保护（同 VodStep::guard()，仅表名/步骤名不同）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $pageSize    = 2000;
        $sourceTable = 'mac_art';

        $targetNonEmpty = Db::name('art')->count() > 0;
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
            // ：重跑时目标表已有整表正文，按累计字节收口
            $pageIds = ByteBoundedChunk::nextIds(Db::name('art'), 'id', ['content', 'title', 'note'], $cursor, $pageSize);
            $page    = $pageIds === [] ? [] : Db::name('art')->whereIn('id', $pageIds)->order('id', 'asc')->select()->toArray();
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
                'attributes' => array_intersect_key($r, array_flip(self::ART_COLUMNS)),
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
        $existing    = $query->name('art')->whereIn('art_id', $ids)->column('art_id');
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
        $existing    = Db::name('art')->whereIn('id', $ids)->column('id');
        $existingSet = array_flip(array_map('intval', $existing));

        $result = [];
        foreach ($ids as $id) {
            $result[(string) $id] = isset($existingSet[$id]);
        }

        return $result;
    }

    /** precheck：`mac_tmpart` 不迁移，报残留行数（info）。 */
    private function reportLegacyTables(Report $report): void
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        try {
            $count = (int) $query->table('mac_tmpart')->count();
        } catch (\Throwable) {
            return;
        }

        $report->info($this->name(), ReportCode::TABLE_NOT_MIGRATED, 'mac_tmpart', 0, "mac_tmpart 不迁移（临时表），残留 {$count} 行");
    }

    // ---- 源库分块读取 ----

    /** @return array<int, array<string, mixed>> */
    private function fetchSourceChunk(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        // ：按累计字节收口，长文不再一块读入整表正文。
        $ids = ByteBoundedChunk::nextIds($query->name('art'), 'art_id', ['art_content', 'art_title', 'art_note'], $afterId, $this->chunkSize);
        if ($ids === []) {
            return [];
        }

        return $connection->newQuery()->name('art')->whereIn('art_id', $ids)->order('art_id', 'asc')->select()->toArray();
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
     * @param array<string, mixed>            $row v10 mac_art 一行（47 列）
     * @param array<int, array{pid:int, mid:int}> $typeInfo
     * @param array<string, mixed>            $counters
     *
     * @return array{
     *   attributes: array<string, mixed>,
     *   tag_names: array<int, string>,
     *   class_names: array<int, string>,
     *   relations: array<int, array{dst_mid:int, dst_name:string, sort:int}>,
     * }
     */
    public function transformRow(array $row, array $typeInfo, Report $report, array &$counters): array
    {
        $id = (int) $row['art_id'];

        $typeId = (int) $row['type_id'];
        $info   = $typeInfo[$typeId] ?? null;
        if ($info === null || $info['mid'] !== self::MID) {
            $report->warn($this->name(), ReportCode::ART_TYPE_ORPHAN, 'mac_art', $id, "type_id={$typeId} 在目标 type 表不存在或 mid≠2，type_id/type_id_1 已照写源库原值");
            $typeId1 = (int) $row['type_id_1'];
        } else {
            $typeId1 = $info['pid'];
        }

        $attributes = [
            'id'            => $id,
            'type_id'       => $typeId,
            'type_id_1'     => $typeId1,
            'group_id'      => (int) $row['group_id'],
            'status'        => (int) $row['art_status'],
            'level'         => (int) $row['art_level'],
            'is_locked'     => (int) $row['art_lock'],
            'points'        => (int) $row['art_points'],
            'points_detail' => (int) $row['art_points_detail'],
            'up'            => (int) $row['art_up'],
            'down'          => (int) $row['art_down'],
            'hits'          => (int) $row['art_hits'],
            'hits_day'      => (int) $row['art_hits_day'],
            'hits_week'     => (int) $row['art_hits_week'],
            'hits_month'    => (int) $row['art_hits_month'],
            'score'         => (string) $row['art_score'],
            'score_all'     => (int) $row['art_score_all'],
            'score_num'     => (int) $row['art_score_num'],
            'hits_at'       => Convert::unixToDatetime((int) $row['art_time_hits']),
            'made_at'       => Convert::unixToDatetime((int) $row['art_time_make']),
            'recycled_at'   => Convert::unixToDatetime((int) $row['art_recycle_time']),
            'created_at'    => Convert::unixToDatetime((int) $row['art_time_add']),
            'updated_at'    => Convert::unixToDatetime((int) $row['art_time']),
            // ：v10 资源检测列（v10 升级脚本才补，旧站点源表没有时取默认值）
            'check_state'  => (int) ($row['art_check_state'] ?? 0),
            'check_reason' => (string) ($row['art_check_reason'] ?? ''),
            'check_time'   => (int) ($row['art_check_time'] ?? 0),
        ];

        $sourceColumnOf = [
            'name'        => 'art_name', 'sub' => 'art_sub', 'en' => 'art_en', 'letter' => 'art_letter', 'color' => 'art_color',
            'source_name' => 'art_from', 'author' => 'art_author',
            'pic'         => 'art_pic', 'pic_thumb' => 'art_pic_thumb', 'pic_slide' => 'art_pic_slide',
            'blurb'       => 'art_blurb', 'remarks' => 'art_remarks', 'tpl' => 'art_tpl',
            'pwd'         => 'art_pwd',
        ];
        foreach ($sourceColumnOf as $target => $source) {
            $attributes[$target] = self::truncateAndWarn($report, $id, $target, (string) $row[$source], self::STRING_MAX_LENGTHS[$target]);
        }
        // ：v10 的图片同步失败标记（#err / #errYYYY-MM-DD）不进 v11 内容字段，失败态由 image_err_marker 步骤登记。
        $attributes['pic'] = ImageErrMarker::strip((string) $attributes['pic']);

        foreach (self::GENERIC_URL_COLUMNS as $target => $source) {
            $value = self::truncateAndWarn($report, $id, $target, (string) $row[$source], self::STRING_MAX_LENGTHS[$target]);
            if ($value !== '' && !UrlSchemeGuard::isAllowedScheme($value, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
                $report->warn($this->name(), ReportCode::ART_URL_SCHEME_REJECTED, 'mac_art', $id, "{$target} 协议不合规，原值前 100 字符：" . mb_substr($value, 0, 100) . '，已置空');
                $value = '';
            }
            $attributes[$target] = $value;
        }

        $screenshots                  = V10ListParser::parseScreenshots((string) $row['art_pic_screenshot']);
        $attributes['pic_screenshot'] = $screenshots === [] ? null : json_encode($screenshots, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // 分页：title/note/content 各自 $$$ 拆分，页数取三者最大值，缺段补空串
        // （与 v11 ArtService::splitPages() 一致）。
        $titles   = V10ListParser::splitTriple((string) $row['art_title']);
        $notes    = V10ListParser::splitTriple((string) $row['art_note']);
        $contents = V10ListParser::splitTriple((string) $row['art_content']);

        $pageCount = max(count($titles), count($notes), count($contents));
        if (count(array_unique([count($titles), count($notes), count($contents)])) > 1) {
            $report->warn($this->name(), ReportCode::ART_PAGES_MISMATCH, 'mac_art', $id, sprintf('title/note/content 三列段数不一致：title=%d note=%d content=%d，以三者最大值 %d 为准', count($titles), count($notes), count($contents), $pageCount));
        }
        if ($pageCount > self::MAX_PAGES) {
            $report->warn($this->name(), ReportCode::ART_PAGES_OVER_LIMIT, 'mac_art', $id, "页数 {$pageCount} 超过 v11 上限 " . self::MAX_PAGES . '，已照写全部页（后台 PUT 会 422）');
        }

        $titleParts   = [];
        $noteParts    = [];
        $contentParts = [];
        for ($i = 0; $i < $pageCount; ++$i) {
            $titleParts[] = $titles[$i] ?? '';
            $noteParts[]  = $notes[$i]  ?? '';

            $rawContent = $contents[$i] ?? '';
            $sanitized  = HtmlSanitizer::purify($rawContent);
            if ($sanitized !== $rawContent) {
                ++$counters['content_sanitized'];
            }
            $contentParts[] = $sanitized;
        }

        $attributes['title']   = implode('$$$', $titleParts);
        $attributes['note']    = implode('$$$', $noteParts);
        $attributes['content'] = implode('$$$', $contentParts);

        // tag/class：只按英文逗号拆分并 trim、去空，不调用 mac_format_text()
        // 归一化（v10 该归一化只作用于 vod 四列，见 VodStep 类文档 P1-1）。
        $tagNames   = self::splitByComma((string) $row['art_tag']);
        $classNames = self::splitByComma((string) $row['art_class']);

        $relations = [];
        foreach (['art_rel_art' => self::MID, 'art_rel_vod' => 1] as $sourceCol => $dstMid) {
            $seen = [];
            $sort = 1;
            foreach (self::splitByComma((string) $row[$sourceCol]) as $name) {
                if (isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                $relations[] = ['dst_mid' => $dstMid, 'dst_name' => $name, 'sort' => $sort++];
            }
        }
        $counters['relation_unlinked'] += count($relations);

        // seo_title/seo_des：阶段 16「AI 与数据分析」16D 新增列，v10 没有
        // 对应字段，迁移一律置空串（同 VodStep 类文档）。
        $attributes['seo_title'] = '';
        $attributes['seo_des']   = '';

        return [
            'attributes'  => $attributes,
            'tag_names'   => $tagNames,
            'class_names' => $classNames,
            'relations'   => $relations,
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
        $query = Db::name('art');
        $query->duplicate(array_diff(array_keys($attributes), ['id']))->insert($attributes);

        $artId = (int) $attributes['id'];

        $this->writeRelations($artId, $item['relations']);

        $this->tagService->attachIds(self::MID, $artId, $item['tag_ids']);
        $this->klassService->attachIds(self::MID, $artId, $item['class_ids']);
    }

    /**
     * @param array<int, array{dst_mid:int, dst_name:string, sort:int}> $relations
     */
    private function writeRelations(int $artId, array $relations): void
    {
        Db::name('content_relation')->where('src_mid', self::MID)->where('src_id', $artId)->delete();

        foreach ($relations as $relation) {
            Db::name('content_relation')->insert([
                'src_mid'  => self::MID,
                'src_id'   => $artId,
                'dst_mid'  => $relation['dst_mid'],
                'dst_id'   => 0,
                'dst_name' => $relation['dst_name'],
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
            'relation_unlinked' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $counters
     */
    private function emitAggregatedReports(Report $report, array $counters): void
    {
        if ($counters['content_sanitized'] > 0) {
            $report->info($this->name(), ReportCode::ART_CONTENT_SANITIZED, 'mac_art', 0, "共 {$counters['content_sanitized']} 页文章正文经 HtmlSanitizer 净化后与原值不同");
        }
        if ($counters['relation_unlinked'] > 0) {
            $report->info($this->name(), ReportCode::ART_RELATION_UNLINKED, 'mac_art', 0, "共 {$counters['relation_unlinked']} 条关联内容 dst_id=0，重新关联另立计划");
        }
    }

    // ---- 纯工具函数 ----

    /** @return array<int, string> */
    private static function splitByComma(string $raw): array
    {
        $parts = array_map('trim', explode(',', $raw));

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    private static function truncateAndWarn(Report $report, int $artId, string $field, string $value, int $maxLength): string
    {
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        $originalLength = mb_strlen($value);
        $report->warn('art', ReportCode::ART_TEXT_TRUNCATED, 'mac_art', $artId, "{$field} 原长度 {$originalLength} 超过 v11 列宽 {$maxLength}，已截断");

        return mb_substr($value, 0, $maxLength);
    }
}
