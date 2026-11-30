<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\ChunkedTargetGuard;
use migration\support\Convert;
use migration\support\Ledger;
use migration\support\PrecheckLookup;
use migration\support\RowHash;
use think\facade\Db;

/**
 * `mac_vod_play_fail` → `vod_play_fail`（阶段 2E2 计划做法第 4 条）。排在
 * `vod` 之后（需要目标 `vod` 表已存在才能判断孤儿 `vod_id`）。
 *
 * 目标表的 `id` 是自增主键、与 v10 `fail_id` 无关，幂等键是业务唯一键
 * `(vod_id, sid, nid)`——账本业务键 `"<vod_id>:<sid>:<nid>"`。覆盖保护与
 * `VodI18nStep` 同一简化设计（见该类文档「已知限制」段落），本类不重复
 * 展开说明。
 *
 * 计划「已知限制」：迁移期间若 `buffer:flush`（2D1 播放失败缓冲批量刷写）
 * 也在写本表，本步骤不做互斥——迁移指南要求迁移前停掉 scheduler/worker。
 */
final class VodPlayFailStep implements Step
{
    private const CHUNK_SIZE = 2000;

    public function name(): string
    {
        return 'vod_play_fail';
    }

    public function precheck(Report $report): void
    {
        $this->guard($report);

        // ：与 run() 同一个逐行转换（transformRow），只是不写库；上游步骤的产出取 PrecheckLookup（目标库此刻可能还是空的）。
        $vodIds = array_keys(PrecheckLookup::ids('vod'));
        $cursor = 0;
        while (($rows = $this->fetchSourceChunk($cursor)) !== []) {
            foreach ($rows as $row) {
                $this->transformRow($row, $vodIds, $report);
            }
            $cursor = (int) $rows[array_key_last($rows)]['fail_id'];
        }
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report)) {
            return;
        }

        $vodIds = $this->loadVodIds();
        $ledger = new Ledger();

        $cursor = 0;
        while (true) {
            $rows = $this->fetchSourceChunk($cursor);
            if ($rows === []) {
                break;
            }

            $items = [];
            foreach ($rows as $row) {
                $item = $this->transformRow($row, $vodIds, $report);
                if ($item !== null) {
                    $items[] = $item;
                }
            }

            Db::transaction(function () use ($items, $ledger): void {
                $hashes = [];
                foreach ($items as $item) {
                    $this->writeOne($item);
                    $hashes[$item['key']] = RowHash::compute($item['attributes']);
                }
                $ledger->tablePutRows($this->name(), $hashes);
            });

            $cursor = (int) $rows[array_key_last($rows)]['fail_id'];
        }
    }

    // ---- 覆盖保护：以账本为驱动的分页扫描（同 VodI18nStep::guard()）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $sourceTable = 'mac_vod_play_fail';

        $targetNonEmpty = Db::name('vod_play_fail')->count() > 0;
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

            $parsed = [];
            foreach ($page as $entry) {
                [$vodIdStr, $sidStr, $nidStr] = array_pad(explode(':', $entry['rkey'], 3), 3, '0');
                $parsed[]                     = ['key' => $entry['rkey'], 'vod_id' => (int) $vodIdStr, 'sid' => (int) $sidStr, 'nid' => (int) $nidStr];
            }

            $vodIds            = array_values(array_unique(array_column($parsed, 'vod_id')));
            $sourceKeysByVodId = $this->loadSourceKeysByVodId($vodIds);
            $targetRowsByKey   = $this->loadTargetRowsByVodIds($vodIds);

            $sourceExists = [];
            $targetExists = [];
            foreach ($parsed as $p) {
                $tuple                   = $p['sid'] . ':' . $p['nid'];
                $sourceExists[$p['key']] = in_array($tuple, $sourceKeysByVodId[$p['vod_id']] ?? [], true);
                $targetExists[$p['key']] = array_key_exists($p['key'], $targetRowsByKey);
            }

            $ledgerPage = array_map(static fn (array $p): array => ['key' => $p['key'], 'id' => 'vod_id=' . $p['vod_id'] . ',sid=' . $p['sid'] . ',nid=' . $p['nid']], $parsed);

            if (!ChunkedTargetGuard::checkLedgerPage($report, $this->name(), $sourceTable, $ledgerPage, $sourceExists, $targetExists)) {
                $ok = false;
            }

            $ledgerHashes = array_column($page, 'hash', 'rkey');
            $targetPage   = [];
            foreach ($parsed as $p) {
                if (array_key_exists($p['key'], $targetRowsByKey)) {
                    $targetPage[] = [
                        'key'        => $p['key'],
                        'id'         => 'vod_id=' . $p['vod_id'] . ',sid=' . $p['sid'] . ',nid=' . $p['nid'],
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
     * @return array<int, array<int, string>> vod_id => "sid:nid" 集合（源库当前仍存在的）
     */
    private function loadSourceKeysByVodId(array $vodIds): array
    {
        if ($vodIds === []) {
            return [];
        }

        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        /** @var array<int, array{vod_id: int, vod_sid: int, vod_nid: int}> $rows */
        $rows = $query->name('vod_play_fail')->whereIn('vod_id', $vodIds)->field('vod_id, vod_sid, vod_nid')->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['vod_id']][] = $row['vod_sid'] . ':' . $row['vod_nid'];
        }

        return $result;
    }

    /**
     * @param array<int, int> $vodIds
     *
     * @return array<string, array<string, mixed>> "vodId:sid:nid" => 目标行属性
     */
    private function loadTargetRowsByVodIds(array $vodIds): array
    {
        if ($vodIds === []) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('vod_play_fail')->whereIn('vod_id', $vodIds)->select()->toArray();

        $result = [];
        foreach ($rows as $row) {
            $key          = $row['vod_id'] . ':' . $row['sid'] . ':' . $row['nid'];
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
        return array_intersect_key($row, array_flip([
            'vod_id', 'sid', 'nid', 'flag', 'vod_name', 'fail_count', 'switch_count',
            'first_fail_at', 'last_fail_at', 'last_fail_ip',
        ]));
    }

    // ---- 源库分块读取 ----

    /** @return array<int, array<string, mixed>> */
    private function fetchSourceChunk(int $afterId): array
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query->name('vod_play_fail')->where('fail_id', '>', $afterId)->order('fail_id', 'asc')->limit(self::CHUNK_SIZE)->select()->toArray();
    }

    // ---- 单行转换 ----

    /**
     * @param array<string, mixed> $row
     * @param array<int, int>      $vodIds
     *
     * @return array{key: string, attributes: array<string, mixed>}|null
     */
    public function transformRow(array $row, array $vodIds, Report $report): ?array
    {
        $failId = (int) $row['fail_id'];
        $vodId  = (int) $row['vod_id'];

        if (!in_array($vodId, $vodIds, true)) {
            $report->warn($this->name(), ReportCode::PLAY_FAIL_VOD_ORPHAN, 'mac_vod_play_fail', $failId, "vod_id={$vodId} 在目标 vod 表不存在，已跳过、不写入");

            return null;
        }

        $sid = (int) $row['vod_sid'];
        $nid = (int) $row['vod_nid'];

        $attributes = [
            'vod_id'        => $vodId,
            'sid'           => $sid,
            'nid'           => $nid,
            'flag'          => (string) $row['play_from'],
            'vod_name'      => (string) $row['vod_name'],
            'fail_count'    => (int) $row['fail_count'],
            'switch_count'  => (int) $row['switch_count'],
            'first_fail_at' => Convert::unixToDatetime((int) $row['first_fail_time']),
            'last_fail_at'  => Convert::unixToDatetime((int) $row['last_fail_time']),
            'last_fail_ip'  => (string) $row['last_fail_ip'],
        ];

        return ['key' => $vodId . ':' . $sid . ':' . $nid, 'attributes' => $attributes];
    }

    /**
     * @param array{key: string, attributes: array<string, mixed>} $item
     */
    private function writeOne(array $item): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('vod_play_fail');
        $query->duplicate(['flag', 'vod_name', 'fail_count', 'switch_count', 'first_fail_at', 'last_fail_at', 'last_fail_ip'])
            ->insert($item['attributes']);
    }
}
