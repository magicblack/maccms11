<?php

declare(strict_types=1);

namespace migration\step;

use app\common\util\CacheKey;
use app\common\util\HtmlSanitizer;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\ChunkedTargetGuard;
use migration\support\Convert;
use migration\support\I18nExtraFields;
use migration\support\Ledger;
use migration\support\PrecheckLookup;
use migration\support\RowHash;
use migration\support\V10Tables;
use think\facade\Db;

/**
 * `mac_content_lang`（`content_type='vod'`）→ `vod_i18n`（阶段 2E2 计划做法
 * 第 3 条）。排在 `vod` 之后（`StepRegistry` 顺序），因为需要目标 `vod` 表
 * 已存在才能判断孤儿 `content_id`。
 *
 * 账本用表后端（`migration_ledger`，`step='vod_i18n'`），业务键
 * `"<vod_id>:<lang>"`（`lang` 是 `Convert::normalizeLang()` 之后的值，与
 * `vod_i18n` 的真实主键 `(vod_id, lang)` 对齐）。
 *
 * 覆盖保护做了简化（见计划「实施修订」/「已知限制」）：只做「以账本为驱动」
 * 的分页扫描——覆盖地基计划第 25/34 条 5 类判定里的 (c)/(d)/(e) 三类（源库
 * 已不存在/内容被改过/整行被删除），(a)（目标非空但账本全空）单独一次性
 * 判定；(b)（目标行存在但完全不在账本里，且这一行在 v10 源库里也从来没有
 * 对应行）不在覆盖范围——`vod_i18n` 是本迁移新建的表，在本步骤第一次成功
 * 跑之前不会有除本 CLI 外的写入方，这个 gap 只影响「迁移已跑过之后、又被
 * 别的渠道插入一条与任何 v10 源行都无关的全新数据」这种极端场景。
 */
final class VodI18nStep implements Step
{
    private const CHUNK_SIZE = 1000;

    /** 映射文档第四节：data JSON 键 => vod_i18n 列。 */
    private const DATA_KEY_MAP = [
        'vod_name'    => 'name',
        'vod_sub'     => 'sub',
        'vod_blurb'   => 'blurb',
        'vod_remarks' => 'remarks',
        'vod_content' => 'content',
    ];

    private const STRING_MAX_LENGTHS = ['name' => 255, 'sub' => 255, 'blurb' => 255, 'remarks' => 100];

    private const LANG_MAX_LENGTH = 12;

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    public function name(): string
    {
        return 'vod_i18n';
    }

    public function precheck(Report $report): void
    {
        if (!V10Tables::exists('content_lang')) {
            return;
        }
        $this->guard($report);

        // ：与 run() 同一个逐行转换（transformRow），只是不写库；上游步骤的产出取 PrecheckLookup（目标库此刻可能还是空的）。
        $ids      = array_keys(PrecheckLookup::ids('vod'));
        $counters = ['lang_unsupported' => [], 'key_unmapped' => []];
        $cursor   = 0;
        while (($rows = $this->fetchSourceChunk($cursor)) !== []) {
            foreach ($rows as $row) {
                $this->transformRow($row, $ids, $report, $counters);
            }
            $cursor = (int) $rows[array_key_last($rows)]['id'];
        }
        $this->emitAggregatedReports($report, $counters);
    }

