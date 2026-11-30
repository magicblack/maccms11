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
use migration\support\ChunkedTargetGuard;
use migration\support\Convert;
use migration\support\Ledger;
use migration\support\LiveFactorySeed;
use migration\support\RowHash;
use think\facade\Db;

/**
 * `mac_live_category` → `live_category`（阶段 4E 计划做法「live_category /
 * live」段）。`name`/`en`/`sort`/`status` 直搬，`en` 原样（不重新生成拼音）。
 * 无 tag/class/i18n/分类关联。
 */
final class LiveCategoryStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 500;
    private const MIN_CHUNK     = 1;
    private const MAX_CHUNK     = 2000;

    /** @var array<string, int> v11 live_category 表字符串列宽。 */
    private const STRING_MAX_LENGTHS = ['name' => 100, 'en' => 100, 'pic' => 1024];

    /** @var array<int, string> */
    private const LIVE_CATEGORY_COLUMNS = ['id', 'name', 'en', 'pic', 'sort', 'status', 'created_at', 'updated_at'];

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
        return 'live_category';
    }

    public function precheck(Report $report): void
    {
        $this->guard($report, false);

        // ：与 run() 同一个逐行转换（transformRow），只是不写库。
        $cursor = 0;
        while (($rows = $this->fetchSourceChunk($cursor)) !== []) {
            foreach ($rows as $row) {
                $this->transformRow($row, $report);
            }
            $cursor = (int) $rows[array_key_last($rows)]['cate_id'];
        }
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report, true)) {
            return;
        }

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
                $items[] = $this->transformRow($row, $report);
            }

            $ids          = array_map(static fn (array $item): string => (string) $item['id'], $items);
            $ledgerHashes = $ledger->tableGetHashes($this->name(), $ids);

            $injector = $this->chunkFailureInjector;
            Db::transaction(function () use ($items, $chunkIndex, $ledger, $injector, $ledgerHashes): void {
                if ($injector !== null) {
                    $injector($chunkIndex);
                }

                $hashes = [];
                foreach ($items as $item) {
                    $id          = (string) $item['id'];
                    $newHash     = RowHash::compute($item);
                    $hashes[$id] = $newHash;

                    if (($ledgerHashes[$id] ?? null) === $newHash) {
                        continue;
                    }

                    /** @var \think\db\Query $query */
                    $query = Db::name('live_category');
                    $query->duplicate(array_diff(array_keys($item), ['id']))->insert($item);
                }
                $ledger->tablePutRows($this->name(), $hashes);
            });

            $cursor = (int) $rows[array_key_last($rows)]['cate_id'];
        }

        $this->cacheKey->bumpDomain('live');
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
        $sourceTable = 'mac_live_category';

        $targetNonEmpty = Db::name('live_category')->count() > 0;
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
            $page = Db::name('live_category')->where('id', '>', $cursor)->order('id', 'asc')->limit($pageSize)->select()->toArray();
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
                'attributes' => array_intersect_key($r, array_flip(self::LIVE_CATEGORY_COLUMNS)),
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
        $existing    = $query->name('live_category')->whereIn('cate_id', $ids)->column('cate_id');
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
        $existing    = Db::name('live_category')->whereIn('id', $ids)->column('id');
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

        return $query->name('live_category')->where('cate_id', '>', $afterId)->order('cate_id', 'asc')->limit($this->chunkSize)->select()->toArray();
    }

    // ---- 单行转换（纯函数，不接触数据库）----

    /**
     * @param array<string, mixed> $row v10 mac_live_category 一行
     *
     * @return array<string, mixed>
     */
    public function transformRow(array $row, Report $report): array
    {
        $id = (int) $row['cate_id'];

        return [
            'id'         => $id,
            'name'       => self::truncateAndWarn($report, $id, 'name', (string) $row['cate_name'], self::STRING_MAX_LENGTHS['name']),
            'en'         => self::truncateAndWarn($report, $id, 'en', (string) $row['cate_en'], self::STRING_MAX_LENGTHS['en']),
            'pic'        => self::truncateAndWarn($report, $id, 'pic', (string) $row['cate_pic'], self::STRING_MAX_LENGTHS['pic']),
            'sort'       => (int) $row['cate_sort'],
            'status'     => (int) $row['cate_status'],
            'created_at' => Convert::unixToDatetime((int) $row['cate_time_add']),
            'updated_at' => Convert::unixToDatetime((int) $row['cate_time']),
        ];
    }

    private static function truncateAndWarn(Report $report, int $cateId, string $field, string $value, int $maxLength): string
    {
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        $originalLength = mb_strlen($value);
        $report->warn('live_category', ReportCode::LIVE_CATEGORY_TEXT_TRUNCATED, 'mac_live_category', $cateId, "{$field} 原长度 {$originalLength} 超过 v11 列宽 {$maxLength}，已截断");

        return mb_substr($value, 0, $maxLength);
    }
}
