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
 * `mac_website` → `website` + `content_tag`/`content_class`（阶段 4E 计划
 * 做法「website」段）。公共口径与 `ActorStep` 一致：分块处理、
 * `ChunkedTargetGuard` 覆盖保护、账本按行哈希跳过未变化行。
 *
 * `type_id`/`type_id_1` 处理同 `ActorStep`（`type_id` 直搬，`type_id_1`
 * 重算，父不存在则 warn 并置 0，mid 不符只 warn 不中断），**期望 mid=11**
 * ——与计划原文一致。核对时发现代码库里部分历史文件（`database/migrations/
 * 20260910000003_create_taxonomy_tables.php` 等建表迁移的列注释、本文件
 * 早期草稿）写的是「9=website 11=role」，与之矛盾；但专门的修正迁移
 * `database/migrations/20260910000016_fix_mid_comments.php`（类文档明写
 * "schema 快照把 9 与 11 写反...正确为 v10 mac_get_mid_code() 的 9=role
 * 11=website"）以及现有 `WebsiteService::MID`/`ActorService::MID`/
 * `TypeService::ALLOWED_MID`/`CONTENT_TABLES`（`11 => 'website'`）等实际
 * 生产代码均以 **9=role 11=website** 为准——那几处历史建表迁移的列注释
 * 只是没跟着这次修正一起改字符串，不代表列语义变了。此处以生产代码的
 * 权威取值（`WebsiteService::MID = 11`）为准，与计划原文吻合，不做偏离
 * （曾短暂改成 9 又改回 11，已记入本计划「实施修订」，供后续核对）。
 *
 * `website_pic_screenshot`：v10 数据里混用换行与 `#` 作为分隔符，统一按
 * `[\r\n#]+` 切分、trim、去空 → JSON 数组；超过 50 项截断并 warn（不同于
 * vod/art/manga 的 `V10ListParser::parseScreenshots()`，那个函数处理的是
 * `名称$地址` 格式，website 截图只是纯地址列表，没有 `$` 子分隔）。
 */
