<?php

declare(strict_types=1);

namespace migration\step;

use migration\ChunkConfigurable;
use migration\ProgressReporting;
use migration\Report;
use migration\ReportCode;
use migration\ReportsProgress;
use migration\Step;
use migration\support\ChunkedTargetGuard;
use migration\support\Convert;
use migration\support\Ledger;
use migration\support\PrecheckLookup;
use migration\support\RowHash;
use think\facade\Db;

/**
 * `mac_ulog` → `user_record`，按行为业务键幂等迁移。
 *
 * ：v10 `mac_ulog` 没有唯一键，并发写入会留下同键多行；v11 `user_record` 有 `uk_user_obj`，文章 `sid=1`
 * 归一为 0 后也会撞键。v10 读这条记录时取最新一行、不累加（`application/common/model/Ulog.php:391`
 * `order('ulog_touch desc,ulog_time desc,ulog_id desc')`，`application/api/controller/Ulog.php:122` `ulog_time desc`），
 * 所以同键多行整行取这个排序下的第一行：先在源库查出全部重复键，扫描时这些键的行只在内存里留最优的一行，
 * 扫描结束后统一写入（内存与重复键数量成正比），并报 `ulog_merged`。
 */
final class UlogStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 500;
    private int $chunkSize      = self::DEFAULT_CHUNK;

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(1, min(2000, $chunkSize));
    }

    public function name(): string
    {
        return 'ulog';
    }

    public function precheck(Report $report): void
    {
        $this->guard($report);

        // ：与 run() 同一个逐行转换（transformRow），只是不写库；上游步骤的产出取 PrecheckLookup（目标库此刻可能还是空的）。
        $users      = PrecheckLookup::ids('user');
        $contentIds = [];
        foreach ([1 => 'vod', 2 => 'art', 3 => 'topic', 8 => 'actor', 9 => 'role', 11 => 'website', 12 => 'manga'] as $mid => $table) {
            $contentIds[$mid] = PrecheckLookup::ids($table);
        }
        $cursor = 0;
        while (($rows = $this->fetchSourceChunk($cursor)) !== []) {
            foreach ($rows as $row) {
                $this->transformRow($row, $users, $contentIds, $report);
            }
            $cursor = (int) $rows[array_key_last($rows)]['ulog_id'];
        }
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report)) {
            return;
        }

        /** @var array<int, bool> $users */
        $users         = array_fill_keys(array_map('intval', Db::name('user')->column('id')), true);
        $contentIds    = $this->loadContentIds();
        $duplicateKeys = $this->loadDuplicateKeys();
        /** @var array<string, array{rank: array{int, int, int}, item: array{key: string, attributes: array<string, int|string|null>}}> $latest */
        $latest = [];
        $ledger = new Ledger();
        $cursor = 0;
        while (true) {
            $rows = $this->fetchSourceChunk($cursor);
            if ($rows === []) {
                break;
            }
            $this->tickProgress(count($rows));
            $items = [];
            foreach ($rows as $row) {
                $item = $this->transformRow($row, $users, $contentIds, $report);
                if ($item === null) {
                    continue;
                }
                if (!isset($duplicateKeys[$item['key']])) {
                    $items[] = $item;

                    continue;
                }
                $rank = [(int) ($row['ulog_touch'] ?? 0), (int) ($row['ulog_time'] ?? 0), (int) ($row['ulog_id'] ?? 0)];
                if (!isset($latest[$item['key']]) || $rank > $latest[$item['key']]['rank']) {
                    $latest[$item['key']] = ['rank' => $rank, 'item' => $item];
                }
            }
            $this->writeItems($items, $ledger);
            $cursor = (int) $rows[array_key_last($rows)]['ulog_id'];
        }

        foreach (array_chunk($latest, max(1, $this->chunkSize)) as $chunk) {
            $this->writeItems(array_column($chunk, 'item'), $ledger);
        }
        if ($latest !== []) {
            $mergedRows = 0;
            foreach (array_keys($latest) as $key) {
                $mergedRows += $duplicateKeys[$key] - 1;
            }
            $groups = count($latest);
            $report->info($this->name(), ReportCode::ULOG_MERGED, 'mac_ulog', 0, "同一业务键的多行记录共 {$groups} 组，按 v10 取最新一行（ulog_touch、ulog_time、ulog_id 依次比较）合并，{$mergedRows} 行被合并");
        }
    }

    /** @param array<int, array{key: string, attributes: array<string, int|string|null>}> $items */
    private function writeItems(array $items, Ledger $ledger): void
    {
        Db::transaction(function () use ($items, $ledger): void {
            foreach ($items as $item) {
                /** @var \think\db\Query $query */
                $query = Db::name('user_record');
                $query->duplicate(['points', 'position', 'duration', 'touch', 'created_at'])->insert($item['attributes']);
                $ledger->tablePutRows($this->name(), [$item['key'] => RowHash::compute($item['attributes'])]);
            }
        });
    }

    /**
     * 源库里落到同一个 v11 业务键（文章 `sid=1` 与 `transformRow()` 同样归一为 0）的行数大于 1 的键 → 行数。
     *
     * @return array<string, int>
     */
    private function loadDuplicateKeys(): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        $rows  = $query->name('ulog')
            ->field('user_id, ulog_mid, ulog_type, ulog_rid, CASE WHEN ulog_mid = 2 AND ulog_sid = 1 THEN 0 ELSE ulog_sid END AS nsid, ulog_nid, COUNT(*) AS c')
            ->group('user_id, ulog_mid, ulog_type, ulog_rid, nsid, ulog_nid')
            ->having('COUNT(*) > 1')
            ->select()->toArray();
        $result = [];
        foreach ($rows as $row) {
            $key          = implode(':', [(int) $row['user_id'], (int) $row['ulog_mid'], (int) $row['ulog_type'], (int) $row['ulog_rid'], (int) $row['nsid'], (int) $row['ulog_nid']]);
            $result[$key] = (int) $row['c'];
        }

        return $result;
    }

    /**
     * @param array<string, mixed>         $row
     * @param array<int, bool>             $users
     * @param array<int, array<int, bool>> $contentIds
     * @return array{key: string, attributes: array<string, int|string|null>}|null
     */
    public function transformRow(array $row, array $users, array $contentIds, Report $report): ?array
    {
        $id     = (int) ($row['ulog_id'] ?? 0);
        $userId = (int) ($row['user_id'] ?? 0);
        if ($id <= 0 || $userId <= 0 || !isset($users[$userId])) {
            $report->warn($this->name(), ReportCode::ULOG_USER_ORPHAN, 'mac_ulog', $id, "user_id={$userId} 在目标 user 表不存在，已跳过");
            return null;
        }
        $mid = (int) ($row['ulog_mid'] ?? 0);
        $rid = (int) ($row['ulog_rid'] ?? 0);
        if (!isset($contentIds[$mid][$rid])) {
            $report->warn($this->name(), ReportCode::ULOG_CONTENT_ORPHAN, 'mac_ulog', $id, "mid={$mid}, rid={$rid} 在目标内容表不存在，已跳过");
            return null;
        }
        $sid = (int) ($row['ulog_sid'] ?? 0);
        if ($mid === 2 && $sid === 1) {
            $sid = 0;
        }
        $attributes = [
            'user_id'    => $userId, 'mid' => $mid, 'type' => (int) ($row['ulog_type'] ?? 1),
            'rid'        => $rid, 'sid' => $sid, 'nid' => (int) ($row['ulog_nid'] ?? 0),
            'points'     => (int) ($row['ulog_points'] ?? 0), 'position' => (int) ($row['ulog_point'] ?? 0),
            'duration'   => (int) ($row['ulog_duration'] ?? 0), 'touch' => (int) ($row['ulog_touch'] ?? 0),
            'created_at' => Convert::unixToDatetime((int) ($row['ulog_time'] ?? 0)),
        ];
        $key = implode(':', [$userId, $mid, $attributes['type'], $rid, $sid, $attributes['nid']]);
        return ['key' => $key, 'attributes' => $attributes];
    }

    private function guard(Report $report): bool
    {
        $ledger = new Ledger();
        if (!ChunkedTargetGuard::checkEmptyLedgerButNonEmptyTarget($report, $this->name(), 'mac_ulog', Db::name('user_record')->count() > 0, $ledger->tableIsEmpty($this->name()))) {
            return false;
        }
        if ($ledger->tableIsEmpty($this->name())) {
            return true;
        }

        $ok     = true;
        $cursor = 0;
        while (true) {
            $targetPage = $this->targetRowsPageAfterId($cursor);
            if ($targetPage === []) {
                break;
            }
            $parsed       = array_map(fn (array $row): array => $this->parseKey($this->recordKey($row)), $targetPage);
            $keys         = array_map(static fn (array $item): string => $item['key'], $parsed);
            $ledgerHashes = $ledger->tableGetHashes($this->name(), $keys);
            $sourceExists = $this->sourceKeys($parsed);
            $guardPage    = array_map(fn (array $row): array => [
                'key'        => $this->recordKey($row),
                'id'         => (int) $row['id'],
                'attributes' => $this->recordAttributes($row),
            ], $targetPage);
            $ok     = ChunkedTargetGuard::checkTargetPage($report, $this->name(), 'mac_ulog', $guardPage, $ledgerHashes, $sourceExists) && $ok;
            $cursor = (int) $targetPage[array_key_last($targetPage)]['id'];
        }

        $afterKey = '';
        while (true) {
            $page = $ledger->tablePageAfter($this->name(), $afterKey, $this->chunkSize);
            if ($page === []) {
                break;
            }
            $keys = array_column($page, 'rkey');
            /** @var array<int, array{key: string, user_id: int, mid: int, type: int, rid: int, sid: int, nid: int}> $parsed */
            $parsed      = array_map(fn (string $key): array => $this->parseKey($key), $keys);
            $targetRows  = $this->targetRowsForKeys($parsed);
            $targetByKey = [];
            foreach ($targetRows as $row) {
                $key               = $this->recordKey($row);
                $targetByKey[$key] = $this->recordAttributes($row);
            }
            $sourceByKey  = $this->sourceKeys($parsed);
            $sourceExists = [];
            $targetExists = [];
            foreach ($parsed as $item) {
                $sourceExists[$item['key']] = isset($sourceByKey[$item['key']]);
                $targetExists[$item['key']] = isset($targetByKey[$item['key']]);
            }
            $ledgerHashes = array_column($page, 'hash', 'rkey');
            $ledgerPage   = array_map(static fn (array $item): array => ['key' => $item['key'], 'id' => $item['key']], $parsed);
            $ok           = ChunkedTargetGuard::checkLedgerPage($report, $this->name(), 'mac_ulog', $ledgerPage, $sourceExists, $targetExists) && $ok;
            $afterKey     = $page[array_key_last($page)]['rkey'];
        }

        return $ok;
    }

    /** @return array{key: string, user_id: int, mid: int, type: int, rid: int, sid: int, nid: int} */
    private function parseKey(string $key): array
    {
        $parts = array_map('intval', explode(':', $key));
        return ['key' => $key, 'user_id' => $parts[0], 'mid' => $parts[1], 'type' => $parts[2], 'rid' => $parts[3], 'sid' => $parts[4], 'nid' => $parts[5]];
    }

    /** @return array<int, array<string, mixed>> */
    private function targetRowsPageAfterId(int $cursor): array
    {
        /** @var \think\db\Query $query */
        $query = Db::name('user_record');
        return $query->where('id', '>', $cursor)->order('id', 'asc')->limit($this->chunkSize)->select()->toArray();
    }

    /**
     * @param array<int, array{key: string, user_id: int, mid: int, type: int, rid: int, sid: int, nid: int}> $keys
     * @return array<string, bool>
     */
    private function sourceKeys(array $keys): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var array<string, bool> $result */
        $result = [];
        foreach ($keys as $item) {
            /** @var \think\db\Query $query */
            $query         = $connection->newQuery();
            $sidCandidates = $item['mid'] === 2 && $item['sid'] === 0 ? [0, 1] : [$item['sid']];
            if ($query->name('ulog')->where('user_id', $item['user_id'])->where('ulog_mid', $item['mid'])->where('ulog_type', $item['type'])->where('ulog_rid', $item['rid'])->whereIn('ulog_sid', $sidCandidates)->where('ulog_nid', $item['nid'])->count() > 0) {
                $result[$item['key']] = true;
            }
        }
        return $result;
    }

    /**
     * @param array<int, array{key: string, user_id: int, mid: int, type: int, rid: int, sid: int, nid: int}> $keys
     * @return array<int, array<string, mixed>>
     */
    private function targetRowsForKeys(array $keys): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = [];
        foreach ($keys as $item) {
            /** @var \think\db\Query $query */
            $query = Db::name('user_record');
            $row   = $query->where('user_id', $item['user_id'])->where('mid', $item['mid'])->where('type', $item['type'])->where('rid', $item['rid'])->where('sid', $item['sid'])->where('nid', $item['nid'])->find();
            if (is_array($row)) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function recordAttributes(array $row): array
    {
        /** @var array<string, mixed> $attributes */
        $attributes = array_intersect_key($row, array_flip(['user_id', 'mid', 'type', 'rid', 'sid', 'nid', 'points', 'position', 'duration', 'touch', 'created_at']));
        return $attributes;
    }

    /** @param array<string, mixed> $row */
    private function recordKey(array $row): string
    {
        return implode(':', [(int) $row['user_id'], (int) $row['mid'], (int) $row['type'], (int) $row['rid'], (int) $row['sid'], (int) $row['nid']]);
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchSourceChunk(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        return $query->name('ulog')->where('ulog_id', '>', $afterId)->order('ulog_id', 'asc')->limit($this->chunkSize)->select()->toArray();
    }

    /** @return array<int, array<int, bool>> */
    private function loadContentIds(): array
    {
        $result = [];
        foreach ([1 => 'vod', 2 => 'art', 3 => 'topic', 8 => 'actor', 9 => 'role', 11 => 'website', 12 => 'manga'] as $mid => $table) {
            $result[$mid] = array_fill_keys(array_map('intval', Db::name($table)->column('id')), true);
        }
        return $result;
    }
}
