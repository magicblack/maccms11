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
use migration\support\V10ListParser;
use think\facade\Db;

/**
 * `mac_vod` → `vod` + 8 张拆分表（`vod_play_source`/`vod_play_url`/
 * `vod_down_source`/`vod_down_url`/`vod_person`/`vod_plot`）+ `tag`/`content_tag`/
 * `class`/`content_class`/`content_relation`（阶段 2E2 v10 影片迁移计划做法
 * 第 2 条）。v10 官方 `mac_vod` AUTO_INCREMENT 十万级，本步骤：
 *
 * - 分块处理（keyset 按 `vod_id` 升序翻页，默认 500 行/块，`--chunk` 可调
 *   1-2000），每块一个事务；
 * - 目标库覆盖保护改用 `migration\support\ChunkedTargetGuard` 的分页 SQL
 *   判定（`migration_ledger` 表后端），不整表载入 PHP 内存；
 * - 保真迁移：不跑 `VodAuditService`/`VodPublishService` 等 v11 业务规则
 *   引擎，字段按「实施修订」91→87 列去向表逐列换算或拆分。
 *
 * 91 列 vs 87 列的偏差、人物分隔符的 v10 源码依据、账本表设计、全部偏离计划
 * 之处见 「实施修订（2E2）」。
 */