final class WebsiteStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 500;
    private const MIN_CHUNK     = 1;
    private const MAX_CHUNK     = 2000;

    /** 内容模块 id（`content_tag`/`content_class`/`type.mid` 共用同一套枚举）。见类文档，与 `WebsiteService::MID` 一致。 */
    public const MID = 11;

    private const MAX_SCREENSHOTS = 50;

    /** @var array<string, int> v11 website 表字符串列宽。 */
    private const STRING_MAX_LENGTHS = [
        'name'     => 60, 'sub' => 255, 'en' => 255, 'letter' => 1, 'color' => 6,
        'jump_url' => 255, 'pic' => 1024, 'logo' => 255, 'area' => 20, 'lang' => 20,
        'remarks'  => 100, 'tpl' => 30, 'blurb' => 255,
    ];

    /** v11 `website` 表全部列（guard 阶段读回目标行时的裁剪列集合）。
     *
     * @var array<int, string>
     */
    private const WEBSITE_COLUMNS = [
        'id', 'type_id', 'type_id_1', 'name', 'sub', 'en', 'status', 'letter', 'color',
        'is_locked', 'sort', 'jump_url', 'pic', 'pic_screenshot', 'logo', 'area', 'lang',
        'level', 'hits', 'hits_day', 'hits_week', 'hits_month',
        'referer', 'referer_day', 'referer_week', 'referer_month',
        'score', 'score_all', 'score_num', 'up', 'down', 'remarks', 'tpl', 'blurb', 'content',
        'hits_at', 'made_at', 'referer_at', 'created_at', 'updated_at',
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
        return 'website';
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
            $cursor = (int) $rows[array_key_last($rows)]['website_id'];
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

            $cursor = (int) $rows[array_key_last($rows)]['website_id'];
        }

        $this->tagService->recount();
        $this->klassService->recount();
        $this->cacheKey->bumpDomain('website');
        $this->cacheKey->bumpDomain('tag');

        $this->emitAggregatedReports($report, $counters);
    }

    // ---- 目标库覆盖保护（同 ArtStep::guard()，仅表名/步骤名不同）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $pageSize    = 2000;
        $sourceTable = 'mac_website';

        $targetNonEmpty = Db::name('website')->count() > 0;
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
            $page = Db::name('website')->where('id', '>', $cursor)->order('id', 'asc')->limit($pageSize)->select()->toArray();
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
                'attributes' => array_intersect_key($r, array_flip(self::WEBSITE_COLUMNS)),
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
        $existing    = $query->name('website')->whereIn('website_id', $ids)->column('website_id');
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
        $existing    = Db::name('website')->whereIn('id', $ids)->column('id');
        $existingSet = array_flip(array_map('intval', $existing));

        $result = [];
        foreach ($ids as $id) {
            $result[(string) $id] = isset($existingSet[$id]);
        }

        return $result;
    }

    /** precheck：`mac_tmpwebsite` 不迁移，报残留行数（info）——照抄
     * `ArtStep::reportLegacyTables()` 对 `mac_tmpart` 的处理方式：官方 v10
     * schema 里这张表不一定存在（本仓库核对用的 official_maccms10_schema.sql
     * 里没有这张表），查询异常时静默跳过，不当作错误。
     */
    private function reportLegacyTables(Report $report): void
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        try {
            $count = (int) $query->table('mac_tmpwebsite')->count();
        } catch (\Throwable) {
            return;
        }

        $report->info($this->name(), ReportCode::TABLE_NOT_MIGRATED, 'mac_tmpwebsite', 0, "mac_tmpwebsite 不迁移（临时表），残留 {$count} 行");
    }

    // ---- 源库分块读取 ----

    /** @return array<int, array<string, mixed>> */
    private function fetchSourceChunk(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query->name('website')->where('website_id', '>', $afterId)->order('website_id', 'asc')->limit($this->chunkSize)->select()->toArray();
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
     * @param array<string, mixed>                $row v10 mac_website 一行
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
        $id = (int) $row['website_id'];

        $typeId = (int) $row['type_id'];
        $info   = $typeInfo[$typeId] ?? null;
        if ($info === null) {
            $report->warn($this->name(), ReportCode::WEBSITE_TYPE_ORPHAN, 'mac_website', $id, "type_id={$typeId} 对应的父分类在目标 type 表不存在，type_id_1 已置 0");
            $typeId1 = 0;
        } else {
            if ($info['mid'] !== self::MID) {
                $report->warn($this->name(), ReportCode::WEBSITE_TYPE_MID_MISMATCH, 'mac_website', $id, "type_id={$typeId} 的 mid={$info['mid']}，期望 11，不中断，type_id_1 仍按其 pid 计算");
            }
            $typeId1 = $info['pid'];
        }

        $attributes = [
            'id'            => $id,
            'type_id'       => $typeId,
            'type_id_1'     => $typeId1,
            'status'        => (int) $row['website_status'],
            'is_locked'     => (int) $row['website_lock'],
            'sort'          => (int) $row['website_sort'],
            'level'         => (int) $row['website_level'],
            'hits'          => (int) $row['website_hits'],
            'hits_day'      => (int) $row['website_hits_day'],
            'hits_week'     => (int) $row['website_hits_week'],
            'hits_month'    => (int) $row['website_hits_month'],
            'referer'       => (int) $row['website_referer'],
            'referer_day'   => (int) $row['website_referer_day'],
            'referer_week'  => (int) $row['website_referer_week'],
            'referer_month' => (int) $row['website_referer_month'],
            'score'         => (string) $row['website_score'],
            'score_all'     => (int) $row['website_score_all'],
            'score_num'     => (int) $row['website_score_num'],
            'up'            => (int) $row['website_up'],
            'down'          => (int) $row['website_down'],
            'hits_at'       => Convert::unixToDatetime((int) $row['website_time_hits']),
            'made_at'       => Convert::unixToDatetime((int) $row['website_time_make']),
            'referer_at'    => Convert::unixToDatetime((int) $row['website_time_referer']),
            'created_at'    => Convert::unixToDatetime((int) $row['website_time_add']),
            'updated_at'    => Convert::unixToDatetime((int) $row['website_time']),
        ];

        $sourceColumnOf = [
            'name'   => 'website_name', 'sub' => 'website_sub', 'en' => 'website_en',
            'letter' => 'website_letter', 'color' => 'website_color',
            'pic'    => 'website_pic', 'logo' => 'website_logo', 'area' => 'website_area',
            'lang'   => 'website_lang', 'remarks' => 'website_remarks', 'tpl' => 'website_tpl',
            'blurb'  => 'website_blurb',
        ];
        foreach ($sourceColumnOf as $target => $source) {
            $attributes[$target] = self::truncateAndWarn($report, $id, $target, (string) $row[$source], self::STRING_MAX_LENGTHS[$target]);
        }
        // ：v10 的图片同步失败标记（#err / #errYYYY-MM-DD）不进 v11 内容字段，失败态由 image_err_marker 步骤登记。
        $attributes['pic'] = ImageErrMarker::strip((string) $attributes['pic']);

        $jumpUrl = self::truncateAndWarn($report, $id, 'jump_url', (string) $row['website_jumpurl'], self::STRING_MAX_LENGTHS['jump_url']);
        if ($jumpUrl !== '' && !UrlSchemeGuard::isAllowedScheme($jumpUrl, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
            $report->warn($this->name(), ReportCode::WEBSITE_URL_SCHEME_REJECTED, 'mac_website', $id, '协议不合规，原值前 100 字符：' . mb_substr($jumpUrl, 0, 100) . '，已置空');
            $jumpUrl = '';
        }
        $attributes['jump_url'] = $jumpUrl;

        $attributes['pic_screenshot'] = $this->resolveScreenshots((string) $row['website_pic_screenshot'], $id, $report);

        $rawContent = (string) $row['website_content'];
        $sanitized  = HtmlSanitizer::purify($rawContent);
        if ($sanitized !== $rawContent) {
            ++$counters['content_sanitized'];
        }
        $attributes['content'] = $sanitized;

        $tagNames   = self::splitByComma((string) $row['website_tag']);
        $classNames = self::splitByComma((string) $row['website_class']);

        return [
            'attributes'  => $attributes,
            'tag_names'   => $tagNames,
            'class_names' => $classNames,
        ];
    }

    /**
     * `website_pic_screenshot`：混用换行与 `#` 作分隔符，统一按 `[\r\n#]+`
     * 切分、trim、去空 → JSON 数组；超过 50 项截断并 warn。
     */
    private function resolveScreenshots(string $raw, int $id, Report $report): ?string
    {
        $parts = preg_split('/[\r\n#]+/', $raw) ?: [];
        $urls  = array_values(array_filter(array_map('trim', $parts), static fn (string $p): bool => $p !== ''));

        if (count($urls) > self::MAX_SCREENSHOTS) {
            $report->warn($this->name(), ReportCode::WEBSITE_SCREENSHOT_OVER_LIMIT, 'mac_website', $id, sprintf('截图 %d 项超过上限 %d，已截断', count($urls), self::MAX_SCREENSHOTS));
            $urls = array_slice($urls, 0, self::MAX_SCREENSHOTS);
        }

        return $urls === [] ? null : (string) json_encode($urls, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // ---- 写入（在调用方的分块事务内执行）----

    /**
     * @param array<string, mixed> $item
     */
    private function writeOne(array $item): void
    {
        $attributes = $item['attributes'];

        /** @var \think\db\Query $query */
        $query = Db::name('website');
        $query->duplicate(array_diff(array_keys($attributes), ['id']))->insert($attributes);

        $websiteId = (int) $attributes['id'];

        $this->tagService->attachIds(self::MID, $websiteId, $item['tag_ids']);
        $this->klassService->attachIds(self::MID, $websiteId, $item['class_ids']);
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
            $report->info($this->name(), ReportCode::WEBSITE_CONTENT_SANITIZED, 'mac_website', 0, "共 {$counters['content_sanitized']} 条站点介绍经 HtmlSanitizer 净化后与原值不同");
        }
    }

    // ---- 纯工具函数 ----

    /** @return array<int, string> */
    private static function splitByComma(string $raw): array
    {
        $parts = array_map('trim', explode(',', $raw));

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    private static function truncateAndWarn(Report $report, int $websiteId, string $field, string $value, int $maxLength): string
    {
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        $originalLength = mb_strlen($value);
        $report->warn('website', ReportCode::WEBSITE_TEXT_TRUNCATED, 'mac_website', $websiteId, "{$field} 原长度 {$originalLength} 超过 v11 列宽 {$maxLength}，已截断");

        return mb_substr($value, 0, $maxLength);
    }
}
