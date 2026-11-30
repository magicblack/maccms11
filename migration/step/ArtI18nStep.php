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
 * `mac_content_lang`（`content_type='art'`）→ `art_i18n`（阶段 3D 计划做法
 * 第 3 条）。结构照抄 `VodI18nStep`，排在 `art` 之后（需要目标 `art` 表已
 * 存在才能判断孤儿 `content_id`）。
 *
 * 独立审核 P1-1 修复：`lang_code` 规范化后不在 9 语言集合内时**照原样
 * 入库**（与 `VodI18nStep` 一致），不再整行跳过——权威依据是
 * `docs/2026-09-09-v10-v11-字段映射.md` 第四/七节：未识别语种「照原样
 * 入库并在报告中列出」，由站长决定是否启用，计划做法第 3 条「无法识别的
 * 语言逐条 warn 并跳过」实际指的是「跳过规范化」而非「跳过整行」。换算
 * 逻辑与列宽保护整套照抄 `VodI18nStep::resolveLang()`：支持的语种落规范化
 * 值，不支持的落 `trim()` 后的原始 `lang_code`；原始值 `trim()` 后仍超过
 * `art_i18n.lang` 列宽 12 时才真正跳过（`ART_I18N_LANG_TOO_LONG`，罕见但
 * 结构上可达，不能悄悄截断主键列）。
 */
final class ArtI18nStep implements Step
{
    private const CHUNK_SIZE = 1000;

    private const LANG_MAX_LENGTH = 12;

    /** 映射文档：data JSON 键 => art_i18n 列（ 加按页的 art_title/art_note，v10 `admin/controller/Art.php:294-298` 与 content 一样 `$$$` 拼接）。 */
    private const DATA_KEY_MAP = [
        'art_name'    => 'name',
        'art_sub'     => 'sub',
        'art_blurb'   => 'blurb',
        'art_remarks' => 'remarks',
        'art_content' => 'content',
        'art_title'   => 'title',
        'art_note'    => 'note',
    ];

    private const STRING_MAX_LENGTHS = ['name' => 255, 'sub' => 255, 'blurb' => 255, 'remarks' => 100];

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    public function name(): string
    {
        return 'art_i18n';
    }