final class VodStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 500;
    private const MIN_CHUNK     = 1;
    private const MAX_CHUNK     = 2000;

    private const MAX_SID = 255;

    private const MAX_YEAR = 2155;

    private const ROLE_MAP = ['vod_actor' => 1, 'vod_director' => 2, 'vod_writer' => 3, 'vod_behind' => 4];

    /**
     * 独立审核第五轮 P1-1：v10 `application/common.php:2491` `mac_format_text()`
     * 的实际调用点是 `application/common/model/Collect.php:710-713`（采集入库时，
     * `$allow_space=true`），只对这四列生效——不是文档此前误记的
     * 「输出/展示时格式化」。v10 全代码库里没有任何地方对 `vod_writer`/
     * `vod_behind`/`vod_rel_vod`/`vod_rel_art` 调用过 `mac_format_text()`，
     * 这四列继续只按英文逗号拆分，不做本归一化。
     *
     * @var array<int, string>
     */
    private const MAC_FORMAT_TEXT_COLUMNS = ['vod_actor', 'vod_director', 'vod_tag', 'vod_class'];

    /** v11 `vod` 表字符串列宽（`database/migrations/20260910000004_create_vod_tables.php`）。
     *  用于「文本列超 v11 列宽→截断+警告」的通用处理；未出现在这里的列（json/text/
     *  数值/时间）各自单独处理。
     *
     * @var array<string, int>
     */
    private const STRING_MAX_LENGTHS = [
        'name'         => 255, 'sub' => 255, 'en' => 255, 'audit_remark' => 255,
        'letter'       => 1, 'color' => 6,
        'pic'          => 1024, 'pic_thumb' => 1024, 'pic_slide' => 1024, 'pic_original' => 1024,
        'blurb'        => 255, 'remarks' => 100, 'pubdate' => 100,
        'serial'       => 20, 'tv' => 30, 'weekday' => 30, 'area' => 20, 'lang' => 20,
        'version'      => 30, 'state' => 30, 'author' => 60,
        'tpl'          => 30, 'tpl_play' => 30, 'tpl_down' => 30, 'duration' => 10,
        'jump_url'     => 150,
        'reurl'        => 255, 'pwd' => 10, 'pwd_url' => 255, 'pwd_play' => 10,
        'pwd_play_url' => 255, 'pwd_down' => 10, 'pwd_down_url' => 255,
    ];

    /** 需要 `UrlSchemeGuard::GENERIC_URL_SCHEMES` 校验的裸 url 主表列：v11 列名 => v10 源列名。
     *
     * @var array<string, string>
     */
    private const GENERIC_URL_COLUMNS = [
        'jump_url'     => 'vod_jumpurl',
        'reurl'        => 'vod_reurl',
        'pwd_url'      => 'vod_pwd_url',
        'pwd_play_url' => 'vod_pwd_play_url',
        'pwd_down_url' => 'vod_pwd_down_url',
    ];

    /** v11 `vod` 表全部列（transformRow() 产出的 attributes 键集合，E2-7 用
     *  information_schema 反查比对，这里只用于 guard 阶段读回目标行时裁剪列集合）。
     *
     * @var array<int, string>
     */
    private const VOD_COLUMNS = [
        'id', 'type_id', 'type_id_1', 'group_id', 'name', 'sub', 'en', 'status', 'audit_remark',
        'letter', 'color', 'pic', 'pic_thumb', 'pic_slide', 'pic_original', 'pic_screenshot',
        'blurb', 'remarks', 'pubdate', 'published_at', 'total', 'serial', 'tv', 'weekday', 'area',
        'lang', 'year', 'version', 'state', 'author', 'jump_url', 'tpl', 'tpl_play', 'tpl_down',
        'is_end', 'is_locked', 'level', 'copyright', 'points', 'points_play', 'points_down',
        'hits', 'hits_day', 'hits_week', 'hits_month', 'duration', 'up', 'down', 'score',
        'score_all', 'score_num', 'try_see', 'douban_id', 'douban_score', 'reurl', 'pwd',
        'pwd_url', 'pwd_play', 'pwd_play_url', 'pwd_down', 'pwd_down_url', 'content', 'has_plot',
        'share_count', 'hits_at', 'made_at', 'recycled_at', 'created_at', 'updated_at',
        'seo_title', 'seo_des', 'check_state', 'check_reason', 'check_time',
    ];

    private int $chunkSize = self::DEFAULT_CHUNK;

    public function __construct(
        private readonly CacheKey $cacheKey,
        private readonly TagService $tagService = new TagService(),
        private readonly KlassService $klassService = new KlassService(),
        /**
         * 分块失败注入点（E2-5，仅供测试）：在第几块（1 起）的事务内、写入前调用，
         * 抛异常即可模拟该块失败。生产路径（`StepRegistry::all()`）永远不传这个
         * 参数——不进生产代码路径，只能通过直接 `new VodStep(..., chunkFailureInjector: ...)`
         * 注入，`StepRegistry` 不提供这个入口。
         */
        private readonly ?\Closure $chunkFailureInjector = null,
    ) {
    }

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(self::MIN_CHUNK, min(self::MAX_CHUNK, $chunkSize));
    }

    public function name(): string
    {
        return 'vod';
    }

    public function precheck(Report $report): void
    {
        $this->reportLegacyTables($report);
        $this->guard($report);

        // ：与 run() 同一个逐行转换，只是不写库；分类取「type 步骤跑完后会有的」（目标库此刻可能还是空的）。
        $typePid = array_map(static fn (array $info): int => $info['pid'], PrecheckLookup::typeInfo());
        $this->transformChunks($report, $typePid, $this->loadCodes('player'), $this->loadCodes('downloader'), null);
    }

    /**
     * 预检用：迁移时会写入的影片 id（跳行规则同 {@see self::transformRow()}：只有状态不合法会整部跳过）。
     *
     * @return array<int, int>
     */
    public function plannedIds(): array
    {
        $ids    = [];
        $cursor = 0;
        while (true) {
            /** @var \think\db\Connection $connection */
            $connection = Db::connect('v10');
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            $rows  = $query->name('vod')->field(['vod_id', 'vod_status'])->where('vod_id', '>', $cursor)->order('vod_id', 'asc')->limit($this->chunkSize)->select()->toArray();
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                if (self::writableStatus((int) $row['vod_status'])) {
                    $ids[] = (int) $row['vod_id'];
                }
            }
            $cursor = (int) $rows[array_key_last($rows)]['vod_id'];
        }

        return $ids;
    }

    /** v11 `vod.status` 只认 0-4，超出的整部影片不写入。 */
    public static function writableStatus(int $status): bool
    {
        return $status >= 0 && $status <= 4;
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report)) {
            return;
        }

        $ledger = new Ledger();

        $this->transformChunks($report, $this->loadTypePid(), $this->loadCodes('player'), $this->loadCodes('downloader'), function (array $items, int $chunkIndex) use ($ledger): void {
            foreach ($items as $i => $item) {
                $items[$i]['tag_ids']   = $this->tagService->resolveIds($item['tag_names']);
                $items[$i]['class_ids'] = $this->klassService->resolveIds(1, $item['class_names']);
            }

            // 幂等细节（独立复核发现）：主表本身用 `ON DUPLICATE KEY UPDATE`
            // 天然幂等，但拆分表（vod_play_source/vod_play_url/vod_person/
            // vod_plot/content_relation）是「按 vod_id 先删后插」，这些表都用
            // 自增主键——哪怕本次源数据与上次完全一样，只要重新 delete+insert
            // 一遍，自增 id 就会变成新的值，导致 `CHECKSUM TABLE` 在语义未变
            // 的重跑之间也会漂移（E2-3/E2-5 都要求 CHECKSUM 前后一致）。这里
            // 用账本已记录的哈希提前判断「这一行内容跟上次成功迁移时完全一样」，
            // 一样就整行跳过（主表 + 全部拆分表都不碰），保留原有自增 id；
            // 只有新行或内容真的变了才走 writeOne()。guard() 已经在前面挡住了
            // 「目标行被站长动过」的情况，这里比较的是「与账本记录的上次迁移
            // 结果一致」，语义上互不冲突。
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
        });

        $this->tagService->recount();
        $this->klassService->recount();
        $this->cacheKey->bumpDomain('vod');
        $this->cacheKey->bumpDomain('tag');
    }

    /**
     * 按块读源表、逐行 {@see self::transformRow()}、最后汇总报告——`run()` 与 `precheck()` 共用，
     * 两边的行级校验因此不会漂移。`$writeChunk` 为 null 时只转换不写库（预检）。
     *
     * @param array<int, int>     $typePid
     * @param array<string, bool> $playerCodes
     * @param array<string, bool> $downloaderCodes
     * @param (\Closure(array<int, array<string, mixed>>, int): void)|null $writeChunk 每块转换结果与块序号（1 起）
     */
    private function transformChunks(Report $report, array $typePid, array $playerCodes, array $downloaderCodes, ?\Closure $writeChunk): void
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
                $item = $this->transformRow($row, $typePid, $playerCodes, $downloaderCodes, $report, $counters);
                if ($item !== null) {
                    $items[] = $item;
                }
            }

            if ($writeChunk !== null) {
                $writeChunk($items, $chunkIndex);
            }

            $cursor = (int) $rows[array_key_last($rows)]['vod_id'];
        }

        $this->emitAggregatedReports($report, $counters);
    }

    // ---- 目标库覆盖保护（分页 SQL 版，见 ChunkedTargetGuard 类文档）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $pageSize    = 2000;
        $sourceTable = 'mac_vod';

        $targetNonEmpty = Db::name('vod')->count() > 0;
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
            $page = Db::name('vod')->where('id', '>', $cursor)->order('id', 'asc')->limit($pageSize)->select()->toArray();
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
                'attributes' => array_intersect_key($r, array_flip(self::VOD_COLUMNS)),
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
     * @return array<int, bool> vod_id => 源库是否仍存在（PHP 会把纯数字字符串键自动转成 int 键，这里如实标注）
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
        $existing    = $query->name('vod')->whereIn('vod_id', $ids)->column('vod_id');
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
     * @return array<int, bool> id => 目标表是否仍存在（同上，PHP 自动把数字字符串键转成 int 键）
     */
    private function targetExistsForIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var array<int, int|string> $existing */
        $existing    = Db::name('vod')->whereIn('id', $ids)->column('id');
        $existingSet = array_flip(array_map('intval', $existing));

        $result = [];
        foreach ($ids as $id) {
            $result[(string) $id] = isset($existingSet[$id]);
        }

        return $result;
    }

    /**
     * 映射文档第七章第 8 类：不迁移的表，precheck 报残留行数（info）。本步骤
     * 顺带覆盖 `mac_vod_repeat`/`mac_vod_search`（与 `mac_vod` 同属影片模块，
     * 未在 `mac_tmpart`/`mac_tmpmanga` 之列，那两张由 art/manga 迁移批次自己
     * 的步骤覆盖）。
     */
    private function reportLegacyTables(Report $report): void
    {
        foreach (['mac_vod_repeat', 'mac_vod_search'] as $table) {
            /** @var \think\db\Connection $connection */
            $connection = Db::connect('v10');
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();

            try {
                $count = (int) $query->table($table)->count();
            } catch (\Throwable) {
                // 表不存在（如夹具库未建这两张表）时不报告，不是本步骤要判定失败的场景。
                continue;
            }

            $report->info($this->name(), ReportCode::TABLE_NOT_MIGRATED, $table, 0, "{$table} 不迁移（查重临时表/搜索缓存），残留 {$count} 行");
        }
    }

    // ---- 源库分块读取 ----

    /** @return array<int, array<string, mixed>> */
    private function fetchSourceChunk(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query->name('vod')->where('vod_id', '>', $afterId)->order('vod_id', 'asc')->limit($this->chunkSize)->select()->toArray();
    }

    /** @return array<int, int> id => pid */
    private function loadTypePid(): array
    {
        /** @var \think\db\Query $query */
        $query = Db::name('type');
        /** @var array<int, int> $rows */
        $rows = $query->column('pid', 'id');

        $result = [];
        foreach ($rows as $id => $pid) {
            $result[(int) $id] = (int) $pid;
        }

        return $result;
    }

    /** @return array<string, bool> code => true */
    private function loadCodes(string $table): array
    {
        /** @var \think\db\Query $query */
        $query = Db::name($table);
        /** @var array<int, string> $codes */
        $codes = $query->column('code');

        $result = [];
        foreach ($codes as $code) {
            $result[(string) $code] = true;
        }

        return $result;
    }

    // ---- 单行转换（纯函数，不接触数据库；tag_ids/class_ids 由调用方在事务外补上）----

    /**
     * @param array<string, mixed> $row v10 mac_vod 一行（87 列）
     * @param array<int, int>      $typePid 目标 type 表 id => pid
     * @param array<string, bool>  $playerCodes 目标 player 表 code 集合（空=未迁移，跳过未知 flag 检查）
     * @param array<string, bool>  $downloaderCodes 目标 downloader 表 code 集合，同上
     * @param array<string, mixed> $counters 聚合计数器（freshCounters() 的结构），按引用累加
     *
     * @return array{
     *   attributes: array<string, mixed>,
     *   play_lines: array<int, array{sid:int, flag:string, server:string, note:string, episodes: array<int, array{nid:int, name:string, url:string}>}>,
     *   down_lines: array<int, array{sid:int, flag:string, server:string, note:string, episodes: array<int, array{nid:int, name:string, url:string}>}>,
     *   persons: array<int, array{role:int, name:string, sort:int}>,
     *   plots: array<int, array{nid:int, name:string, detail:string}>,
     *   tag_names: array<int, string>,
     *   class_names: array<int, string>,
     *   relations: array<int, array{dst_mid:int, dst_name:string, sort:int}>,
     * }|null
     */
    public function transformRow(array $row, array $typePid, array $playerCodes, array $downloaderCodes, Report $report, array &$counters): ?array
    {
        $id = (int) $row['vod_id'];

        $status = (int) $row['vod_status'];
        if (!self::writableStatus($status)) {
            $report->error($this->name(), ReportCode::VOD_STATUS_INVALID, 'mac_vod', $id, "vod_status={$status} 不在 0-4 范围内，已跳过、不写入");

            return null;
        }

        $typeId = (int) $row['type_id'];
        if (!array_key_exists($typeId, $typePid)) {
            $report->warn($this->name(), ReportCode::VOD_TYPE_ORPHAN, 'mac_vod', $id, "type_id={$typeId} 在目标 type 表不存在，已照写");
            $typeId1 = 0;
        } else {
            $typeId1 = $typePid[$typeId];
        }

        $attributes = [
            'id'           => $id,
            'type_id'      => $typeId,
            'type_id_1'    => $typeId1,
            'group_id'     => (int) $row['group_id'],
            'status'       => $status,
            'total'        => (int) $row['vod_total'],
            'is_end'       => (int) $row['vod_isend'],
            'is_locked'    => (int) $row['vod_lock'],
            'level'        => (int) $row['vod_level'],
            'copyright'    => (int) $row['vod_copyright'],
            'points'       => (int) $row['vod_points'],
            'points_play'  => (int) $row['vod_points_play'],
            'points_down'  => (int) $row['vod_points_down'],
            'hits'         => (int) $row['vod_hits'],
            'hits_day'     => (int) $row['vod_hits_day'],
            'hits_week'    => (int) $row['vod_hits_week'],
            'hits_month'   => (int) $row['vod_hits_month'],
            'up'           => (int) $row['vod_up'],
            'down'         => (int) $row['vod_down'],
            'score'        => (string) $row['vod_score'],
            'score_all'    => (int) $row['vod_score_all'],
            'score_num'    => (int) $row['vod_score_num'],
            'try_see'      => (int) $row['vod_trysee'],
            'douban_id'    => (int) $row['vod_douban_id'],
            'douban_score' => (string) $row['vod_douban_score'],
            'has_plot'     => (int) $row['vod_plot'],
            'share_count'  => (int) $row['vod_share_count'],
            'hits_at'      => Convert::unixToDatetime((int) $row['vod_time_hits']),
            'made_at'      => Convert::unixToDatetime((int) $row['vod_time_make']),
            'recycled_at'  => Convert::unixToDatetime((int) $row['vod_recycle_time']),
            'created_at'   => Convert::unixToDatetime((int) $row['vod_time_add']),
            'updated_at'   => Convert::unixToDatetime((int) $row['vod_time']),
            'published_at' => Convert::unixToDatetime((int) $row['vod_publish_time']),
            // ：v10 资源检测列（v10 升级脚本才补，旧站点源表没有时取默认值）
            'check_state'  => (int) ($row['vod_check_state'] ?? 0),
            'check_reason' => (string) ($row['vod_check_reason'] ?? ''),
            'check_time'   => (int) ($row['vod_check_time'] ?? 0),
        ];

        // 单行文本列：直传，超 v11 列宽的截断+warn（v10/v11 绝大多数列同宽，
        // 结构性不可达，见「实施修订」；仍统一走这条通用路径防止漏查）。
        $sourceColumnOf = [
            'name'    => 'vod_name', 'sub' => 'vod_sub', 'en' => 'vod_en', 'audit_remark' => 'vod_audit_remark',
            'letter'  => 'vod_letter', 'color' => 'vod_color',
            'pic'     => 'vod_pic', 'pic_thumb' => 'vod_pic_thumb', 'pic_slide' => 'vod_pic_slide', 'pic_original' => 'vod_pic_original',
            'blurb'   => 'vod_blurb', 'remarks' => 'vod_remarks', 'pubdate' => 'vod_pubdate',
            'serial'  => 'vod_serial', 'tv' => 'vod_tv', 'weekday' => 'vod_weekday', 'area' => 'vod_area', 'lang' => 'vod_lang',
            'version' => 'vod_version', 'state' => 'vod_state', 'author' => 'vod_author',
            'tpl'     => 'vod_tpl', 'tpl_play' => 'vod_tpl_play', 'tpl_down' => 'vod_tpl_down', 'duration' => 'vod_duration',
            'pwd'     => 'vod_pwd', 'pwd_play' => 'vod_pwd_play', 'pwd_down' => 'vod_pwd_down',
        ];
        foreach ($sourceColumnOf as $target => $source) {
            $attributes[$target] = self::truncateAndWarn($report, $id, $target, (string) $row[$source], self::STRING_MAX_LENGTHS[$target]);
        }
        // ：v10 的图片同步失败标记（#err / #errYYYY-MM-DD）不进 v11 内容字段，失败态由 image_err_marker 步骤登记。
        $attributes['pic'] = ImageErrMarker::strip((string) ($attributes['pic'] ?? ''));

        // 通用裸 url 列：协议白名单，不合规置空（+ 列宽截断，与其它文本列同一路径）。
        foreach (self::GENERIC_URL_COLUMNS as $target => $source) {
            $value = self::truncateAndWarn($report, $id, $target, (string) $row[$source], self::STRING_MAX_LENGTHS[$target]);
            if ($value !== '' && !UrlSchemeGuard::isAllowedScheme($value, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
                $report->warn($this->name(), ReportCode::VOD_URL_SCHEME_REJECTED, 'mac_vod', $id, "{$target} 协议不合规，原值前 100 字符：" . mb_substr($value, 0, 100) . '，已置空');
                $value = '';
            }
            $attributes[$target] = $value;
        }

        // year：非纯数字或越界（>2155，负数天然不满足 ctype_digit）→ 0 + warn；
        // 空字符串视为「未填」，不算脏数据，静默按 0 处理（见「实施修订」的口径澄清）。
        $rawYear = trim((string) $row['vod_year']);
        if ($rawYear === '') {
            $attributes['year'] = 0;
        } elseif (ctype_digit($rawYear) && (int) $rawYear <= self::MAX_YEAR) {
            $attributes['year'] = (int) $rawYear;
        } else {
            $report->warn($this->name(), ReportCode::VOD_YEAR_INVALID, 'mac_vod', $id, "vod_year='{$row['vod_year']}' 非法（非纯数字或超出 0-2155），已置 0");
            $attributes['year'] = 0;
        }

        // content：HtmlSanitizer 净化，变化只汇总计数不逐条。
        $rawContent = (string) $row['vod_content'];
        $sanitized  = HtmlSanitizer::purify($rawContent);
        if ($sanitized !== $rawContent) {
            ++$counters['content_sanitized'];
        }
        $attributes['content'] = $sanitized;

        // pic_screenshot：`#` 分集、`$` 分名称/地址（mac_screenshot_list，
        // common.php:2205），有名称的项存 `{name, url}`、其余存地址字符串。
        $screenshots                  = V10ListParser::parseScreenshots((string) $row['vod_pic_screenshot']);
        $attributes['pic_screenshot'] = $screenshots === [] ? null : json_encode($screenshots, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // 播放/下载线路（common.php:2629 mac_play_list、2717 mac_play_list_one）。
        $playLines = $this->parseSourceLines(
            $id,
            (string) $row['vod_play_from'],
            (string) $row['vod_play_server'],
            (string) $row['vod_play_note'],
            (string) $row['vod_play_url'],
            $playerCodes,
            'play',
            $report,
            $counters,
        );
        $downLines = $this->parseSourceLines(
            $id,
            (string) $row['vod_down_from'],
            (string) $row['vod_down_server'],
            (string) $row['vod_down_note'],
            (string) $row['vod_down_url'],
            $downloaderCodes,
            'down',
            $report,
            $counters,
        );

        // 人物：vod_actor/director/writer/behind 逗号串。其中 vod_actor/
        // vod_director 在 v10 采集入库时会先过一遍 mac_format_text()
        // （common.php:2491，调用点 common/model/Collect.php:710-711），把
        // `/`、全角逗号、`|`、`、`、连续两三个英文逗号都归一化成单个英文逗号；
        // 迁移前先按同一 finder 顺序做同样的归一化再拆分，这样没有走过采集
        // 入口（如手工改库）的数据里残留的这些分隔符也能被正确拆开。
        // vod_writer/vod_behind 在 v10 全代码库里没有被 mac_format_text()
        // 处理过，仍然只按英文逗号拆分（见 MAC_FORMAT_TEXT_COLUMNS 类常量文档）。
        // $separatorNormalized 汇总到 counters['list_separator_normalized']，
        // 供真实数据预检时评估这条归一化规则的实际影响面（独立审核第五轮 P1-1）。
        $separatorNormalized = false;
        $persons             = [];
        foreach (self::ROLE_MAP as $sourceCol => $role) {
            $raw = (string) $row[$sourceCol];
            if (in_array($sourceCol, self::MAC_FORMAT_TEXT_COLUMNS, true)) {
                $normalized = self::normalizeMacFormatText($raw);
                if ($normalized !== $raw) {
                    $separatorNormalized = true;
                }
                $raw = $normalized;
            }

            $seen = [];
            $sort = 1;
            foreach (self::splitByComma($raw) as $name) {
                if (isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                $name        = self::truncateAndWarn($report, $id, 'vod_person.name', $name, 100);
                $persons[]   = ['role' => $role, 'name' => $name, 'sort' => $sort++];
            }
        }
        $counters['person_unlinked'] += count($persons);

        // 剧情：$$$ 分隔，以 name 段数为准（common.php:2603 mac_plot_list）。
        $plotNames   = V10ListParser::splitTriple((string) $row['vod_plot_name']);
        $plotDetails = V10ListParser::splitTriple((string) $row['vod_plot_detail']);
        if (count($plotNames) !== count($plotDetails)) {
            $report->warn($this->name(), ReportCode::VOD_PLOT_SEGMENTS_MISMATCH, 'mac_vod', $id, sprintf('vod_plot_name 段数 %d 与 vod_plot_detail 段数 %d 不一致，以 name 段数为准', count($plotNames), count($plotDetails)));
        }
        $plots = [];
        foreach ($plotNames as $index => $name) {
            $plots[] = [
                'nid'    => $index + 1,
                'name'   => self::truncateAndWarn($report, $id, 'vod_plot.name', $name, 255),
                'detail' => $plotDetails[$index] ?? '',
            ];
        }

        // 标签/扩展分类：逗号串，交给 TagService/KlassService（与 VodService
        // 同一入口，分隔与规范化以这两个服务为准）。v10 采集入库同样对这两列
        // 调用过 mac_format_text()（Collect.php:712-713），归一化口径与上面
        // 人物字段一致。
        $rawTag          = (string) $row['vod_tag'];
        $rawClass        = (string) $row['vod_class'];
        $normalizedTag   = self::normalizeMacFormatText($rawTag);
        $normalizedClass = self::normalizeMacFormatText($rawClass);
        if ($normalizedTag !== $rawTag || $normalizedClass !== $rawClass) {
            $separatorNormalized = true;
        }
        $tagNames   = self::splitByComma($normalizedTag);
        $classNames = self::splitByComma($normalizedClass);
        if ($separatorNormalized) {
            ++$counters['list_separator_normalized'];
        }

        // 关联内容：逗号分隔的名称串，本阶段一律 dst_id=0（art 未迁移/vod 名称不唯一）。
        $relations = [];
        foreach (['vod_rel_vod' => 1, 'vod_rel_art' => 2] as $sourceCol => $dstMid) {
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
        // 对应字段，迁移一律置空串（与迁移类 `20260920000802_...` 的列默认值
        // 一致），后续由站长/AI 建议采纳填充，不属于 v10 迁移范围。
        $attributes['seo_title'] = '';
        $attributes['seo_des']   = '';

        return [
            'attributes'  => $attributes,
            'play_lines'  => $playLines,
            'down_lines'  => $downLines,
            'persons'     => $persons,
            'plots'       => $plots,
            'tag_names'   => $tagNames,
            'class_names' => $classNames,
            'relations'   => $relations,
        ];
    }

    /**
     * @param array<string, bool>  $dictCodes
     * @param array<string, mixed> $counters
     *
     * @return array<int, array{sid:int, flag:string, server:string, note:string, episodes: array<int, array{nid:int, name:string, url:string}>}>
     */
    private function parseSourceLines(int $vodId, string $fromRaw, string $serverRaw, string $noteRaw, string $urlRaw, array $dictCodes, string $kind, Report $report, array &$counters): array
    {
        $fromList   = V10ListParser::splitTriple($fromRaw);
        $serverList = V10ListParser::splitTriple($serverRaw);
        $noteList   = V10ListParser::splitTriple($noteRaw);
        $urlList    = V10ListParser::splitTriple($urlRaw);

        $counts = ['from' => count($fromList), 'server' => count($serverList), 'note' => count($noteList), 'url' => count($urlList)];
        // ：采集入库的影片 server/note 常为空串（v10 `mac_play_list()` 取不到就是空串，展示正常），空的这两段不参与比较。
        $compared = array_filter($counts, static fn (int $count, string $part): bool => $count > 0 || in_array($part, ['from', 'url'], true), ARRAY_FILTER_USE_BOTH);
        if (count(array_unique($compared)) > 1) {
            $report->warn($this->name(), ReportCode::VOD_SOURCE_SEGMENTS_MISMATCH, 'mac_vod', $vodId, sprintf('%s 四段长度不一致：from=%d server=%d note=%d url=%d', $kind, $counts['from'], $counts['server'], $counts['note'], $counts['url']));
        }

        $lineCount = max($counts['from'], $counts['url']);
        if ($lineCount > self::MAX_SID) {
            $report->warn($this->name(), ReportCode::VOD_SOURCE_OVERFLOW, 'mac_vod', $vodId, sprintf('%s 线路数 %d 超出 255，超出部分已丢弃', $kind, $lineCount));
            $lineCount = self::MAX_SID;
        }

        $lines = [];
        for ($i = 0; $i < $lineCount; ++$i) {
            $sid  = $i + 1;
            $from = $fromList[$i] ?? '';

            $flagEmpty = V10ListParser::phpEmpty($from);
            if ($flagEmpty) {
                $report->warn($this->name(), ReportCode::VOD_SOURCE_FLAG_EMPTY, 'mac_vod', $vodId, sprintf('%s 第 %d 条线路 from 段为空/缺失，flag 已置为空串', $kind, $sid));
            }
            $flag = $flagEmpty ? '' : self::normalizeCode($from);

            if ($flag !== '' && $dictCodes !== [] && !isset($dictCodes[$flag])) {
                $key                             = $kind . ':' . $flag;
                $counters['unknown_flags'][$key] = ($counters['unknown_flags'][$key] ?? 0) + 1;
            }

            $server = self::truncateAndWarn($report, $vodId, 'vod_play_source.server', (string) ($serverList[$i] ?? ''), 30);
            $note   = self::truncateAndWarn($report, $vodId, 'vod_play_source.note', (string) ($noteList[$i] ?? ''), 255);

            $urlOne   = $urlList[$i] ?? null;
            $episodes = $urlOne === null ? [] : V10ListParser::parseEpisodes($vodId, $urlOne, $flag, $kind, $report, $counters);

            $allowedSchemes = $kind === 'play' ? UrlSchemeGuard::PLAY_URL_SCHEMES : UrlSchemeGuard::DOWN_URL_SCHEMES;
            foreach ($episodes as &$episode) {
                if ($episode['url'] !== '' && !UrlSchemeGuard::isAllowedScheme($episode['url'], $allowedSchemes)) {
                    $report->warn($this->name(), ReportCode::VOD_URL_SCHEME_REJECTED, 'mac_vod', $vodId, sprintf('%s 第 %d 条线路第 %d 集地址协议不合规，原值前 100 字符：%s，已置空', $kind, $sid, $episode['nid'], mb_substr($episode['url'], 0, 100)));
                    $episode['url'] = '';
                }
                $episode['name'] = self::truncateAndWarn($report, $vodId, 'vod_play_url.name', $episode['name'], 100);
            }
            unset($episode);

            $lines[] = ['sid' => $sid, 'flag' => $flag, 'server' => $server, 'note' => $note, 'episodes' => $episodes];
        }

        return $lines;
    }

    // ---- 写入（在调用方的分块事务内执行）----

    /**
     * @param array<string, mixed> $item transformRow() 的返回值，外加 tag_ids/class_ids
     */
    private function writeOne(array $item): void
    {
        $attributes = $item['attributes'];

        /** @var \think\db\Query $query */
        $query = Db::name('vod');
        $query->duplicate(array_diff(array_keys($attributes), ['id']))->insert($attributes);

        $vodId = (int) $attributes['id'];

        $this->writeSourceLines($vodId, 'vod_play_source', 'vod_play_url', $item['play_lines']);
        $this->writeSourceLines($vodId, 'vod_down_source', 'vod_down_url', $item['down_lines']);
        $this->writePersons($vodId, $item['persons']);
        $this->writePlots($vodId, $item['plots']);
        $this->writeRelations($vodId, $item['relations']);

        $this->tagService->attachIds(1, $vodId, $item['tag_ids']);
        $this->klassService->attachIds(1, $vodId, $item['class_ids']);
    }

    /**
     * @param array<int, array{sid:int, flag:string, server:string, note:string, episodes: array<int, array{nid:int, name:string, url:string}>}> $lines
     */
    private function writeSourceLines(int $vodId, string $sourceTable, string $urlTable, array $lines): void
    {
        Db::name($urlTable)->where('vod_id', $vodId)->delete();
        Db::name($sourceTable)->where('vod_id', $vodId)->delete();

        // 分集地址改成整部影片攒一批、最后一次 insertAll()（原来是每集单独一次
        // insert()，v10 官方库量级下单部影片可能有几十上百集，20000 部规模的
        // 内存单测实测逐条 insert() 使 E2-6 整条用例耗时 576s——实测过
        // insertAll() 只在「行多×列多」（如 87 列的 vod 主表）时才有严重非线性
        // 开销，`vod_play_url`/`vod_down_url` 只有 6 列，90 行一批 insertAll()
        // 反而比等量单条 insert() 更快且无异常增长，故这里安全地批量化，语义
        // （写入的行与顺序）不变。`vod_play_source`/`vod_down_source` 行数很少
        // （≤255 条，通常个位数），且需要 insertGetId() 拿自增 id 供上面
        // urlRows 引用，维持逐行写入。
        $urlRows = [];
        foreach ($lines as $line) {
            $sourceId = Db::name($sourceTable)->insertGetId([
                'vod_id'      => $vodId,
                'sid'         => $line['sid'],
                'flag'        => $line['flag'],
                'server'      => $line['server'],
                'note'        => $line['note'],
                'episode_num' => count($line['episodes']),
            ]);

            foreach ($line['episodes'] as $episode) {
                $urlRows[] = [
                    'vod_id'    => $vodId,
                    'source_id' => $sourceId,
                    'sid'       => $line['sid'],
                    'nid'       => $episode['nid'],
                    'name'      => $episode['name'],
                    'url'       => $episode['url'],
                ];
            }
        }

        if ($urlRows !== []) {
            Db::name($urlTable)->insertAll($urlRows);
        }
    }

    /**
     * @param array<int, array{role:int, name:string, sort:int}> $persons
     */
    private function writePersons(int $vodId, array $persons): void
    {
        Db::name('vod_person')->where('vod_id', $vodId)->delete();

        foreach ($persons as $person) {
            Db::name('vod_person')->insert([
                'vod_id'   => $vodId,
                'role'     => $person['role'],
                'actor_id' => 0,
                'name'     => $person['name'],
                'sort'     => $person['sort'],
            ]);
        }
    }

    /**
     * @param array<int, array{nid:int, name:string, detail:string}> $plots
     */
    private function writePlots(int $vodId, array $plots): void
    {
        Db::name('vod_plot')->where('vod_id', $vodId)->delete();

        foreach ($plots as $plot) {
            Db::name('vod_plot')->insert([
                'vod_id' => $vodId,
                'nid'    => $plot['nid'],
                'name'   => $plot['name'],
                'detail' => $plot['detail'],
            ]);
        }
    }

    /**
     * @param array<int, array{dst_mid:int, dst_name:string, sort:int}> $relations
     */
    private function writeRelations(int $vodId, array $relations): void
    {
        Db::name('content_relation')->where('src_mid', 1)->where('src_id', $vodId)->delete();

        foreach ($relations as $relation) {
            Db::name('content_relation')->insert([
                'src_mid'  => 1,
                'src_id'   => $vodId,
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
            'content_sanitized'         => 0,
            'episode_from_override'     => 0,
            'person_unlinked'           => 0,
            'relation_unlinked'         => 0,
            'list_separator_normalized' => 0,
            'unknown_flags'             => [],
        ];
    }

    /**
     * @param array<string, mixed> $counters
     */
    private function emitAggregatedReports(Report $report, array $counters): void
    {
        if ($counters['content_sanitized'] > 0) {
            $report->info($this->name(), ReportCode::VOD_CONTENT_SANITIZED, 'mac_vod', 0, "共 {$counters['content_sanitized']} 部影片的 content 经 HtmlSanitizer 净化后与原值不同");
        }
        if ($counters['episode_from_override'] > 0) {
            $report->info($this->name(), ReportCode::VOD_EPISODE_FROM_OVERRIDE, 'mac_vod', 0, "共 {$counters['episode_from_override']} 集的第三段 from 与所属线路 flag 不同（逐集覆盖播放器，v11 无此字段，未落库）");
        }
        if ($counters['person_unlinked'] > 0) {
            $report->info($this->name(), ReportCode::VOD_PERSON_UNLINKED, 'mac_vod', 0, "共 {$counters['person_unlinked']} 条人物关联 actor_id=0（actor 表本阶段未迁移，重新关联留给 actor 迁移阶段）");
        }
        if ($counters['relation_unlinked'] > 0) {
            $report->info($this->name(), ReportCode::VOD_RELATION_UNLINKED, 'mac_vod', 0, "共 {$counters['relation_unlinked']} 条关联内容 dst_id=0（art 未迁移/vod 名称不唯一，重新关联另立计划）");
        }
        if ($counters['list_separator_normalized'] > 0) {
            $report->info($this->name(), ReportCode::VOD_LIST_SEPARATOR_NORMALIZED, 'mac_vod', 0, "共 {$counters['list_separator_normalized']} 部影片的 vod_actor/vod_director/vod_tag/vod_class 命中 v10 mac_format_text() 分隔符集合（/、，、|、、、,,、,,,）并归一化为英文逗号，供真实数据预检评估影响面");
        }
        /** @var array<string, int> $unknownFlags */
        $unknownFlags = $counters['unknown_flags'];
        foreach ($unknownFlags as $key => $count) {
            [$kind, $flag] = explode(':', $key, 2);
            $dict          = $kind === 'play' ? 'player' : 'downloader';
            $report->warn($this->name(), ReportCode::VOD_SOURCE_FLAG_UNKNOWN, 'mac_vod', 0, "flag='{$flag}' 不在目标 {$dict} 表中，出现 {$count} 次");
        }
    }

    // ---- 纯工具函数 ----

    /** @return array<int, string> */
    private static function splitByComma(string $raw): array
    {
        $parts = array_map('trim', explode(',', $raw));

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    /**
     * v10 `mac_format_text($str, true)` 的等价实现（见 MAC_FORMAT_TEXT_COLUMNS
     * 类常量文档）：按 v10 源码同一 finder 顺序（`str_replace` 对数组 search
     * 逐个顺序替换，不是同时替换）把 `/`、全角逗号、`|`、`、`、连续两个/三个
     * 英文逗号都归一化成单个英文逗号。`$allow_space=true` 的调用口径下不含
     * 空格，这里同样不处理空格。
     */
    private static function normalizeMacFormatText(string $raw): string
    {
        return str_replace(['/', '，', '|', '、', ',,', ',,,'], ',', $raw);
    }

    /**
     * `player`/`play_server`/`downloader` 的 code 规范化（2A/2E1 同一口径）：
     * 纯数字自动追加 `_`。这里不再重复 `^[A-Za-z0-9_-]{1,30}$` 的合规性校验——
     * v10 的 `vod_play_from` 段本来就是任意文本，校验只在 2E1 字典步骤生效；
     * 这里只保证格式上能与字典里写入的 code 对齐比较。
     */
    private static function normalizeCode(string $raw): string
    {
        $code = trim($raw);

        return ctype_digit($code) ? $code . '_' : $code;
    }

    /**
     * 单行文本超过 `$maxLength` 字符时按字符截断并报 `vod_text_truncated`
     * （warn，detail 带字段名与原长度）。
     */
    private static function truncateAndWarn(Report $report, int $vodId, string $field, string $value, int $maxLength): string
    {
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        $originalLength = mb_strlen($value);
        $report->warn('vod', ReportCode::VOD_TEXT_TRUNCATED, 'mac_vod', $vodId, "{$field} 原长度 {$originalLength} 超过 v11 列宽 {$maxLength}，已截断");

        return mb_substr($value, 0, $maxLength);
    }
}
