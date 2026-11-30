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
 * `mac_content_lang`（`content_type='topic'`）→ `topic_i18n`（阶段 4E 计划做法
 * 「topic」段）。结构照抄 `ArtI18nStep`，排在 `topic` 之后（需要目标 `topic`
 * 表已存在才能判断孤儿 `content_id`）。可译字段白名单同
 * `TopicService::I18N_FIELDS`（比主表少 `mid_scope`/`extend`）。
 */
final class TopicI18nStep implements Step
{
    private const CHUNK_SIZE = 1000;

    private const LANG_MAX_LENGTH = 12;

    /** 映射：data JSON 键 => topic_i18n 列（同 `TopicService::I18N_FIELDS`）。 */
    private const DATA_KEY_MAP = [
        'topic_name'    => 'name',
        'topic_sub'     => 'sub',
        'topic_blurb'   => 'blurb',
        'topic_key'     => 'seo_key',
        'topic_des'     => 'seo_des',
        'topic_title'   => 'seo_title',
        'topic_content' => 'content',
    ];

    private const STRING_MAX_LENGTHS = ['name' => 255, 'sub' => 255, 'blurb' => 255, 'seo_key' => 255, 'seo_des' => 255, 'seo_title' => 255];

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    public function name(): string
    {
        return 'topic_i18n';
    }

    public function precheck(Report $report): void
    {
        if (!V10Tables::exists('content_lang')) {
            return;
        }
        $this->guard($report);

        // ：与 run() 同一个逐行转换（transformRow），只是不写库；上游步骤的产出取 PrecheckLookup（目标库此刻可能还是空的）。
        $ids      = array_keys(PrecheckLookup::ids('topic'));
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

        $topicIds = $this->loadTopicIds();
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
                $item = $this->transformRow($row, $topicIds, $report, $counters);
                if ($item !== null) {
                    $items[] = $item;
                }
            }

            $keys         = array_map(static fn (array $item): string => $item['key'], $items);
            $ledgerHashes = $ledger->tableGetHashes($this->name(), $keys);

