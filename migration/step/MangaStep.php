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
 * `mac_manga` → `manga` + `manga_chapter` + `content_tag`/`content_class`/
 * `content_relation`（阶段 3D「v10 文章与漫画迁移」计划做法第 2/4 条）。
 * 公共口径与 `ArtStep`/`VodStep` 一致；章节随 `manga` 行在同一块事务内写入，
 * 不单设步骤。
 *
 * 章节解析复刻 v10 `mac_manga_list()` + `mac_play_list_one()`
 * （application/common.php:2740/2717）：`manga_chapter_from`/`manga_chapter_url`
 * 各自 `$$$` 拆分为「来源」，以 from 段驱动（`sid` = 下标+1），来源内用
 * `V10ListParser::parseEpisodes()` 按 `#`/`$` 解析出章节，章节地址按英文
 * 逗号拆成 `pages`（依据 v10 `application/api/controller/Manga.php:173`
 * `explode(',', $ep['url'])`）。3B 审核遗留的「来源名规范化」（占位名/特殊
 * 字符替换/截断/去重）在这里统一处理，保证迁入数据能被 3B 的
 * `MangaService` 写路径原样接受。
 */
final class MangaStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    // D5 性能实测：chunk=500 时 2000 部×2 来源×50 章×20 图的内存峰值
    // 230MB，距 256MB 上限只剩约 26MB 余量（约 90%）；真实 v10 长期运营的
    // 漫画站常见单部数百章，密度乘 2~3 倍就会撞顶。MangaStep 每个分块要
    // 同时持有该分块全部漫画的 chapter_rows 明细（供批量写 manga_chapter）
    // 与两套账本哈希，比 Vod/Art 更吃内存，因此单独下调默认值（这是
    // MangaStep 自己的 private const，与 VodStep/ArtStep 各自独立、互不
    // 引用，下调不影响 2E2 的 88MB vod 基线与本阶段的 24MB art 基线）。
    // 站长仍可用 --chunk 进一步调整（区间 1-2000）。
    private const DEFAULT_CHUNK = 200;
    private const MIN_CHUNK     = 1;
    private const MAX_CHUNK     = 2000;

    private const MID = 12;

    /**
     * `Ledger` 表后端第二命名空间，只给 `computeFullHash()` 的"跳过重写"判断
     * 用（见该方法类文档），`guard()` 从不读写这个 step 名，与主命名空间
     * `self::name()`（`manga`）完全隔离。
     */
    private const CHAPTER_LEDGER_STEP = 'manga_chapters';

    private const MAX_SID               = 255;
    private const MAX_NID               = 65535;
    private const MAX_PAGES_PER_CHAPTER = 2000;
    private const SOURCE_NAME_MAX       = 30;
    private const CHAPTER_NAME_MAX      = 255;
    private const CHAPTER_FROM_MAX      = 255;

    /** @var array<string, int> v11 manga 表字符串列宽。 */
    private const STRING_MAX_LENGTHS = [
        'name'        => 255, 'sub' => 255, 'en' => 255, 'letter' => 1, 'color' => 6,
        'source_name' => 30, 'author' => 255,
        'pic'         => 1024, 'pic_thumb' => 1024, 'pic_slide' => 1024,
        'blurb'       => 255, 'remarks' => 100, 'tpl' => 30,
        'pwd'         => 10, 'pwd_url' => 255, 'jump_url' => 150,
        'serial'      => 20, 'copyright_info' => 255,
    ];

    /** 需要 `UrlSchemeGuard::GENERIC_URL_SCHEMES` 校验的裸 url 主表列：v11 列名 => v10 源列名。
     *
     * @var array<string, string>
     */
    private const GENERIC_URL_COLUMNS = [
        'jump_url' => 'manga_jumpurl',
        'pwd_url'  => 'manga_pwd_url',
    ];

    /** v11 `manga` 表全部列（guard 阶段读回目标行时的裁剪列集合）。
     *
     * @var array<int, string>
     */
    private const MANGA_COLUMNS = [
        'id', 'type_id', 'type_id_1', 'group_id', 'name', 'sub', 'en', 'status',
        'letter', 'color', 'source_name', 'author', 'pic', 'pic_thumb', 'pic_slide',
        'pic_screenshot', 'blurb', 'remarks', 'jump_url', 'tpl', 'level', 'is_locked',
        'points', 'points_detail', 'up', 'down', 'hits', 'hits_day', 'hits_week',
        'hits_month', 'score', 'score_all', 'score_num', 'pwd', 'pwd_url', 'content',
        'serial', 'total', 'chapter_from', 'age_rating', 'orientation', 'is_vip',
        'copyright_info', 'hits_at', 'made_at', 'last_chapter_at', 'recycled_at',
        'created_at', 'updated_at', 'seo_title', 'seo_des', 'check_state', 'check_reason', 'check_time',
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
        return 'manga';
    }

    public function precheck(Report $report): void
    {
        $this->reportLegacyTables($report);
        $this->guard($report);

        // ：与 run() 同一个逐行转换，只是不写库；分类取「type 步骤跑完后会有的」。
        $this->transformChunks($report, PrecheckLookup::typeInfo(), null);
    }

    /**
     * 预检用：迁移时会写入的漫画 id——与 `run()` 同一个 {@see self::transformRow()} 返回非 null 的行，
     * 诊断信息丢弃（本步骤自己的 `precheck()` 已经报过）。
     *
     * @return array<int, int>
     */
    public function plannedIds(): array
    {
        $ids = [];
        $this->transformChunks(new Report(), PrecheckLookup::typeInfo(), static function (array $items) use (&$ids): void {
            foreach ($items as $item) {
                $ids[] = (int) $item['attributes']['id'];
            }
        });

        return $ids;
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report)) {
            return;
        }

        $ledger = new Ledger();

        $this->transformChunks($report, $this->loadTypeInfo(), function (array $items, int $chunkIndex) use ($ledger): void {
            foreach ($items as $i => $item) {
                $items[$i]['tag_ids']   = $this->tagService->resolveIds($item['tag_names']);
                $items[$i]['class_ids'] = $this->klassService->resolveIds(self::MID, $item['class_names']);
            }

            $ids = array_map(static fn (array $item): string => (string) $item['attributes']['id'], $items);
            // 两套哈希分开存，避免互相污染（下面 computeFullHash() 类文档有详细说明）。
            $fullLedgerHashes = $ledger->tableGetHashes(self::CHAPTER_LEDGER_STEP, $ids);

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

                    // guard() 读回目标表时只比对 `attributes`（MANGA_COLUMNS 交集），
                    // 这里存进主账本（step=manga）的哈希必须跟它算法一致，否则每次
                    // 重跑 guard() 都会把自己当成"被站长改过"（target_modified 误报）。
                    $attrHashes[$id] = RowHash::compute($item['attributes']);
                    $fullHashes[$id] = $full;

                    if (($fullLedgerHashes[$id] ?? null) === $full) {
                        continue;
                    }

                    $this->writeOne($item);
                }
                $ledger->tablePutRows($this->name(), $attrHashes);
                $ledger->tablePutRows(self::CHAPTER_LEDGER_STEP, $fullHashes);
            });
        });

        $this->tagService->recount();
        $this->klassService->recount();
        $this->cacheKey->bumpDomain('manga');
        $this->cacheKey->bumpDomain('tag');
    }

    /**
     * 按块读源表、逐行 {@see self::transformRow()}、最后汇总报告——`run()`、`precheck()` 与 {@see self::plannedIds()} 共用
     * 。`$writeChunk` 为 null 时只转换不写库。
     *
     * @param array<int, array{pid:int, mid:int}>                          $typeInfo
     * @param (\Closure(array<int, array<string, mixed>>, int): void)|null $writeChunk 每块转换结果与块序号（1 起）
     */
    private function transformChunks(Report $report, array $typeInfo, ?\Closure $writeChunk): void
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
                $item = $this->transformRow($row, $typeInfo, $report, $counters);
                if ($item !== null) {
                    $items[] = $item;
                }
            }

            if ($writeChunk !== null) {
                $writeChunk($items, $chunkIndex);
            }

            $cursor = (int) $rows[array_key_last($rows)]['manga_id'];
        }

        $this->emitAggregatedReports($report, $counters);
    }

    /**
     * 账本用两套独立命名空间存哈希，互不干扰：
     * - `step=manga`（`self::name()`）：`RowHash::compute($item['attributes'])`，
     *   与 `guard()` 从目标表读回、按 `MANGA_COLUMNS` 交集重算的哈希算法完全
     *   一致——这是目标覆盖保护判定 4（`target_modified`）的比对基准，两边
     *   算法必须对得上，否则每次重跑都会被 guard() 误判成"被站长改过"。
     * - `step=self::CHAPTER_LEDGER_STEP`（`manga_chapters`，本类私有命名空间，
     *   `guard()` 从不查询它）：`attributes` 之外再叠加章节解析结果一起算的
     *   哈希（计划做法第 4 条末句「哈希包含章节解析结果，重跑时未变化的
     *   漫画不重写章节」），只用来决定本次 run() 要不要跳过整行重写（含章节）
     *   ——`chapter_from` 之外的章节明细（名称/地址/图片）不落在 `attributes`
     *   里，光比对 `attributes` 哈希会漏掉"来源名没变但章节内容变了"的情况。
     *
     * @param array<string, mixed> $item
     */
    private static function computeFullHash(array $item): string
    {
        $hashInput              = $item['attributes'];
        $hashInput['_chapters'] = array_map(
            static fn (array $c): array => [$c['sid'], $c['nid'], $c['name'], $c['url'], $c['pages']],
            $item['chapter_rows'],
        );

        return RowHash::compute($hashInput);
    }

    // ---- 目标库覆盖保护（同 VodStep::guard()，仅表名/步骤名不同）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $pageSize    = 2000;
        $sourceTable = 'mac_manga';

        $targetNonEmpty = Db::name('manga')->count() > 0;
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
            $pageIds = ByteBoundedChunk::nextIds(Db::name('manga'), 'id', ['content'], $cursor, $pageSize);
            $page    = $pageIds === [] ? [] : Db::name('manga')->whereIn('id', $pageIds)->order('id', 'asc')->select()->toArray();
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
                'attributes' => array_intersect_key($r, array_flip(self::MANGA_COLUMNS)),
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
        $existing    = $query->name('manga')->whereIn('manga_id', $ids)->column('manga_id');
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
        $existing    = Db::name('manga')->whereIn('id', $ids)->column('id');
        $existingSet = array_flip(array_map('intval', $existing));

        $result = [];
        foreach ($ids as $id) {
            $result[(string) $id] = isset($existingSet[$id]);
        }

        return $result;
    }

    /** precheck：`mac_tmpmanga` 不迁移，报残留行数（info）。 */
    private function reportLegacyTables(Report $report): void
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        try {
            $count = (int) $query->table('mac_tmpmanga')->count();
        } catch (\Throwable) {
            return;
        }

        $report->info($this->name(), ReportCode::TABLE_NOT_MIGRATED, 'mac_tmpmanga', 0, "mac_tmpmanga 不迁移（临时表），残留 {$count} 行");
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
        $ids = ByteBoundedChunk::nextIds($query->name('manga'), 'manga_id', ['manga_content', 'manga_chapter_url'], $afterId, $this->chunkSize);
        if ($ids === []) {
            return [];
        }

        return $connection->newQuery()->name('manga')->whereIn('manga_id', $ids)->order('manga_id', 'asc')->select()->toArray();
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
     * @param array<string, mixed>                $row v10 mac_manga 一行（54 列）
     * @param array<int, array{pid:int, mid:int}> $typeInfo
     * @param array<string, mixed>                $counters
     *
     * @return array{
     *   attributes: array<string, mixed>,
     *   chapter_rows: array<int, array{sid:int, nid:int, name:string, url:string, pages: array<int, string>}>,
     *   tag_names: array<int, string>,
     *   class_names: array<int, string>,
     *   relations: array<int, array{dst_mid:int, dst_name:string, sort:int}>,
     * }|null
     */
    public function transformRow(array $row, array $typeInfo, Report $report, array &$counters): ?array
    {
        $id = (int) $row['manga_id'];

        $chapters = $this->parseChapters($id, (string) $row['manga_chapter_from'], (string) $row['manga_chapter_url'], $report, $counters);
        if ($chapters === null) {
            return null;
        }

        $typeId = (int) $row['type_id'];
        $info   = $typeInfo[$typeId] ?? null;
        if ($info === null || $info['mid'] !== self::MID) {
            $report->warn($this->name(), ReportCode::MANGA_TYPE_ORPHAN, 'mac_manga', $id, "type_id={$typeId} 在目标 type 表不存在或 mid≠12，type_id/type_id_1 已照写源库原值");
            $typeId1 = (int) $row['type_id_1'];
        } else {
            $typeId1 = $info['pid'];
        }

        $attributes = [
            'id'              => $id,
            'type_id'         => $typeId,
            'type_id_1'       => $typeId1,
            'group_id'        => (int) $row['group_id'],
            'status'          => (int) $row['manga_status'],
            'level'           => (int) $row['manga_level'],
            'is_locked'       => (int) $row['manga_lock'],
            'points'          => (int) $row['manga_points'],
            'points_detail'   => (int) $row['manga_points_detail'],
            'up'              => (int) $row['manga_up'],
            'down'            => (int) $row['manga_down'],
            'hits'            => (int) $row['manga_hits'],
            'hits_day'        => (int) $row['manga_hits_day'],
            'hits_week'       => (int) $row['manga_hits_week'],
            'hits_month'      => (int) $row['manga_hits_month'],
            'score'           => (string) $row['manga_score'],
            'score_all'       => (int) $row['manga_score_all'],
            'score_num'       => (int) $row['manga_score_num'],
            'total'           => (int) $row['manga_total'],
            'age_rating'      => (int) $row['manga_age_rating'],
            'orientation'     => (int) $row['manga_orientation'],
            'is_vip'          => (int) $row['manga_is_vip'],
            'hits_at'         => Convert::unixToDatetime((int) $row['manga_time_hits']),
            'made_at'         => Convert::unixToDatetime((int) $row['manga_time_make']),
            'last_chapter_at' => Convert::unixToDatetime((int) $row['manga_last_update_time']),
            'recycled_at'     => Convert::unixToDatetime((int) $row['manga_recycle_time']),
            'created_at'      => Convert::unixToDatetime((int) $row['manga_time_add']),
            'updated_at'      => Convert::unixToDatetime((int) $row['manga_time']),
            // ：v10 资源检测列（v10 升级脚本才补，旧站点源表没有时取默认值）
            'check_state'  => (int) ($row['manga_check_state'] ?? 0),
            'check_reason' => (string) ($row['manga_check_reason'] ?? ''),
            'check_time'   => (int) ($row['manga_check_time'] ?? 0),
            'chapter_from' => $chapters['chapterFrom'],
        ];

        $sourceColumnOf = [
            'name'        => 'manga_name', 'sub' => 'manga_sub', 'en' => 'manga_en', 'letter' => 'manga_letter', 'color' => 'manga_color',
            'source_name' => 'manga_from', 'author' => 'manga_author',
            'pic'         => 'manga_pic', 'pic_thumb' => 'manga_pic_thumb', 'pic_slide' => 'manga_pic_slide',
            'blurb'       => 'manga_blurb', 'remarks' => 'manga_remarks', 'tpl' => 'manga_tpl',
            'pwd'         => 'manga_pwd', 'serial' => 'manga_serial', 'copyright_info' => 'manga_copyright_info',
        ];
        foreach ($sourceColumnOf as $target => $source) {
            $attributes[$target] = self::truncateAndWarn($report, $id, $target, (string) $row[$source], self::STRING_MAX_LENGTHS[$target]);
        }
        // ：v10 的图片同步失败标记（#err / #errYYYY-MM-DD）不进 v11 内容字段，失败态由 image_err_marker 步骤登记。
        $attributes['pic'] = ImageErrMarker::strip((string) $attributes['pic']);

        foreach (self::GENERIC_URL_COLUMNS as $target => $source) {
            $value = self::truncateAndWarn($report, $id, $target, (string) $row[$source], self::STRING_MAX_LENGTHS[$target]);
            if ($value !== '' && !UrlSchemeGuard::isAllowedScheme($value, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
                $report->warn($this->name(), ReportCode::MANGA_URL_SCHEME_REJECTED, 'mac_manga', $id, "{$target} 协议不合规，原值前 100 字符：" . mb_substr($value, 0, 100) . '，已置空');
                $value = '';
            }
            $attributes[$target] = $value;
        }

        $screenshots                  = V10ListParser::parseScreenshots((string) $row['manga_pic_screenshot']);
        $attributes['pic_screenshot'] = $screenshots === [] ? null : json_encode($screenshots, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $rawContent = (string) $row['manga_content'];
        $sanitized  = HtmlSanitizer::purify($rawContent);
        if ($sanitized !== $rawContent) {
            ++$counters['content_sanitized'];
        }
        $attributes['content'] = $sanitized;

        // tag/class：只按英文逗号拆分并 trim、去空，不调用 mac_format_text() 归一化。
        $tagNames   = self::splitByComma((string) $row['manga_tag']);
        $classNames = self::splitByComma((string) $row['manga_class']);

        $relations = [];
        foreach (['manga_rel_manga' => self::MID, 'manga_rel_vod' => 1] as $sourceCol => $dstMid) {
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
            'attributes'   => $attributes,
            'chapter_rows' => $chapters['chapterRows'],
            'tag_names'    => $tagNames,
            'class_names'  => $classNames,
            'relations'    => $relations,
        ];
    }

    /**
     * 章节解析（计划做法第 4 条 2-7 点）：以 from 段驱动、按英文逗号拆分
     * 图片列表、来源名规范化、`chapter_from` 拼接。返回 `null` 表示整部
     * 漫画因结构性越界被拒绝（不写主表也不写章节）。
     *
     * @param array<string, mixed> $counters
     *
     * @return array{chapterFrom: string, chapterRows: array<int, array{sid:int, nid:int, name:string, url:string, pages: array<int, string>}>}|null
     */
    private function parseChapters(int $mangaId, string $fromRaw, string $urlRaw, Report $report, array &$counters): ?array
    {
        $fromSegments = V10ListParser::splitTriple($fromRaw);
        $urlSegments  = V10ListParser::splitTriple($urlRaw);

        if (count($urlSegments) > count($fromSegments)) {
            $extra = count($urlSegments) - count($fromSegments);
            $report->warn($this->name(), ReportCode::MANGA_CHAPTER_URL_EXTRA, 'mac_manga', $mangaId, sprintf('url 段数 %d 多于 from 段数 %d，多出的 %d 段已丢弃', count($urlSegments), count($fromSegments), $extra));
        }

        $maxSid = count($fromSegments);
        if ($maxSid > self::MAX_SID) {
            $report->error($this->name(), ReportCode::MANGA_SOURCE_OVERFLOW, 'mac_manga', $mangaId, sprintf('来源数 %d 超过 %d，整部漫画不写入', $maxSid, self::MAX_SID));

            return null;
        }

        $names             = $fromSegments;
        $hasChapters       = array_fill(0, $maxSid, false);
        $chapterRows       = [];
        $pageSchemeDropped = 0;

        for ($i = 0; $i < $maxSid; ++$i) {
            $sid    = $i + 1;
            $urlOne = $urlSegments[$i] ?? null;
            if ($urlOne === null) {
                // from 段多于 url 段：该来源视为无章节。
                continue;
            }

            $segmentCount = count(explode('#', $urlOne));
            if ($segmentCount > self::MAX_NID) {
                $report->error($this->name(), ReportCode::MANGA_SOURCE_OVERFLOW, 'mac_manga', $mangaId, sprintf('第 %d 个来源章节数 %d 超过 %d，整部漫画不写入', $sid, $segmentCount, self::MAX_NID));

                return null;
            }

            $episodes = V10ListParser::parseEpisodes($mangaId, $urlOne, $names[$i], 'manga', $report, $counters);
            if ($episodes !== []) {
                $hasChapters[$i] = true;
            }

            foreach ($episodes as $episode) {
                $chapterName = self::truncateAndWarn($report, $mangaId, 'manga_chapter.name', $episode['name'], self::CHAPTER_NAME_MAX);

                $pages = [];
                foreach (self::splitByComma($episode['url']) as $page) {
                    if (!UrlSchemeGuard::isAllowedScheme($page, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
                        ++$pageSchemeDropped;

                        continue;
                    }
                    $pages[] = $page;
                }

                if (count($pages) > self::MAX_PAGES_PER_CHAPTER) {
                    $report->warn($this->name(), ReportCode::MANGA_PAGES_OVER_LIMIT, 'mac_manga', $mangaId, sprintf('第 %d 个来源第 %d 章图片数 %d 超过 %d，已照写全部', $sid, $episode['nid'], count($pages), self::MAX_PAGES_PER_CHAPTER));
                }
                if ($pages === []) {
                    ++$counters['chapter_empty'];
                }

                $chapterRows[] = ['sid' => $sid, 'nid' => $episode['nid'], 'name' => $chapterName, 'url' => '', 'pages' => $pages];
            }
        }

        if ($pageSchemeDropped > 0) {
            $report->warn($this->name(), ReportCode::MANGA_PAGE_SCHEME_DROPPED, 'mac_manga', $mangaId, "共 {$pageSchemeDropped} 张图片协议不合规，已丢弃");
        }

        // 来源名规范化（3B 审核遗留）：填占位名 → 替换特殊字符 → 截断 → 去重，
        // 严格按此顺序处理（计划做法第 4 条第 5 点）。
        $seenNames = [];
        for ($i = 0; $i < $maxSid; ++$i) {
            $sid  = $i + 1;
            $name = $names[$i];

            if ($name === '' && $hasChapters[$i]) {
                $name = "来源{$sid}";
                $report->warn($this->name(), ReportCode::MANGA_SOURCE_NAME_FILLED, 'mac_manga', $mangaId, "第 {$sid} 个来源名为空但存在章节，已填占位名 '{$name}'");
            }

            if ($name !== '' && (str_contains($name, '#') || str_contains($name, ',') || str_contains($name, '$'))) {
                $sanitized = str_replace(['#', ','], ['＃', '，'], $name);
                if ($sanitized !== $name) {
                    $report->warn($this->name(), ReportCode::MANGA_SOURCE_NAME_SANITIZED, 'mac_manga', $mangaId, sprintf("第 %d 个来源名含特殊字符，已替换为全角字符：'%s' -> '%s'", $sid, $name, $sanitized));
                    $name = $sanitized;
                }
            }

            if (mb_strlen($name) > self::SOURCE_NAME_MAX) {
                $original = $name;
                $name     = mb_substr($name, 0, self::SOURCE_NAME_MAX);
                $report->warn($this->name(), ReportCode::MANGA_TEXT_TRUNCATED, 'mac_manga', $mangaId, sprintf("第 %d 个来源名 '%s' 超过 %d 字符，已截断为 '%s'", $sid, $original, self::SOURCE_NAME_MAX, $name));
            }

            if ($name !== '') {
                if (isset($seenNames[$name])) {
                    $original = $name;
                    $name     = $name . '(' . $sid . ')';
                    $report->warn($this->name(), ReportCode::MANGA_SOURCE_NAME_DEDUPLICATED, 'mac_manga', $mangaId, sprintf("第 %d 个来源名 '%s' 与之前的来源重复，已追加为 '%s'", $sid, $original, $name));
                }
                $seenNames[$name] = true;
            }

            $names[$i] = $name;
        }

        $chapterFrom = implode('$$$', $names);
        if (strlen($chapterFrom) > self::CHAPTER_FROM_MAX) {
            $report->error($this->name(), ReportCode::MANGA_CHAPTER_FROM_TOO_LONG, 'mac_manga', $mangaId, sprintf('chapter_from 拼接后长度 %d 超过 %d，整部漫画不写入', strlen($chapterFrom), self::CHAPTER_FROM_MAX));

            return null;
        }

        return ['chapterFrom' => $chapterFrom, 'chapterRows' => $chapterRows];
    }

    // ---- 写入（在调用方的分块事务内执行）----

    /**
     * @param array<string, mixed> $item
     */
    private function writeOne(array $item): void
    {
        $attributes = $item['attributes'];

        /** @var \think\db\Query $query */
        $query = Db::name('manga');
        $query->duplicate(array_diff(array_keys($attributes), ['id']))->insert($attributes);

        $mangaId = (int) $attributes['id'];

        $this->writeChapters($mangaId, $item['chapter_rows']);
        $this->writeRelations($mangaId, $item['relations']);

        $this->tagService->attachIds(self::MID, $mangaId, $item['tag_ids']);
        $this->klassService->attachIds(self::MID, $mangaId, $item['class_ids']);
    }

    /**
     * @param array<int, array{sid:int, nid:int, name:string, url:string, pages: array<int, string>}> $chapterRows
     */
    private function writeChapters(int $mangaId, array $chapterRows): void
    {
        Db::name('manga_chapter')->where('manga_id', $mangaId)->delete();
        if ($chapterRows === []) {
            return;
        }

        $now  = date('Y-m-d H:i:s');
        $rows = array_map(static fn (array $r): array => [
            'manga_id'   => $mangaId,
            'sid'        => $r['sid'],
            'nid'        => $r['nid'],
            'name'       => $r['name'],
            'url'        => $r['url'],
            'pages'      => json_encode(array_values($r['pages']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => $now,
        ], $chapterRows);

        foreach (array_chunk($rows, 500) as $chunk) {
            Db::name('manga_chapter')->insertAll($chunk);
        }
    }

    /**
     * @param array<int, array{dst_mid:int, dst_name:string, sort:int}> $relations
     */
    private function writeRelations(int $mangaId, array $relations): void
    {
        Db::name('content_relation')->where('src_mid', self::MID)->where('src_id', $mangaId)->delete();

        foreach ($relations as $relation) {
            Db::name('content_relation')->insert([
                'src_mid'  => self::MID,
                'src_id'   => $mangaId,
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
            'content_sanitized'     => 0,
            'relation_unlinked'     => 0,
            'chapter_empty'         => 0,
            'episode_from_override' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $counters
     */
    private function emitAggregatedReports(Report $report, array $counters): void
    {
        if ($counters['content_sanitized'] > 0) {
            $report->info($this->name(), ReportCode::MANGA_CONTENT_SANITIZED, 'mac_manga', 0, "共 {$counters['content_sanitized']} 部漫画的 content 经 HtmlSanitizer 净化后与原值不同");
        }
        if ($counters['relation_unlinked'] > 0) {
            $report->info($this->name(), ReportCode::MANGA_RELATION_UNLINKED, 'mac_manga', 0, "共 {$counters['relation_unlinked']} 条关联内容 dst_id=0，重新关联另立计划");
        }
        if ($counters['chapter_empty'] > 0) {
            $report->info($this->name(), ReportCode::MANGA_CHAPTER_EMPTY, 'mac_manga', 0, "共 {$counters['chapter_empty']} 个章节 0 张图片，已照写");
        }
        if ($counters['episode_from_override'] > 0) {
            $report->info($this->name(), ReportCode::MANGA_EPISODE_FROM_OVERRIDE, 'mac_manga', 0, "共 {$counters['episode_from_override']} 个章节的第三段 from 与所属来源名不同（逐章覆盖来源，v11 无此字段，未落库）");
        }
    }

    // ---- 纯工具函数 ----

    /** @return array<int, string> */
    private static function splitByComma(string $raw): array
    {
        $parts = array_map('trim', explode(',', $raw));

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    private static function truncateAndWarn(Report $report, int $mangaId, string $field, string $value, int $maxLength): string
    {
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        $originalLength = mb_strlen($value);
        $report->warn('manga', ReportCode::MANGA_TEXT_TRUNCATED, 'mac_manga', $mangaId, "{$field} 原长度 {$originalLength} 超过 v11 列宽 {$maxLength}，已截断");

        return mb_substr($value, 0, $maxLength);
    }
}
