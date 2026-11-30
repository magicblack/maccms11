<?php

declare(strict_types=1);

namespace migration\step;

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
use migration\support\Ledger;
use migration\support\LiveFactorySeed;
use migration\support\RowHash;
use migration\support\V10ListParser;
use think\facade\Db;

/**
 * `mac_live` → `live` + `live_url`（阶段 4E 计划做法「live_category / live」
 * 段）。公共口径与 `MangaStep` 一致：`live_url` 行随 `live` 主行在同一分块
 * 事务内写入，不单列步骤（`MangaStep` 之后没有单独的章节步骤，同一写法）。
 *
 * `mac_live.live_url` 解析：按 `#` 切成线路，每条再按 `$` 切成
 * 「清晰度$地址」。**空段跳过但不压缩序号**——`sort` = 段索引（0 起）+1，
 * 与 `V10ListParser::parseEpisodes()` 对 vod 分集的 `nid` 编号规则完全一致
 * （3D 漫画 `nid` 同一规则），跳过的空段不会让后面的段往前补位。只有一段
 * （没有 `$`）时整段视为地址，`quality` 写「默认」。
 *
 * `protocol` 取频道级 `live_play_from`：不在 `hls`/`flv`/`rtmp` 白名单内的
 * 值原样写入并 warn，**不丢数据**（这是迁移，协议校验是后台写接口的事）；
 * 同一频道各行同值。
 *
 * `sort` 超过 255（按 `#` 切分的总段数，含空段，同 `MangaStep::parseChapters()`
 * 对 `chapter_from` 总段数的判定方式）或线路数（跳过空段后的实际写入行数）
 * 超过 50 → 记 error 并**跳过整个频道**（`live`/`live_url` 均不写入）。
 *
 * `mac_live` 没有 `letter` 列（19 列已核），不迁不派生。
 */
