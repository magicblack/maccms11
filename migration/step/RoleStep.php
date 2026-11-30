<?php

declare(strict_types=1);

namespace migration\step;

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
 * `mac_role` → `role`（阶段 4E 计划做法「role」段）。公共口径与 `ActorStep`
 * 一致：分块处理、`ChunkedTargetGuard` 覆盖保护、账本按行哈希跳过未变化行。
 *
 * 与其它内容步骤的差异：
 * - `role_rid` → `vod_id`：目标 `vod` 表不存在该 id 时**整行跳过、不写入**
 *   （不写孤儿，与 art/manga「照写+warn」不同——计划原文明确要求跳过）；
 * - `role_actor` → `actor_name` **原样保留**，同时按 `actor.name` 精确字符串
 *   匹配回填 `actor_id`；匹配不到置 **0**（`role.actor_id` 列
 *   `NOT NULL DEFAULT 0`，注释「0=仅有姓名」，不是 NULL）；同名演员匹配到
 *   id 最小的一条，计入报告但不算错误；
 * - 无 `type_id`（mac_role 没有分类列），无 tag/class/分类，无关联内容。
 */
final class RoleStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 500;
    private const MIN_CHUNK     = 1;
    private const MAX_CHUNK     = 2000;

    /** @var array<string, int> v11 role 表字符串列宽。 */
    private const STRING_MAX_LENGTHS = [
        'actor_name' => 255, 'name' => 255, 'en' => 255, 'letter' => 1, 'color' => 6,
        'remarks'    => 100, 'pic' => 1024, 'tpl' => 30, 'jump_url' => 150,
    ];

    /** v11 `role` 表全部列（guard 阶段读回目标行时的裁剪列集合）。
     *
     * @var array<int, string>
     */
    private const ROLE_COLUMNS = [
        'id', 'vod_id', 'actor_id', 'actor_name', 'name', 'en', 'status', 'is_locked',
        'letter', 'color', 'remarks', 'pic', 'sort', 'level',
        'hits', 'hits_day', 'hits_week', 'hits_month', 'score', 'score_all', 'score_num',
        'up', 'down', 'tpl', 'jump_url', 'content', 'hits_at', 'made_at', 'created_at', 'updated_at',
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
        return 'role';
    }

    public function precheck(Report $report): void
    {
        $this->guard($report);

        // ：与 run() 同一个逐行转换（transformRow），只是不写库；上游步骤的产出取 PrecheckLookup（目标库此刻可能还是空的）。
        $vodIds        = array_keys(PrecheckLookup::ids('vod'));
        $actorIdByName = PrecheckLookup::actorIdByName();
        $counters      = self::freshCounters();
        $cursor        = 0;
        while (($rows = $this->fetchSourceChunk($cursor)) !== []) {
            foreach ($rows as $row) {
                $this->transformRow($row, $vodIds, $actorIdByName, $report, $counters);
            }
            $cursor = (int) $rows[array_key_last($rows)]['role_id'];
        }
        $this->emitAggregatedReports($report, $counters);
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report)) {
            return;
        }

        $vodIds        = $this->loadVodIds();
        $actorIdByName = $this->loadActorIdByName();
        $counters      = self::freshCounters();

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
                $item = $this->transformRow($row, $vodIds, $actorIdByName, $report, $counters);
                if ($item !== null) {
                    $items[] = $item;
                }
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

            $cursor = (int) $rows[array_key_last($rows)]['role_id'];
        }

        $this->cacheKey->bumpDomain('role');
        $this->emitAggregatedReports($report, $counters);
    }

    // ---- 目标库覆盖保护（同 ArtStep::guard()，仅表名/步骤名不同）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $pageSize    = 2000;
        $sourceTable = 'mac_role';

        $targetNonEmpty = Db::name('role')->count() > 0;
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
            $page = Db::name('role')->where('id', '>', $cursor)->order('id', 'asc')->limit($pageSize)->select()->toArray();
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
                'attributes' => array_intersect_key($r, array_flip(self::ROLE_COLUMNS)),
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
        $existing    = $query->name('role')->whereIn('role_id', $ids)->column('role_id');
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
        $existing    = Db::name('role')->whereIn('id', $ids)->column('id');
        $existingSet = array_flip(array_map('intval', $existing));

        $result = [];
        foreach ($ids as $id) {
            $result[(string) $id] = isset($existingSet[$id]);
        }

        return $result;
    }

    // ---- 源库分块读取 / 目标库辅助数据 ----

    /** @return array<int, array<string, mixed>> */
    private function fetchSourceChunk(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query->name('role')->where('role_id', '>', $afterId)->order('role_id', 'asc')->limit($this->chunkSize)->select()->toArray();
    }

    /** @return array<int, int> 目标 vod 表现有 id 集合 */
    private function loadVodIds(): array
    {
        /** @var array<int, int|string> $ids */
        $ids = Db::name('vod')->column('id');

        return array_map('intval', $ids);
    }

    /**
     * 按 `actor.name` 精确匹配回填 `actor_id`：同名演员匹配到 id 最小的一条
     * （计划「已知限制」）。
     *
     * @return array<string, int> name => 最小 id
     */
    private function loadActorIdByName(): array
    {
        /** @var array<int, array{id: int, name: string}> $rows */
        $rows = Db::name('actor')->field('id, name')->order('id', 'asc')->select()->toArray();

        return self::indexActorsByName($rows);
    }

    /**
     * 演员名 => id（同名取 id 最小的一个，空名跳过）。`loadActorIdByName()` 与预检的 {@see PrecheckLookup::actorIdByName()} 共用。
     *
     * @param array<int, array{id: int|string, name: string}> $rows 按 id 升序
     *
     * @return array<string, int>
     */
    public static function indexActorsByName(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            if ($name === '' || isset($result[$name])) {
                continue;
            }
            $result[$name] = (int) $row['id'];
        }

        return $result;
    }

    /**
     * 预检用：迁移时会写入的角色 id——与 `run()` 同一个 {@see self::transformRow()} 返回非 null 的行
     * （所属影片取 vod 步骤会写入的），诊断信息丢弃。
     *
     * @return array<int, int>
     */
    public function plannedIds(): array
    {
        $vodIds   = array_keys(PrecheckLookup::ids('vod'));
        $counters = self::freshCounters();
        $report   = new Report();
        $ids      = [];
        $cursor   = 0;
        while (($rows = $this->fetchSourceChunk($cursor)) !== []) {
            foreach ($rows as $row) {
                if ($this->transformRow($row, $vodIds, [], $report, $counters) !== null) {
                    $ids[] = (int) $row['role_id'];
                }
            }
            $cursor = (int) $rows[array_key_last($rows)]['role_id'];
        }

        return $ids;
    }

    // ---- 单行转换（纯函数，不接触数据库）----

    /**
     * @param array<string, mixed> $row v10 mac_role 一行
     * @param array<int, int>      $vodIds 目标 vod 表现有 id 集合
     * @param array<string, int>   $actorIdByName 目标 actor.name => id
     * @param array<string, mixed> $counters
     *
     * @return array{attributes: array<string, mixed>}|null
     */
    public function transformRow(array $row, array $vodIds, array $actorIdByName, Report $report, array &$counters): ?array
    {
        $id    = (int) $row['role_id'];
        $vodId = (int) $row['role_rid'];

        if (!in_array($vodId, $vodIds, true)) {
            $report->warn($this->name(), ReportCode::ROLE_VOD_ORPHAN, 'mac_role', $id, "role_rid={$vodId} 在目标 vod 表不存在，已跳过、不写入");

            return null;
        }

        $actorName = self::truncateAndWarn($report, $id, 'actor_name', (string) $row['role_actor'], self::STRING_MAX_LENGTHS['actor_name']);
        $actorId   = $actorIdByName[$actorName] ?? 0;
        if ($actorId === 0 && $actorName !== '') {
            ++$counters['actor_unmatched'];
        }

        $attributes = [
            'id'         => $id,
            'vod_id'     => $vodId,
            'actor_id'   => $actorId,
            'actor_name' => $actorName,
            'status'     => (int) $row['role_status'],
            'is_locked'  => (int) $row['role_lock'],
            'sort'       => (int) $row['role_sort'],
            'level'      => (int) $row['role_level'],
            'hits'       => (int) $row['role_hits'],
            'hits_day'   => (int) $row['role_hits_day'],
            'hits_week'  => (int) $row['role_hits_week'],
            'hits_month' => (int) $row['role_hits_month'],
            'score'      => (string) $row['role_score'],
            'score_all'  => (int) $row['role_score_all'],
            'score_num'  => (int) $row['role_score_num'],
            'up'         => (int) $row['role_up'],
            'down'       => (int) $row['role_down'],
            'hits_at'    => Convert::unixToDatetime((int) $row['role_time_hits']),
            'made_at'    => Convert::unixToDatetime((int) $row['role_time_make']),
            'created_at' => Convert::unixToDatetime((int) $row['role_time_add']),
            'updated_at' => Convert::unixToDatetime((int) $row['role_time']),
        ];

        $sourceColumnOf = [
            'name'  => 'role_name', 'en' => 'role_en', 'letter' => 'role_letter',
            'color' => 'role_color', 'remarks' => 'role_remarks', 'pic' => 'role_pic',
            'tpl'   => 'role_tpl',
        ];
        foreach ($sourceColumnOf as $target => $source) {
            $attributes[$target] = self::truncateAndWarn($report, $id, $target, (string) $row[$source], self::STRING_MAX_LENGTHS[$target]);
        }
        // ：v10 的图片同步失败标记（#err / #errYYYY-MM-DD）不进 v11 内容字段，失败态由 image_err_marker 步骤登记。
        $attributes['pic'] = ImageErrMarker::strip((string) $attributes['pic']);

        $jumpUrl = self::truncateAndWarn($report, $id, 'jump_url', (string) $row['role_jumpurl'], self::STRING_MAX_LENGTHS['jump_url']);
        if ($jumpUrl !== '' && !UrlSchemeGuard::isAllowedScheme($jumpUrl, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
            $report->warn($this->name(), ReportCode::ROLE_URL_SCHEME_REJECTED, 'mac_role', $id, '协议不合规，原值前 100 字符：' . mb_substr($jumpUrl, 0, 100) . '，已置空');
            $jumpUrl = '';
        }
        $attributes['jump_url'] = $jumpUrl;

        $rawContent = (string) $row['role_content'];
        $sanitized  = HtmlSanitizer::purify($rawContent);
        if ($sanitized !== $rawContent) {
            ++$counters['content_sanitized'];
        }
        $attributes['content'] = $sanitized;

        return ['attributes' => $attributes];
    }

    // ---- 写入（在调用方的分块事务内执行）----

    /**
     * @param array<string, mixed> $item
     */
    private function writeOne(array $item): void
    {
        $attributes = $item['attributes'];

        /** @var \think\db\Query $query */
        $query = Db::name('role');
        $query->duplicate(array_diff(array_keys($attributes), ['id']))->insert($attributes);
    }

    // ---- 聚合报告 ----

    /** @return array<string, mixed> */
    private static function freshCounters(): array
    {
        return [
            'content_sanitized' => 0,
            'actor_unmatched'   => 0,
        ];
    }

    /**
     * @param array<string, mixed> $counters
     */
    private function emitAggregatedReports(Report $report, array $counters): void
    {
        if ($counters['content_sanitized'] > 0) {
            $report->info($this->name(), ReportCode::ROLE_CONTENT_SANITIZED, 'mac_role', 0, "共 {$counters['content_sanitized']} 条角色介绍经 HtmlSanitizer 净化后与原值不同");
        }
        if ($counters['actor_unmatched'] > 0) {
            $report->info($this->name(), ReportCode::ROLE_ACTOR_UNMATCHED, 'mac_role', 0, "共 {$counters['actor_unmatched']} 条 role_actor 未能按姓名精确匹配到 actor，actor_id 已置 0");
        }
    }

    // ---- 纯工具函数 ----

    private static function truncateAndWarn(Report $report, int $roleId, string $field, string $value, int $maxLength): string
    {
        if (mb_strlen($value) <= $maxLength) {
            return $value;
        }

        $originalLength = mb_strlen($value);
        $report->warn('role', ReportCode::ROLE_TEXT_TRUNCATED, 'mac_role', $roleId, "{$field} 原长度 {$originalLength} 超过 v11 列宽 {$maxLength}，已截断");

        return mb_substr($value, 0, $maxLength);
    }
}