    public function precheck(Report $report): void
    {
        if (!V10Tables::exists('content_lang')) {
            return;
        }
        $this->guard($report);

        // ：与 run() 同一个逐行转换（transformRow），只是不写库；上游步骤的产出取 PrecheckLookup（目标库此刻可能还是空的）。
        $ids      = array_keys(PrecheckLookup::ids('art'));
        $counters = ['lang_unrecognized' => [], 'key_unmapped' => []];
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

        $artIds   = $this->loadArtIds();
        $ledger   = new Ledger();
        $counters = ['lang_unrecognized' => [], 'key_unmapped' => []];

        $cursor = 0;
        while (true) {
            $rows = $this->fetchSourceChunk($cursor);
            if ($rows === []) {
                break;
            }

            $items = [];
            foreach ($rows as $row) {
                $item = $this->transformRow($row, $artIds, $report, $counters);
                if ($item !== null) {
                    $items[] = $item;
                }
            }

            $keys         = array_map(static fn (array $item): string => $item['key'], $items);
            $ledgerHashes = $ledger->tableGetHashes($this->name(), $keys);

            Db::transaction(function () use ($items, $ledger, $ledgerHashes): void {
                $hashes = [];
                foreach ($items as $item) {
                    $newHash              = RowHash::compute(self::hashable($item['attributes']));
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

        $this->cacheKey->bumpDomain('art');
        $this->emitAggregatedReports($report, $counters);
    }

    // ---- 覆盖保护：以账本为驱动的分页扫描（同 VodI18nStep::guard()）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $sourceTable = 'mac_content_lang';

        $targetNonEmpty = Db::name('art_i18n')->count() > 0;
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

            $artIds = [];
            $parsed = [];
            foreach ($page as $entry) {
                [$artIdStr, $lang] = array_pad(explode(':', $entry['rkey'], 2), 2, '');
                $artId             = (int) $artIdStr;
                $artIds[$artId]    = true;
                $parsed[]          = ['key' => $entry['rkey'], 'art_id' => $artId, 'lang' => $lang];
            }
            $artIds = array_keys($artIds);

            $sourceLangsByArtId = $this->loadSourceLangsByArtId($artIds);
            $targetRowsByKey    = $this->loadTargetRowsByArtIds($artIds);

            $sourceExists = [];
            foreach ($parsed as $p) {
                $sourceExists[$p['key']] = in_array($p['lang'], $sourceLangsByArtId[$p['art_id']] ?? [], true);
            }

            $ledgerPage   = array_map(static fn (array $p): array => ['key' => $p['key'], 'id' => 'art_id=' . $p['art_id'] . ',lang=' . $p['lang']], $parsed);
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
                        'id'         => 'art_id=' . $p['art_id'] . ',lang=' . $p['lang'],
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
     * 独立审核 P1-1 修复：`guard()` 判定「源库是否仍存在这个业务键」必须与
     * `transformRow()` 决定 ledger `rkey`/目标行 `lang` 用的是同一套换算
     * （`resolveLang()`），否则 9 语言集合外的语种会两边算出不同的 lang
     * 值，重跑时被误判成「源库已不存在」（同 `VodI18nStep` 类文档记录的
     * bug，这里直接复用同一份修法）。
     *
     * @param array<int, int> $artIds
     *
     * @return array<int, array<int, string>> art_id => 该文章在源库里当前全部行按落库口径换算后的 lang 集合
     */
    private function loadSourceLangsByArtId(array $artIds): array
    {
        if ($artIds === []) {
            return [];
        }

        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        /** @var array<int, array{content_id: int, lang_code: string}> $rows */
        $rows = $query->name('content_lang')->where('content_type', 'art')->whereIn('content_id', $artIds)->field('content_id, lang_code')->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $artId            = (int) $row['content_id'];
            [$lang, ]         = self::resolveLang((string) $row['lang_code']);
            $result[$artId][] = $lang;
        }

        return $result;
    }

    /**
     * @param array<int, int> $artIds
     *
     * @return array<string, array<string, mixed>> "artId:lang" => 目标行属性
     */
    private function loadTargetRowsByArtIds(array $artIds): array
    {
        if ($artIds === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('art_i18n')->whereIn('art_id', $artIds)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $key          = $row['art_id'] . ':' . $row['lang'];
            $result[$key] = self::attributesForHash($row);
        }

        return $result;
    }

    /** @return array<int, int> */
    private function loadArtIds(): array
    {
        /** @var array<int, int|string> $ids */
        $ids = Db::name('art')->column('id');

        return array_map('intval', $ids);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        return self::hashable(array_intersect_key($row, array_flip([...['art_id', 'lang', 'name', 'sub', 'blurb', 'remarks', 'content', 'title', 'note', 'status', 'source'], ...I18nExtraFields::columns('art')])));
    }

    /**
     * 账本哈希的属性：#742 补充列为空串、#792 的 title/note 为空（目标行新列是 NULL）时拿掉，
     * 改动前已迁移的站点重跑时哈希不变，不会被「目标已被修改」拦下。
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    private static function hashable(array $attributes): array
    {
        $attributes = I18nExtraFields::forHash('art', $attributes);
        foreach (['title', 'note'] as $column) {
            if (array_key_exists($column, $attributes) && ($attributes[$column] === null || $attributes[$column] === '')) {
                unset($attributes[$column]);
            }
        }

        return $attributes;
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
            ->where('content_type', 'art')
            ->where('id', '>', $afterId)
            ->order('id', 'asc')
            ->limit(self::CHUNK_SIZE)
            ->select()
            ->toArray();
    }

    // ---- 单行转换 ----

    /**
     * @param array<string, mixed> $row
     * @param array<int, int>      $artIds 目标 art 表现有 id 集合
     * @param array<string, mixed> $counters
     *
     * @return array{key: string, attributes: array<string, mixed>}|null
     */
    public function transformRow(array $row, array $artIds, Report $report, array &$counters): ?array
    {
        $sourceId = (int) $row['id'];
        $artId    = (int) $row['content_id'];

        if (!in_array($artId, $artIds, true)) {
            $report->warn($this->name(), ReportCode::ART_I18N_ORPHAN, 'mac_content_lang', $sourceId, "content_id={$artId} 在目标 art 表不存在，已跳过、不写入");

            return null;
        }

        // 9 语言集合外的语种「照原样入库」（docs/2026-09-09-v10-v11-字段映射.md
        // 第四/七节），换算逻辑统一走 resolveLang()（与 loadSourceLangsByArtId()
        // 共用同一份，理由见该方法文档）：支持的语种落规范化值，不支持的落
        // trim() 后的原始 lang_code。
        [$lang, $isSupported] = self::resolveLang((string) $row['lang_code']);

        if (mb_strlen($lang) > self::LANG_MAX_LENGTH) {
            $report->error($this->name(), ReportCode::ART_I18N_LANG_TOO_LONG, 'mac_content_lang', $sourceId, "lang_code='{$row['lang_code']}' 处理后为 '{$lang}'，超过 art_i18n.lang 列宽 12，已跳过、不写入");

            return null;
        }

        if (!$isSupported) {
            $counters['lang_unrecognized'][$lang] = ($counters['lang_unrecognized'][$lang] ?? 0) + 1;
        }

        $decoded = json_decode((string) $row['data'], true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            $report->warn($this->name(), ReportCode::ART_I18N_DATA_DECODE_FAILED, 'mac_content_lang', $sourceId, 'data 不是合法 JSON，已跳过、不写入');

            return null;
        }

        $fields = ['name' => '', 'sub' => '', 'blurb' => '', 'remarks' => '', 'content' => '', 'title' => '', 'note' => ''];
        foreach ($decoded as $key => $value) {
            // ：v10 补充字段由 I18nExtraFields 统一取（下方 extract()），不计入「无法映射」。
            if (array_key_exists($key, I18nExtraFields::map('art'))) {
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

        // ：正文按页（`$$$`）逐段净化再拼回，同 `ArtStep`：前台按页输出，每页须各自是完整 HTML（整串净化时一页里未闭合的标签会延续到下一页）
        $fields['content'] = implode('$$$', array_map(static fn (string $page): string => HtmlSanitizer::purify($page), explode('$$$', $fields['content'])));

        $attributes = [
            'art_id'  => $artId,
            'lang'    => $lang,
            'name'    => $fields['name'],
            'sub'     => $fields['sub'],
            'blurb'   => $fields['blurb'],
            'remarks' => $fields['remarks'],
            'content' => $fields['content'],
            'title'   => $fields['title'],
            'note'    => $fields['note'],
            'status'  => (int) $row['status'],
            'source'  => (string) $row['source'],
        ] + I18nExtraFields::extract('art', $decoded);

        return ['key' => $artId . ':' . $lang, 'attributes' => $attributes];
    }

    /** @return array<int, string> */
    private static function supportedLangs(): array
    {
        return ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'];
    }

    /**
     * 与 `VodI18nStep::resolveLang()` 同一份修法：`transformRow()` 与
     * `loadSourceLangsByArtId()` 必须用同一套换算决定落库/记账本用的 lang
     * 值，否则两边不一致会导致重跑时误判「源库已不存在」。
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
     * @param array{key: string, attributes: array<string, mixed>} $item
     */
    private function writeOne(array $item): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('art_i18n');
        $query->duplicate(['name', 'sub', 'blurb', 'remarks', 'content', 'title', 'note', ...I18nExtraFields::columns('art'), 'status', 'source', 'updated_at'])->insert([
            ...$item['attributes'],
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param array<string, mixed> $counters
     */
    private function emitAggregatedReports(Report $report, array $counters): void
    {
        /** @var array<string, int> $langUnrecognized */
        $langUnrecognized = $counters['lang_unrecognized'];
        /** @var array<string, int> $keyUnmapped */
        $keyUnmapped = $counters['key_unmapped'];

        foreach ($langUnrecognized as $lang => $count) {
            $report->warn($this->name(), ReportCode::ART_I18N_LANG_UNRECOGNIZED, 'mac_content_lang', 0, "语种 '{$lang}' 不在 9 语言集合内，已照原样入库，出现 {$count} 次");
        }
        foreach ($keyUnmapped as $key => $count) {
            $report->warn($this->name(), ReportCode::ART_I18N_KEY_UNMAPPED, 'mac_content_lang', 0, "data JSON 键 '{$key}' 无法映射，已丢弃，出现 {$count} 次");
        }
    }
}