final class LiveStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    // MangaStep 同理下调默认值：本步骤每个分块要同时持有该分块全部频道的
    // line_rows 明细（供批量写 live_url）与两套账本哈希，比单表步骤更吃
    // 内存，因此单独设默认值（不影响 ArtStep/VodStep 等的默认 500）。
    private const DEFAULT_CHUNK = 500;
    private const MIN_CHUNK     = 1;
    private const MAX_CHUNK     = 2000;

    private const CHANNEL_LEDGER_STEP = 'live_urls';

    private const MAX_SORT  = 255;
    private const MAX_LINES = 50;

    private const PROTOCOL_WHITELIST = ['hls', 'flv', 'rtmp'];

    /** @var array<string, int> v11 live 表字符串列宽。 */
    private const STRING_MAX_LENGTHS = [
        'name' => 255, 'sub' => 255, 'en' => 255, 'pic' => 1024, 'blurb' => 255,
    ];

    private const QUALITY_MAX  = 60;
    private const PROTOCOL_MAX = 10;
    private const URL_MAX      = 1024;

    /** v11 `live` 表全部列（guard 阶段读回目标行时的裁剪列集合）。
     *
     * @var array<int, string>
     */
    private const LIVE_COLUMNS = [
        'id', 'cate_id', 'name', 'sub', 'en', 'pic', 'status', 'is_locked', 'sort', 'level',
        'hits', 'hits_day', 'hits_week', 'hits_month', 'blurb', 'content',
        'hits_at', 'created_at', 'updated_at',
    ];

    private int $chunkSize = self::DEFAULT_CHUNK;

    public function __construct(
        private readonly CacheKey $cacheKey,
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
        return 'live';
    }

    public function precheck(Report $report): void
    {
        $this->guard($report, false);

        // ：与 run() 同一个逐行转换，只是不写库。
        $this->transformChunks($report, null);
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report, true)) {
            return;
        }

        $ledger = new Ledger();

        $this->transformChunks($report, function (array $items, int $chunkIndex) use ($ledger): void {
            $ids              = array_map(static fn (array $item): string => (string) $item['attributes']['id'], $items);
            $fullLedgerHashes = $ledger->tableGetHashes(self::CHANNEL_LEDGER_STEP, $ids);

            $injector = $this->chunkFailureInjector;
            Db::transaction(function () use ($items, $chunkIndex, $ledger, $injector, $fullLedgerHashes): void {
                if ($injector !== null) {
                    $injector($chunkIndex);
                }

                $attrHashes = [];
                $fullHashes = [];
                foreach ($items as $item) {
                    $id   = (string) $item['attributes']['id'];
                    $full = self::computeFullHash($item);

                    $attrHashes[$id] = RowHash::compute($item['attributes']);
                    $fullHashes[$id] = $full;

                    if (($fullLedgerHashes[$id] ?? null) === $full) {
                        continue;
                    }

                    $this->writeOne($item);
                }
                $ledger->tablePutRows($this->name(), $attrHashes);
                $ledger->tablePutRows(self::CHANNEL_LEDGER_STEP, $fullHashes);
            });
        });

        $this->cacheKey->bumpDomain('live');
    }

    /**
     * 按块读源表、逐行 {@see self::transformRow()}、最后汇总报告——`run()` 与 `precheck()` 共用。
     * `$writeChunk` 为 null 时只转换不写库（预检）。
     *
     * @param (\Closure(array<int, array<string, mixed>>, int): void)|null $writeChunk 每块转换结果与块序号（1 起）
     */
    private function transformChunks(Report $report, ?\Closure $writeChunk): void
    {
        $counters   = self::freshCounters();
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
                $item = $this->transformRow($row, $report, $counters);
                if ($item !== null) {
                    $items[] = $item;
                }
            }

            if ($writeChunk !== null) {
                $writeChunk($items, $chunkIndex);
            }

            $cursor = (int) $rows[array_key_last($rows)]['live_id'];
        }

        $this->emitAggregatedReports($report, $counters);
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function computeFullHash(array $item): string
    {
        $hashInput           = $item['attributes'];
        $hashInput['_lines'] = array_map(
            static fn (array $l): array => [$l['sort'], $l['quality'], $l['protocol'], $l['url']],
            $item['line_rows'],
        );

        return RowHash::compute($hashInput);
    }

    // ---- 目标库覆盖保护（同 ArtStep::guard()，仅表名/步骤名不同）----

    /**
     * @param bool $purgeFactory 正式迁移时为 true：目标表只有全新安装的出厂直播行时先清掉
     *                           ；预检为 false，只视同空表
     */
    private function guard(Report $report, bool $purgeFactory): bool
    {
        $ledger      = new Ledger();
        $pageSize    = 2000;
        $sourceTable = 'mac_live';

        $targetNonEmpty = Db::name('live')->count() > 0;
        $ledgerEmpty    = $ledger->tableIsEmpty($this->name());

        if ($targetNonEmpty && $ledgerEmpty) {
            $targetNonEmpty = !($purgeFactory ? LiveFactorySeed::purgeIfPristine() : LiveFactorySeed::isPristine());
        }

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
            $page = Db::name('live')->where('id', '>', $cursor)->order('id', 'asc')->limit($pageSize)->select()->toArray();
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
                'attributes' => array_intersect_key($r, array_flip(self::LIVE_COLUMNS)),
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
        $existing    = $query->name('live')->whereIn('live_id', $ids)->column('live_id');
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
        $existing    = Db::name('live')->whereIn('id', $ids)->column('id');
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

        return $query->name('live')->where('live_id', '>', $afterId)->order('live_id', 'asc')->limit($this->chunkSize)->select()->toArray();
    }

    // ---- 单行转换（纯函数，不接触数据库）----

    /**
     * @param array<string, mixed> $row v10 mac_live 一行
     * @param array<string, mixed> $counters
     *
     * @return array{
     *   attributes: array<string, mixed>,
     *   line_rows: array<int, array{sort:int, quality:string, protocol:string, url:string}>,
     * }|null
     */
    public function transformRow(array $row, Report $report, array &$counters): ?array
    {
        $id = (int) $row['live_id'];

        $lines = $this->parseLines($id, (string) $row['live_url'], (string) $row['live_play_from'], $report);
        if ($lines === null) {
            return null;
        }

        $attributes = [
            'id'         => $id,
            'cate_id'    => (int) $row['cate_id'],
            'status'     => (int) $row['live_status'],
            'is_locked'  => (int) $row['live_lock'],
            'sort'       => (int) $row['live_sort'],
            'level'      => (int) $row['live_level'],
            'hits'       => (int) $row['live_hits'],
            'hits_day'   => (int) $row['live_hits_day'],
            'hits_week'  => (int) $row['live_hits_week'],
            'hits_month' => (int) $row['live_hits_month'],
            'hits_at'    => Convert::unixToDatetime((int) $row['live_time_hits']),
            'created_at' => Convert::unixToDatetime((int) $row['live_time_add']),
            'updated_at' => Convert::unixToDatetime((int) $row['live_time']),
        ];

        $sourceColumnOf = ['name' => 'live_name', 'sub' => 'live_sub', 'en' => 'live_en', 'pic' => 'live_pic', 'blurb' => 'live_blurb'];
        foreach ($sourceColumnOf as $target => $source) {
            $attributes[$target] = self::truncateAndWarn($report, $id, $target, (string) $row[$source], self::STRING_MAX_LENGTHS[$target]);
        }

        $rawContent = (string) $row['live_content'];
        $sanitized  = HtmlSanitizer::purify($rawContent);
        if ($sanitized !== $rawContent) {
            ++$counters['content_sanitized'];
        }
        $attributes['content'] = $sanitized;

        return ['attributes' => $attributes, 'line_rows' => $lines];
    }

    /**
     * `live_url` 解析：按 `#` 切成线路，每条再按 `$` 切成「清晰度$地址」。
     * 空段跳过但不压缩序号（`sort` = 段索引+1）；只有一段（无 `$`）时整段
     * 视为地址、`quality` 写「默认」。`protocol` 取频道级 `live_play_from`。
     * `sort` 总段数超过 255 或实际线路数超过 50 → error，返回 null（整个
     * 频道不写入）。
     *
     * @return array<int, array{sort:int, quality:string, protocol:string, url:string}>|null
     */
    private function parseLines(int $liveId, string $rawUrl, string $rawProtocol, Report $report): ?array
    {
        $segments     = explode('#', $rawUrl);
        $segmentCount = count($segments);
        if ($segmentCount > self::MAX_SORT) {
            $report->error($this->name(), ReportCode::LIVE_URL_SORT_OVERFLOW, 'mac_live', $liveId, sprintf('live_url 按 # 切分的总段数 %d 超过 %d，整个频道不写入', $segmentCount, self::MAX_SORT));

            return null;
        }

        $protocol = trim($rawProtocol);
        if (!in_array($protocol, self::PROTOCOL_WHITELIST, true)) {
            $report->warn($this->name(), ReportCode::LIVE_PROTOCOL_UNKNOWN, 'mac_live', $liveId, "live_play_from='{$protocol}' 不在 hls|flv|rtmp 白名单内，已原样写入，不丢数据");
        }
        if (mb_strlen($protocol) > self::PROTOCOL_MAX) {
            $original = $protocol;
            $protocol = mb_substr($protocol, 0, self::PROTOCOL_MAX);
            $report->warn($this->name(), ReportCode::LIVE_TEXT_TRUNCATED, 'mac_live', $liveId, sprintf("live_play_from 原值 '%s' 超过 v11 列宽 %d，已截断为 '%s'", $original, self::PROTOCOL_MAX, $protocol));
        }

        $lines = [];
        foreach ($segments as $index => $segment) {
            if (V10ListParser::phpEmpty($segment)) {
                continue;
            }

            $sort  = $index + 1;
            $parts = explode('$', $segment, 2);
            if (count($parts) === 1 || V10ListParser::phpEmpty($parts[1] ?? null)) {
                $quality = '默认';
                $url     = $parts[0];
            } else {
                $quality = $parts[0];
                $url     = $parts[1];
            }

            $quality = self::truncateAndWarn($report, $liveId, 'live_url.quality', $quality, self::QUALITY_MAX);
            $url     = self::truncateAndWarn($report, $liveId, 'live_url.url', $url, self::URL_MAX);

            $lines[] = ['sort' => $sort, 'quality' => $quality, 'protocol' => $protocol, 'url' => $url];
        }

        if (count($lines) > self::MAX_LINES) {
            $report->error($this->name(), ReportCode::LIVE_URL_LINES_OVERFLOW, 'mac_live', $liveId, sprintf('live_url 实际线路数 %d 超过 %d，整个频道不写入', count($lines), self::MAX_LINES));

            return null;
        }

        return $lines;
    }

    // ---- 写入（在调用方的分块事务内执行）----

    /**
     * @param array<string, mixed> $item
     */
    private function writeOne(array $item): void
    {
        $attributes = $item['attributes'];

        /** @var \think\db\Query $query */
        $query = Db::name('live');
        $query->duplicate(array_diff(array_keys($attributes), ['id']))->insert($attributes);

        $liveId = (int) $attributes['id'];

        $this->writeLines($liveId, $item['line_rows']);
    }

    /**
     * @param array<int, array{sort:int, quality:string, protocol:string, url:string}> $lineRows
     */
    private function writeLines(int $liveId, array $lineRows): void
    {
        Db::name('live_url')->where('live_id', $liveId)->delete();
        if ($lineRows === []) {
            return;
        }

        $rows = array_map(static fn (array $r): array => [
            'live_id'  => $liveId,
            'sort'     => $r['sort'],
            'quality'  => $r['quality'],
            'protocol' => $r['protocol'],
            'url'      => $r['url'],
        ], $lineRows);

        Db::name('live_url')->insertAll($rows);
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
            $report->info($this->name(), ReportCode::LIVE_CONTENT_SANITIZED, 'mac_live', 0, "共 {$counters['content_sanitized']} 条频道介绍经 HtmlSanitizer 净化后与原值不同");
        }
    }

    // ---- 纯工具函数 ----

    private static function truncateAndWarn(Report $report, int $liveId, string $field, string $value, int $maxLength): string
    {
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        $originalLength = mb_strlen($value);
        $report->warn('live', ReportCode::LIVE_TEXT_TRUNCATED, 'mac_live', $liveId, "{$field} 原长度 {$originalLength} 超过 v11 列宽 {$maxLength}，已截断");

        return mb_substr($value, 0, $maxLength);
    }
}