    public function run(Report $report): void
    {
        if (!V10Tables::exists('content_lang')) {
            return;
        }
        if (!$this->guard($report)) {
            return;
        }

        $vodIds   = $this->loadVodIds();
        $ledger   = new Ledger();
        $counters = ['lang_unsupported' => [], 'key_unmapped' => []];

        $cursor = 0;
        while (true) {
            $rows = $this->fetchSourceChunk($cursor);
            if ($rows === []) {
                break;
            }

            $items = [];
            foreach ($rows as $row) {
                $item = $this->transformRow($row, $vodIds, $report, $counters);
                if ($item !== null) {
                    $items[] = $item;
                }
            }

            // 幂等细节（同 VodStep::run()）：writeOne() 把 updated_at 写成当前
            // 墙上时间（不是从源数据换算），哪怕内容完全没变，每次重跑都会把
            // updated_at 刷成新值，导致 CHECKSUM TABLE 在语义未变的重跑之间
            // 也会漂移（E2-3 要求前后一致）。这里用账本已记录的哈希提前判断
            // 「与上次成功迁移时内容完全一样」，一样就跳过整行不写。
            $keys         = array_map(static fn (array $item): string => $item['key'], $items);
            $ledgerHashes = $ledger->tableGetHashes($this->name(), $keys);

            Db::transaction(function () use ($items, $ledger, $ledgerHashes): void {
                $hashes = [];
                foreach ($items as $item) {
                    $newHash              = RowHash::compute(I18nExtraFields::forHash('vod', $item['attributes']));
                    $hashes[$item['key']] = $newHash;

                    if (($ledgerHashes[$item['key']] ?? null) === $newHash) {
                        continue;
                    }

                    $this->writeOne($item);
                }
                $ledger->tablePutRows($this->name(), $hashes);
            });

            $cursor = (int) $rows[array_key_last($rows)]['id'];
        }

        $this->cacheKey->bumpDomain('vod');
        $this->emitAggregatedReports($report, $counters);
    }

    // ---- 覆盖保护：以账本为驱动的分页扫描（见类文档）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $sourceTable = 'mac_content_lang';

        $targetNonEmpty = Db::name('vod_i18n')->count() > 0;
        $ledgerEmpty    = $ledger->tableIsEmpty($this->name());

        if (!ChunkedTargetGuard::checkEmptyLedgerButNonEmptyTarget($report, $this->name(), $sourceTable, $targetNonEmpty, $ledgerEmpty)) {
            return false;
        }

        if ($ledgerEmpty) {
            return true;
        }

        $ok       = true;
        $afterKey = '';
        $pageSize = 2000;

        while (true) {
            $page = $ledger->tablePageAfter($this->name(), $afterKey, $pageSize);
            if ($page === []) {
                break;
            }

            $vodIds = [];
            $parsed = [];
            foreach ($page as $entry) {
                [$vodIdStr, $lang] = array_pad(explode(':', $entry['rkey'], 2), 2, '');
                $vodId             = (int) $vodIdStr;
                $vodIds[$vodId]    = true;
                $parsed[]          = ['key' => $entry['rkey'], 'vod_id' => $vodId, 'lang' => $lang];
            }
            $vodIds = array_keys($vodIds);

            $sourceLangsByVodId = $this->loadSourceLangsByVodId($vodIds);
            $targetRowsByKey    = $this->loadTargetRowsByVodIds($vodIds);

            $sourceExists = [];
            foreach ($parsed as $p) {
                $sourceExists[$p['key']] = in_array($p['lang'], $sourceLangsByVodId[$p['vod_id']] ?? [], true);
            }

            $ledgerPage   = array_map(static fn (array $p): array => ['key' => $p['key'], 'id' => 'vod_id=' . $p['vod_id'] . ',lang=' . $p['lang']], $parsed);
            $targetExists = [];
            foreach ($parsed as $p) {
                $targetExists[$p['key']] = array_key_exists($p['key'], $targetRowsByKey);
            }

            if (!ChunkedTargetGuard::checkLedgerPage($report, $this->name(), $sourceTable, $ledgerPage, $sourceExists, $targetExists)) {
                $ok = false;
            }

            $ledgerHashes = array_column($page, 'hash', 'rkey');
            $targetPage   = [];
            foreach ($parsed as $p) {
                if (array_key_exists($p['key'], $targetRowsByKey)) {
                    $targetPage[] = [
                        'key'        => $p['key'],
                        'id'         => 'vod_id=' . $p['vod_id'] . ',lang=' . $p['lang'],
                        'attributes' => $targetRowsByKey[$p['key']],
                    ];
                }
            }

            if (!ChunkedTargetGuard::checkTargetPage($report, $this->name(), $sourceTable, $targetPage, $ledgerHashes, $sourceExists)) {
                $ok = false;
            }

            $afterKey = $page[array_key_last($page)]['rkey'];
        }

