<?php

declare(strict_types=1);

namespace migration\step;

use app\common\util\CacheKey;
use migration\ChunkConfigurable;
use migration\ProgressReporting;
use migration\Report;
use migration\ReportCode;
use migration\ReportsProgress;
use migration\Step;
use migration\support\Convert;
use migration\support\I18nExtraFields;
use migration\support\Ledger;
use migration\support\RowHash;
use migration\support\V10Tables;
use think\facade\Db;

final class ContentI18nStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const TYPES = ['type', 'manga', 'live', 'link', 'task'];
    private const MAP   = [
        'type' => ['type_name' => 'name', 'type_title' => 'seo_title', 'type_key' => 'seo_key', 'type_des' => 'seo_des', 'type_extend' => 'extend'],
        // ：manga_tag/manga_class（v10 `mac_content_lang_fields()`），v10 写入时过 `mac_filter_xss()`，这里去标签（见 I18nExtraFields）。
        'manga' => ['manga_name' => 'name', 'manga_sub' => 'sub', 'manga_remarks' => 'remarks', 'manga_blurb' => 'blurb', 'manga_content' => 'content', 'manga_tag' => 'tag', 'manga_class' => 'class'],
        'live'  => ['live_name' => 'name', 'live_sub' => 'sub', 'live_blurb' => 'blurb', 'live_content' => 'content'],
        'link'  => ['link_name' => 'name'],
        'task'  => ['task_name' => 'name', 'task_desc' => 'description'],
    ];
    private const PARENT   = ['type' => 'type', 'manga' => 'manga', 'live' => 'live', 'link' => 'link', 'task' => 'task'];
    private int $chunkSize = 500;

    public function __construct(private readonly string $type, private readonly CacheKey $cacheKey)
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('unsupported content i18n type');
        }
    }
    public function name(): string
    {
        return $this->type . '_i18n';
    }

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(1, min(2000, $chunkSize));
    }

    public function precheck(Report $report): void
    {
        if (!V10Tables::exists('content_lang')) {
            return;
        }
        if (!$this->guard($report)) {
            return;
        }
        $cursor = 0;
        while (($rows = $this->sourceRows($cursor)) !== []) {
            $parentIds = $this->parentIds($rows);
            foreach ($rows as $row) {
                $this->transform($row, $report, $parentIds);
            }
            $cursor = (int) $rows[array_key_last($rows)]['id'];
        }
    }
    public function run(Report $report): void
    {
        if (!V10Tables::exists('content_lang')) {
            return;
        }
        if (!$this->guard($report)) {
            return;
        }
        $cursor = 0;
        while (true) {
            $rows = $this->sourceRows($cursor);
            if ($rows === []) {
                break;
            }
            $this->tickProgress(count($rows));
            $items     = [];
            $parentIds = $this->parentIds($rows);
            foreach ($rows as $row) {
                $item = $this->transform($row, $report, $parentIds);
                if ($item !== null) {
                    $items[$item['key']] = $item;
                }
            }
            $hashes = (new Ledger())->tableGetHashes($this->name(), array_keys($items));
            Db::transaction(function () use ($items, $hashes): void {
                $ledger = new Ledger();
                $put    = [];
                foreach ($items as $key => $item) {
                    $hash      = RowHash::compute(I18nExtraFields::forHash($this->type, $item['attributes']));
                    $put[$key] = $hash;
                    if (($hashes[$key] ?? null) === $hash) {
                        continue;
                    }
                    /** @var \think\db\Query $query */
                    $query = Db::name($this->name());
                    $query->duplicate(array_keys($item['attributes']))->insert($item['attributes']);
                }
                $ledger->tablePutRows($this->name(), $put);
            });
            $cursor = (int) $rows[array_key_last($rows)]['id'];
        }
        $this->cacheKey->bumpDomain($this->type);
    }
    /** @return array<int, array<string,mixed>> */
    private function sourceRows(int $cursor): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        $query      = $connection->newQuery();
        return $query->name('content_lang')->where('content_type', $this->type)->where('id', '>', $cursor)->order('id')->limit($this->chunkSize)->select()->toArray();
    }
    /**
     * @param array<string, mixed> $row
     * @param array<int, bool>|null $parentIds
     * @return array{key:string,attributes:array<string,mixed>}|null
     */
    public function transform(array $row, Report $report, ?array $parentIds = null): ?array
    {
        $id           = (int) $row['content_id'];
        $parentExists = $parentIds === null
            ? Db::name(self::PARENT[$this->type])->where('id', $id)->count() > 0
            : isset($parentIds[$id]);
        if (!$parentExists) {
            $report->warn($this->name(), ReportCode::CONTENT_I18N_ORPHAN, 'mac_content_lang', (int) $row['id'], "content_id={$id} 在目标主表不存在");
            return null;
        }
        $raw       = trim((string) $row['lang_code']);
        $lang      = Convert::normalizeLang($raw);
        $supported = ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'];
        if (!in_array($lang, $supported, true)) {
            $lang = $raw;
        }
        if ($lang === '' || mb_strlen($lang) > 12) {
            $report->error($this->name(), ReportCode::CONTENT_I18N_LANG_TOO_LONG, 'mac_content_lang', (int) $row['id'], '语言代码超过列宽');
            return null;
        }
        if (!in_array($lang, $supported, true)) {
            $report->warn($this->name(), ReportCode::CONTENT_I18N_LANG_UNRECOGNIZED, 'mac_content_lang', (int) $row['id'], "语种 {$raw} 不在支持集合");
        }
        $data = json_decode((string) $row['data'], true);
        if (!is_array($data)) {
            $report->warn($this->name(), ReportCode::CONTENT_I18N_DATA_DECODE_FAILED, 'mac_content_lang', (int) $row['id'], 'data 不是合法 JSON 数组或对象');
            return null;
        }
        $attributes = [$this->type . '_id' => $id, 'lang' => $lang, 'status' => (int) $row['status'], 'source' => (string) $row['source'], 'updated_at' => Convert::unixToDatetime((int) $row['update_time'])];
        if (mb_strlen((string) $row['source']) > 10 || (int) $row['status'] < 0 || (int) $row['status'] > 255) {
            $report->warn($this->name(), ReportCode::CONTENT_I18N_DATA_DECODE_FAILED, 'mac_content_lang', (int) $row['id'], '译文元信息超出目标列范围');
            return null;
        }
        foreach (self::MAP[$this->type] as $target) {
            $attributes[$target] = $target === 'extend' ? null : '';
        }
        foreach (self::MAP[$this->type] as $source => $target) {
            if (!array_key_exists($source, $data)) {
                continue;
            }
            $value = $data[$source];
            if ($target === 'extend') {
                if (is_string($value)) {
                    $value = json_decode($value, true);
                }
                if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                    $report->warn($this->name(), ReportCode::CONTENT_I18N_DATA_DECODE_FAILED, 'mac_content_lang', (int) $row['id'], 'type_extend 不是 JSON 对象');
                    return null;
                }
                ksort($value);
                $value = (string) json_encode((object) $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } else {
                if (!is_scalar($value) && $value !== null) {
                    $report->warn($this->name(), ReportCode::CONTENT_I18N_DATA_DECODE_FAILED, 'mac_content_lang', (int) $row['id'], "字段 {$source} 必须是标量");
                    return null;
                }
                $value = (string) $value;
                $value = I18nExtraFields::strip($this->type, $target, $value);
                $limit = match ($target) {
                    'name' => match ($this->type) {
                        'type', 'link' => 60, 'task' => 100, default => 255
                    },
                    'remarks' => 100,
                    'content' => $this->type === 'live' ? 65535 : 16777215,
                    default   => 255,
                };
                $length = $target === 'content' ? strlen($value) : mb_strlen($value);
                $unit   = $target === 'content' ? '字节' : '字符';
                if ($length > $limit) {
                    $report->warn($this->name(), ReportCode::CONTENT_I18N_FIELD_TOO_LONG, 'mac_content_lang', (int) $row['id'], "字段 {$source} 超过 {$limit} {$unit}，整行跳过");
                    return null;
                }
            }
            $attributes[$target] = $value;
        }
        foreach ($data as $key => $_) {
            if (!array_key_exists($key, self::MAP[$this->type])) {
                $report->warn($this->name(), ReportCode::CONTENT_I18N_KEY_UNMAPPED, 'mac_content_lang', (int) $row['id'], "未知字段 {$key}");
            }
        }
        return ['key' => $id . ':' . $lang, 'attributes' => $attributes];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, bool>
     */
    private function parentIds(array $rows): array
    {
        $ids      = array_map(static fn (array $row): int => (int) $row['content_id'], $rows);
        $existing = Db::name(self::PARENT[$this->type])->whereIn('id', $ids)->column('id');
        $result   = [];
        foreach ($existing as $id) {
            $result[(int) $id] = true;
        }
        return $result;
    }
    private function guard(Report $report): bool
    {
        $table = $this->name();
        /** @var \think\db\Query $query */
        $query = Db::name($table);
        if (!$query->getTableFields()) {
            $report->error($this->name(), ReportCode::CONTENT_I18N_TABLE_MISSING, $table, 0, '目标译文表不存在');
            return false;
        }
        $ledger = new Ledger();
        if (Db::name($table)->count() > 0 && $ledger->tableIsEmpty($this->name())) {
            $report->error($this->name(), ReportCode::TARGET_NOT_EMPTY, 'mac_content_lang', 0, '目标表有数据但没有迁移账本');
            return false;
        }
        $ok         = $this->checkCollisions($report);
        $cursorId   = 0;
        $cursorLang = '';
        while (true) {
            $target = Db::name($table)->where(function (\think\db\Query $query) use ($cursorId, $cursorLang): void {
                $query->where($this->type . '_id', '>', $cursorId)
                    ->whereOr(function (\think\db\Query $query) use ($cursorId, $cursorLang): void {
                        $query->where($this->type . '_id', $cursorId)->where('lang', '>', $cursorLang);
                    });
            })->order($this->type . '_id')->order('lang')->limit($this->chunkSize)->select()->toArray();
            if ($target === []) {
                break;
            }
            $hashes = $ledger->tableGetHashes($this->name(), array_map(fn (array $row): string => $row[$this->type . '_id'] . ':' . $row['lang'], $target));
            foreach ($target as $row) {
                $key = $row[$this->type . '_id'] . ':' . $row['lang'];
                if (!isset($hashes[$key]) || !$this->sourceExists((int) $row[$this->type . '_id'], (string) $row['lang'])) {
                    $report->error($this->name(), ReportCode::TARGET_NOT_EMPTY, $table, $key, '目标译文行不在账本或源译文已删除');
                    $ok = false;
                    continue;
                }
                if (RowHash::compute(I18nExtraFields::forHash($this->type, $this->hashAttributes($row))) !== $hashes[$key]) {
                    $report->error($this->name(), ReportCode::TARGET_MODIFIED, $table, $key, '目标译文已被修改');
                    $ok = false;
                }
            }
            $last       = $target[array_key_last($target)];
            $cursorId   = (int) $last[$this->type . '_id'];
            $cursorLang = (string) $last['lang'];
        }
        $after = '';
        while (($page = $ledger->tablePageAfter($this->name(), $after, 500)) !== []) {
            foreach ($page as $entry) {
                [$id, $lang]  = array_pad(explode(':', $entry['rkey'], 2), 2, '');
                $exists       = Db::name($table)->where($this->type . '_id', (int) $id)->where('lang', $lang)->count() > 0;
                $sourceExists = $this->sourceExists((int) $id, $lang);
                if (!$exists && $sourceExists) {
                    $report->error($this->name(), ReportCode::TARGET_DELETED, $table, $entry['rkey'], '账本行对应目标译文已被删除');
                    $ok = false;
                }
            }
            $after = $page[array_key_last($page)]['rkey'];
        }
        return $ok;
    }

    private function sourceExists(int $id, string $lang): bool
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        $cursor     = 0;
        while (true) {
            $rows = $connection->newQuery()->name('content_lang')->where('content_type', $this->type)
                ->where('content_id', $id)->where('id', '>', $cursor)->order('id')->limit($this->chunkSize)->field('id,lang_code')->select()->toArray();
            if ($rows === []) {
                return false;
            }
            foreach ($rows as $row) {
                if (self::resolveLang((string) $row['lang_code']) === $lang) {
                    return true;
                }
            }
            $cursor = (int) $rows[array_key_last($rows)]['id'];
        }
    }

    private static function resolveLang(string $raw): string
    {
        $normalized = Convert::normalizeLang($raw);
        return in_array($normalized, ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'], true) ? $normalized : trim($raw);
    }

    private function checkCollisions(Report $report): bool
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        $cursorId   = 0;
        $cursorRow  = 0;
        $lastId     = null;
        $langs      = [];
        $ok         = true;
        while (true) {
            $rows = $connection->newQuery()->name('content_lang')->where('content_type', $this->type)
                ->where(function (\think\db\Query $query) use ($cursorId, $cursorRow): void {
                    $query->where('content_id', '>', $cursorId)->whereOr(function (\think\db\Query $query) use ($cursorId, $cursorRow): void {
                        $query->where('content_id', $cursorId)->where('id', '>', $cursorRow);
                    });
                })->field('id,content_id,lang_code')->order('content_id')->order('id')->limit($this->chunkSize)->select()->toArray();
            if ($rows === []) {
                return $ok;
            }
            foreach ($rows as $row) {
                $id = (int) $row['content_id'];
                if ($lastId !== $id) {
                    $langs  = [];
                    $lastId = $id;
                }
                $lang = self::resolveLang((string) $row['lang_code']);
                if (isset($langs[$lang])) {
                    $report->error($this->name(), ReportCode::CONTENT_I18N_KEY_COLLISION, 'mac_content_lang', (int) $row['id'], "规范化语言键 {$id}:{$lang} 重复");
                    $ok = false;
                }
                $langs[$lang] = true;
            }
            $last      = $rows[array_key_last($rows)];
            $cursorId  = (int) $last['content_id'];
            $cursorRow = (int) $last['id'];
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hashAttributes(array $row): array
    {
        $keys = array_merge([$this->type . '_id', 'lang', 'status', 'source', 'updated_at'], array_values(self::MAP[$this->type]));
        return array_intersect_key($row, array_flip($keys));
    }
}