            Db::transaction(function () use ($items, $ledger, $ledgerHashes): void {
                $hashes = [];
                foreach ($items as $item) {
                    $newHash              = RowHash::compute(I18nExtraFields::forHash('topic', $item['attributes']));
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

        $this->cacheKey->bumpDomain('topic');
        $this->emitAggregatedReports($report, $counters);
    }

    // ---- 覆盖保护：以账本为驱动的分页扫描（同 ArtI18nStep::guard()）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $sourceTable = 'mac_content_lang';

        $targetNonEmpty = Db::name('topic_i18n')->count() > 0;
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

            $topicIds = [];
            $parsed   = [];
            foreach ($page as $entry) {
                [$topicIdStr, $lang] = array_pad(explode(':', $entry['rkey'], 2), 2, '');
                $topicId             = (int) $topicIdStr;
                $topicIds[$topicId]  = true;
                $parsed[]            = ['key' => $entry['rkey'], 'topic_id' => $topicId, 'lang' => $lang];
            }
            $topicIds = array_keys($topicIds);

            $sourceLangsByTopicId = $this->loadSourceLangsByTopicId($topicIds);
            $targetRowsByKey      = $this->loadTargetRowsByTopicIds($topicIds);

            $sourceExists = [];
            foreach ($parsed as $p) {
                $sourceExists[$p['key']] = in_array($p['lang'], $sourceLangsByTopicId[$p['topic_id']] ?? [], true);
            }

            $ledgerPage   = array_map(static fn (array $p): array => ['key' => $p['key'], 'id' => 'topic_id=' . $p['topic_id'] . ',lang=' . $p['lang']], $parsed);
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
                        'id'         => 'topic_id=' . $p['topic_id'] . ',lang=' . $p['lang'],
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
     * @param array<int, int> $topicIds
     *
     * @return array<int, array<int, string>>
     */
    private function loadSourceLangsByTopicId(array $topicIds): array
    {
        if ($topicIds === []) {
            return [];
        }

        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        /** @var array<int, array{content_id: int, lang_code: string}> $rows */
        $rows = $query->name('content_lang')->where('content_type', 'topic')->whereIn('content_id', $topicIds)->field('content_id, lang_code')->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $topicId            = (int) $row['content_id'];
            [$lang, ]           = self::resolveLang((string) $row['lang_code']);
            $result[$topicId][] = $lang;
        }

        return $result;
    }

    /**
     * @param array<int, int> $topicIds
     *
     * @return array<string, array<string, mixed>>
     */
    private function loadTargetRowsByTopicIds(array $topicIds): array
    {
        if ($topicIds === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('topic_i18n')->whereIn('topic_id', $topicIds)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $key          = $row['topic_id'] . ':' . $row['lang'];
            $result[$key] = self::attributesForHash($row);
        }

        return $result;
    }

    /** @return array<int, int> */
    private function loadTopicIds(): array
    {
        /** @var array<int, int|string> $ids */
        $ids = Db::name('topic')->column('id');

        return array_map('intval', $ids);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        return I18nExtraFields::forHash('topic', array_intersect_key($row, array_flip([...['topic_id', 'lang', 'name', 'sub', 'blurb', 'seo_key', 'seo_des', 'seo_title', 'content', 'status', 'source'], ...I18nExtraFields::columns('topic')])));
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
            ->where('content_type', 'topic')
            ->where('id', '>', $afterId)
            ->order('id', 'asc')
            ->limit(self::CHUNK_SIZE)
            ->select()
            ->toArray();
    }

    // ---- 单行转换 ----

    /**
     * @param array<string, mixed> $row
     * @param array<int, int>      $topicIds 目标 topic 表现有 id 集合
     * @param array<string, mixed> $counters
     *
     * @return array{key: string, attributes: array<string, mixed>}|null
     */
    public function transformRow(array $row, array $topicIds, Report $report, array &$counters): ?array
    {
        $sourceId = (int) $row['id'];
        $topicId  = (int) $row['content_id'];

        if (!in_array($topicId, $topicIds, true)) {
            $report->warn($this->name(), ReportCode::TOPIC_I18N_ORPHAN, 'mac_content_lang', $sourceId, "content_id={$topicId} 在目标 topic 表不存在，已跳过、不写入");

            return null;
        }

        [$lang, $isSupported] = self::resolveLang((string) $row['lang_code']);

        if (mb_strlen($lang) > self::LANG_MAX_LENGTH) {
            $report->error($this->name(), ReportCode::TOPIC_I18N_LANG_TOO_LONG, 'mac_content_lang', $sourceId, "lang_code='{$row['lang_code']}' 处理后为 '{$lang}'，超过 topic_i18n.lang 列宽 12，已跳过、不写入");

            return null;
        }

        if (!$isSupported) {
            $counters['lang_unrecognized'][$lang] = ($counters['lang_unrecognized'][$lang] ?? 0) + 1;
        }

        $decoded = json_decode((string) $row['data'], true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            $report->warn($this->name(), ReportCode::TOPIC_I18N_DATA_DECODE_FAILED, 'mac_content_lang', $sourceId, 'data 不是合法 JSON，已跳过、不写入');

            return null;
        }

        $fields = ['name' => '', 'sub' => '', 'blurb' => '', 'seo_key' => '', 'seo_des' => '', 'seo_title' => '', 'content' => ''];
        foreach ($decoded as $key => $value) {
            // ：v10 补充字段由 I18nExtraFields 统一取（下方 extract()），不计入「无法映射」。
            if (array_key_exists($key, I18nExtraFields::map('topic'))) {
                continue;
            }
            if (!array_key_exists($key, self::DATA_KEY_MAP)) {
                $counters['key_unmapped'][$key] = ($counters['key_unmapped'][$key] ?? 0) + 1;

                continue;
            }

            $target          = self::DATA_KEY_MAP[$key];
            $fields[$target] = is_string($value) ? $value : (string) json_encode($value);
        }

        foreach (['name', 'sub', 'blurb', 'seo_key', 'seo_des', 'seo_title'] as $field) {
            if (mb_strlen($fields[$field]) > self::STRING_MAX_LENGTHS[$field]) {
                $fields[$field] = mb_substr($fields[$field], 0, self::STRING_MAX_LENGTHS[$field]);
            }
        }

        $fields['content'] = HtmlSanitizer::purify($fields['content']);

        $attributes = [
            'topic_id'  => $topicId,
            'lang'      => $lang,
            'name'      => $fields['name'],
            'sub'       => $fields['sub'],
            'blurb'     => $fields['blurb'],
            'seo_key'   => $fields['seo_key'],
            'seo_des'   => $fields['seo_des'],
            'seo_title' => $fields['seo_title'],
            'content'   => $fields['content'],
            'status'    => (int) $row['status'],
            'source'    => (string) $row['source'],
        ] + I18nExtraFields::extract('topic', $decoded);

        return ['key' => $topicId . ':' . $lang, 'attributes' => $attributes];
    }

    /** @return array<int, string> */
    private static function supportedLangs(): array
    {
        return ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'];
    }

    /**
     * @return array{0: string, 1: bool}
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
        $query = Db::name('topic_i18n');
        $query->duplicate(['name', 'sub', 'blurb', 'seo_key', 'seo_des', 'seo_title', 'content', ...I18nExtraFields::columns('topic'), 'status', 'source', 'updated_at'])->insert([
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
            $report->warn($this->name(), ReportCode::TOPIC_I18N_LANG_UNRECOGNIZED, 'mac_content_lang', 0, "语种 '{$lang}' 不在 9 语言集合内，已照原样入库，出现 {$count} 次");
        }
        foreach ($keyUnmapped as $key => $count) {
            $report->warn($this->name(), ReportCode::TOPIC_I18N_KEY_UNMAPPED, 'mac_content_lang', 0, "data JSON 键 '{$key}' 无法映射，已丢弃，出现 {$count} 次");
        }
    }
}