        return $ok;
    }

    /**
     * @param array<int, int> $vodIds
     *
     * @return array<int, array<int, string>> vod_id => 该 vod 在源库里当前全部行按落库口径换算后的 lang 集合
     */
    private function loadSourceLangsByVodId(array $vodIds): array
    {
        if ($vodIds === []) {
            return [];
        }

        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        /** @var array<int, array{content_id: int, lang_code: string}> $rows */
        $rows = $query->name('content_lang')->where('content_type', 'vod')->whereIn('content_id', $vodIds)->field('content_id, lang_code')->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $vodId            = (int) $row['content_id'];
            [$lang, ]         = self::resolveLang((string) $row['lang_code']);
            $result[$vodId][] = $lang;
        }

        return $result;
    }

    /**
     * 独立复核发现的 bug：`guard()` 判定「源库是否仍存在这个业务键」必须与
     * `transformRow()` 决定 ledger `rkey`/目标行 `lang` 用的是同一套换算——
     * 之前这里单独重复了一遍 `Convert::normalizeLang()`，对 9 语言集合外的
     * 语种（如 `xx-yy`）会得到 `'xx'`（丢了地区后缀），而 `transformRow()`
     * 落库/记账本用的是原始值 `'xx-yy'`。两边不一致导致重跑时把这类语种的
     * 行误判成「源库已不存在」（`target_not_empty`/`target_deleted`）——见
     * `tests/Feature/Migration/PartialCompletionResumeTest.php` 复现。抽成
     * 这个共享方法，`transformRow()` 与本方法都调用它，保证只有一处逻辑。
     *
     * @return array{0: string, 1: bool} [换算后落库用的 lang, 是否在 9 语言集合内]
     */
    private static function resolveLang(string $rawLangCode): array
    {
        $normalized  = Convert::normalizeLang($rawLangCode);
        $isSupported = in_array($normalized, self::supportedLangs(), true);

        return [$isSupported ? $normalized : trim($rawLangCode), $isSupported];
    }

    /**
     * @param array<int, int> $vodIds
     *
     * @return array<string, array<string, mixed>> "vodId:lang" => 目标行属性
     */
    private function loadTargetRowsByVodIds(array $vodIds): array
    {
        if ($vodIds === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('vod_i18n')->whereIn('vod_id', $vodIds)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $key          = $row['vod_id'] . ':' . $row['lang'];
            $result[$key] = self::attributesForHash($row);
        }

        return $result;
    }

    /** @return array<int, int> */
    private function loadVodIds(): array
    {
        /** @var array<int, int|string> $ids */
        $ids = Db::name('vod')->column('id');

        return array_map('intval', $ids);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        return I18nExtraFields::forHash('vod', array_intersect_key($row, array_flip([...['vod_id', 'lang', 'name', 'sub', 'blurb', 'remarks', 'content', 'status', 'source'], ...I18nExtraFields::columns('vod')])));
    }

    // ---- 源库分块读取 ----

    /** @return array<int, array<string, mixed>> */
    private function fetchSourceChunk(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query->name('content_lang')
            ->where('content_type', 'vod')
            ->where('id', '>', $afterId)
            ->order('id', 'asc')
            ->limit(self::CHUNK_SIZE)
            ->select()
            ->toArray();
    }

    // ---- 单行转换 ----

    /**
     * @param array<string, mixed> $row
     * @param array<int, int>      $vodIds 目标 vod 表现有 id 集合
     * @param array<string, mixed> $counters
     *
     * @return array{key: string, attributes: array<string, mixed>}|null
     */
    public function transformRow(array $row, array $vodIds, Report $report, array &$counters): ?array
    {
        $sourceId = (int) $row['id'];
        $vodId    = (int) $row['content_id'];

        if (!in_array($vodId, $vodIds, true)) {
            $report->warn($this->name(), ReportCode::I18N_VOD_ORPHAN, 'mac_content_lang', $sourceId, "content_id={$vodId} 在目标 vod 表不存在，已跳过、不写入");

            return null;
        }

        // Convert::normalizeLang() 对非 zh 系语种一律只保留语言本身（丢地区
        // 后缀，如 "xx-yy" 会被处理成 "xx"）——这是 M6/映射文档里给「9 语言
        // 集合内」的语种设计的规则。9 语言之外的语种要求「照原样入库」（计划
        // 「做法」第 3 条字面意思），换算逻辑统一走 resolveLang()（与
        // loadSourceLangsByVodId() 共用同一份，理由见该方法文档）。
        [$lang, $isSupported] = self::resolveLang((string) $row['lang_code']);

        if (mb_strlen($lang) > self::LANG_MAX_LENGTH) {
            $report->error($this->name(), ReportCode::I18N_LANG_TOO_LONG, 'mac_content_lang', $sourceId, "lang_code='{$row['lang_code']}' 处理后为 '{$lang}'，超过 vod_i18n.lang 列宽 12，已跳过、不写入");

            return null;
        }

        if (!$isSupported) {
            $counters['lang_unsupported'][$lang] = ($counters['lang_unsupported'][$lang] ?? 0) + 1;
        }

        $decoded = json_decode((string) $row['data'], true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            $report->warn($this->name(), ReportCode::I18N_DATA_DECODE_FAILED, 'mac_content_lang', $sourceId, 'data 不是合法 JSON，已跳过、不写入');

            return null;
        }

        $fields = ['name' => '', 'sub' => '', 'blurb' => '', 'remarks' => '', 'content' => ''];
        foreach ($decoded as $key => $value) {
            // ：v10 补充字段由 I18nExtraFields 统一取（下方 extract()），不计入「无法映射」。
            if (array_key_exists($key, I18nExtraFields::map('vod'))) {
                continue;
            }
            if (!array_key_exists($key, self::DATA_KEY_MAP)) {
                $counters['key_unmapped'][$key] = ($counters['key_unmapped'][$key] ?? 0) + 1;

                continue;
            }

            $target          = self::DATA_KEY_MAP[$key];
            $fields[$target] = is_string($value) ? $value : (string) json_encode($value);
        }

        foreach (['name', 'sub', 'blurb', 'remarks'] as $field) {
            if (mb_strlen($fields[$field]) > self::STRING_MAX_LENGTHS[$field]) {
                $fields[$field] = mb_substr($fields[$field], 0, self::STRING_MAX_LENGTHS[$field]);
            }
        }

        $fields['content'] = HtmlSanitizer::purify($fields['content']);

        $attributes = [
            'vod_id'  => $vodId,
            'lang'    => $lang,
            'name'    => $fields['name'],
            'sub'     => $fields['sub'],
            'blurb'   => $fields['blurb'],
            'remarks' => $fields['remarks'],
            'content' => $fields['content'],
            'status'  => (int) $row['status'],
            'source'  => (string) $row['source'],
        ] + I18nExtraFields::extract('vod', $decoded);

        return ['key' => $vodId . ':' . $lang, 'attributes' => $attributes];
    }

    /** @return array<int, string> */
    private static function supportedLangs(): array
    {
        return ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'];
    }

    /**
     * @param array{key: string, attributes: array<string, mixed>} $item
     */
    private function writeOne(array $item): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('vod_i18n');
        $query->duplicate(['name', 'sub', 'blurb', 'remarks', 'content', ...I18nExtraFields::columns('vod'), 'status', 'source', 'updated_at'])->insert([
            ...$item['attributes'],
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param array<string, mixed> $counters freshCounters() 的结构（同 transformRow() 的 $counters 参数）
     */
    private function emitAggregatedReports(Report $report, array $counters): void
    {
        /** @var array<string, int> $langUnsupported */
        $langUnsupported = $counters['lang_unsupported'];
        /** @var array<string, int> $keyUnmapped */
        $keyUnmapped = $counters['key_unmapped'];

        foreach ($langUnsupported as $lang => $count) {
            $report->warn($this->name(), ReportCode::I18N_LANG_UNSUPPORTED, 'mac_content_lang', 0, "语种 '{$lang}' 不在 9 语言集合内，已照原样入库，出现 {$count} 次");
        }
        foreach ($keyUnmapped as $key => $count) {
            $report->warn($this->name(), ReportCode::I18N_KEY_UNMAPPED, 'mac_content_lang', 0, "data JSON 键 '{$key}' 无法映射，已丢弃，出现 {$count} 次");
        }
    }
}
