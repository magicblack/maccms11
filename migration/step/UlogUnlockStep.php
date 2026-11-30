<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ConfigService;
use migration\ChunkConfigurable;
use migration\ProgressReporting;
use migration\Report;
use migration\ReportCode;
use migration\ReportsProgress;
use migration\Step;
use migration\support\ChunkedTargetGuard;
use migration\support\Ledger;
use migration\support\RowHash;
use think\facade\Db;

/**
 * `mac_ulog` 里的**购买记录** → `content_unlock`。排在 `user`、`vod`、`art`、`manga` 之后
 * （孤儿判定要读目标 `user`/`vod`/`art`/`manga` 表）。
 *
 * v10 的购买记录与收藏/想看/播放历史/下载历史/浏览**同存于 `mac_ulog`**，靠 `ulog_points > 0`（或下载额度兑换的
 * `ulog_type=5`）区分。本步骤只迁购买，收藏等不迁（那是 `user_record` 的事，另有 issue）：
 *
 * | v10 `ulog_mid` / `ulog_type` | 目标 `mid` / `dimension` | 条件 |
 * |---|---|---|
 * | 1 / 4（播放） | `vod` / `play` | `ulog_points > 0` |
 * | 1 / 5（下载） | `vod` / `down` | `ulog_points > 0`；`= 0` 的行只在该片**当前**下载价大于 0 时才迁 |
 * | 2 / 1（文章） | `art` / `view` | `ulog_points > 0` |
 * | 12 / 1（漫画） | `manga` / `view` | `ulog_points > 0` |
 *
 * 下载价为 0 的行取舍：v10 `hasBought()` 对下载忽略价格，额度兑换记 0 价，与「免费内容的下载历史」无法区分，
 * 以「迁移当时该片仍收费」为界——仍收费才当作购买迁入，免费内容的下载历史不迁，避免把历史当购买。当前下载价按迁移当时
 * `user.vod_points_type` 取 `points`（整片）或 `points_down`（按集）。
 *
 * 坐标原样带 `ulog_sid`/`ulog_nid`（序号与 v11 同口径，`VodStep` 保留了 v10 序号）；整片/整篇计价站点的 `(0,0)` 记录原样保留。
 * v10 `mac_ulog` 没有唯一键，同一业务键 `"<user_id>:<mid>:<dimension>:<target_id>:<sid>:<nid>"` 可有多行：合并为一行，
 * `points` 取其中最大值、`created_at` 取最早的非空 `ulog_time`。同一业务键可能跨块出现，所以写入用
 * `GREATEST`/`LEAST` 的 upsert，账本哈希按**写入后读回**的最终行算（重跑结果不变）。
 *
 * `user_id` 必须在目标 `user` 表存在，内容 id 必须在目标 `vod`/`art`/`manga` 表存在，否则跳过并写报告。不写积分流水、
 * 不触发分佣（历史扣费 v10 已记在 `mac_plog`，迁移不重放）。覆盖保护与 `VodPlayFailStep` 同一设计（账本驱动的分页扫描）。
 */
final class UlogUnlockStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private const DEFAULT_CHUNK = 1000;
    private const MIN_CHUNK     = 1;
    private const MAX_CHUNK     = 2000;

    private const MID_VOD   = 1;
    private const MID_ART   = 2;
    private const MID_MANGA = 12;

    private const TYPE_BROWSE   = 1;
    private const TYPE_PLAY     = 4;
    private const TYPE_DOWNLOAD = 5;

    private int $chunkSize = self::DEFAULT_CHUNK;

    /**
     * @param \Closure|null $chunkFailureInjector 仅供测试注入分块失败（`function (int $chunkIndex): void`），
     *                                            StepRegistry 永远不传，不进生产路径
     */
    public function __construct(private readonly ?\Closure $chunkFailureInjector = null)
    {
    }

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(self::MIN_CHUNK, min(self::MAX_CHUNK, $chunkSize));
    }

    public function name(): string
    {
        return 'ulog_unlock';
    }

    public function precheck(Report $report): void
    {
        $this->guard($report);
    }

    public function run(Report $report): void
    {
        if (!$this->guard($report)) {
            return;
        }

        $ledger     = new Ledger();
        $wholeVod   = (bool) app(ConfigService::class)->get('user')['vod_points_type'];
        $cursor     = 0;
        $chunkIndex = 0;
        $merged     = 0;
        $freeSkips  = 0;

        while (true) {
            $rows = $this->fetchSourceChunk($cursor);
            if ($rows === []) {
                break;
            }
            $this->tickProgress(count($rows));
            ++$chunkIndex;

            [$items, $mergedInChunk, $skippedInChunk] = $this->transformChunk($rows, $wholeVod, $report);
            $merged    += $mergedInChunk;
            $freeSkips += $skippedInChunk;

            $injector = $this->chunkFailureInjector;
            Db::transaction(function () use ($items, $ledger, $injector, $chunkIndex): void {
                if ($injector !== null) {
                    $injector($chunkIndex);
                }

                foreach ($items as $item) {
                    $this->writeOne($item);
                }

                // 同一业务键可能跨块出现（v10 无唯一键）：账本哈希取写入后读回的最终行，不取本块自己算的值。
                $final  = $this->loadTargetRows(array_keys($items));
                $hashes = [];
                foreach ($final as $key => $attributes) {
                    $hashes[$key] = RowHash::compute($attributes);
                }
                $ledger->tablePutRows($this->name(), $hashes);
            });

            $cursor = (int) $rows[array_key_last($rows)]['ulog_id'];
        }

        if ($merged > 0) {
            $report->info($this->name(), ReportCode::ULOG_UNLOCK_MERGED, 'mac_ulog', 0, "同一业务键的重复购买记录已合并为一行（points 取最大值），块内共合并 {$merged} 行（跨块出现的同键行由写入时的 GREATEST/LEAST 合并，不计入此数）");
        }
        if ($freeSkips > 0) {
            $report->info($this->name(), ReportCode::ULOG_UNLOCK_FREE_DOWNLOAD_SKIPPED, 'mac_ulog', 0, "积分价为 0 且该片当前下载免费的下载行视为下载历史、不迁，共 {$freeSkips} 行");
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

        return $query->name('ulog')
            ->where('ulog_id', '>', $afterId)
            ->where(static function ($q): void {
                $q->where(static function ($q): void {
                    $q->where('ulog_mid', self::MID_VOD)->whereIn('ulog_type', [self::TYPE_PLAY, self::TYPE_DOWNLOAD]);
                })->whereOr(static function ($q): void {
                    $q->whereIn('ulog_mid', [self::MID_ART, self::MID_MANGA])->where('ulog_type', self::TYPE_BROWSE);
                });
            })
            ->where(static function ($q): void {
                $q->where('ulog_points', '>', 0)->whereOr(static function ($q): void {
                    $q->where('ulog_mid', self::MID_VOD)->where('ulog_type', self::TYPE_DOWNLOAD);
                });
            })
            ->order('ulog_id', 'asc')
            ->limit($this->chunkSize)
            ->select()
            ->toArray();
    }

    // ---- 转换 ----

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array{0: array<string, array<string, mixed>>, 1: int, 2: int} [业务键 => 属性, 块内合并行数, 免费下载跳过行数]
     */
    private function transformChunk(array $rows, bool $wholeVod, Report $report): array
    {
        $userIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['user_id'], $rows)));
        $users   = array_flip(array_map('intval', Db::name('user')->whereIn('id', $userIds)->column('id')));

        $idsByTable = ['vod' => [], 'art' => [], 'manga' => []];
        foreach ($rows as $row) {
            $classified = self::classify((int) $row['ulog_mid'], (int) $row['ulog_type']);
            if ($classified !== null) {
                $idsByTable[$classified[0]][] = (int) $row['ulog_rid'];
            }
        }
        // 只有 vod 需要价格列（免费下载行的取舍）；art/manga 只判存在，且这两张表没有 `points_down` 列。
        $fields = ['vod' => ['id', 'points', 'points_down'], 'art' => ['id'], 'manga' => ['id']];

        /** @var array<string, array<int, array<string, mixed>>> $contents */
        $contents = [];
        foreach ($idsByTable as $table => $ids) {
            $contents[$table] = [];
            if ($ids === []) {
                continue;
            }
            /** @var array<int, array<string, mixed>> $found */
            $found = Db::name($table)->whereIn('id', array_values(array_unique($ids)))->field($fields[$table])->select()->toArray();
            foreach ($found as $content) {
                $contents[$table][(int) $content['id']] = $content;
            }
        }

        $items   = [];
        $merged  = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $ulogId     = (int) $row['ulog_id'];
            $classified = self::classify((int) $row['ulog_mid'], (int) $row['ulog_type']);
            if ($classified === null) {
                continue;
            }
            [$mid, $dimension] = $classified;
            $userId            = (int) $row['user_id'];
            $targetId          = (int) $row['ulog_rid'];
            $points            = (int) $row['ulog_points'];

            if (!isset($users[$userId])) {
                $report->warn($this->name(), ReportCode::ULOG_UNLOCK_USER_ORPHAN, 'mac_ulog', $ulogId, "user_id={$userId} 在目标 user 表不存在，已跳过、不写入");

                continue;
            }
            if (!isset($contents[$mid][$targetId])) {
                $report->warn($this->name(), ReportCode::ULOG_UNLOCK_CONTENT_ORPHAN, 'mac_ulog', $ulogId, "{$mid}#{$targetId} 在目标 {$mid} 表不存在，已跳过、不写入");

                continue;
            }

            if ($points === 0) {
                // 只可能是 vod 下载（SQL 已过滤）：以迁移当时该片当前下载价是否大于 0 为界。
                $content = $contents[$mid][$targetId];
                $price   = $wholeVod ? (int) $content['points'] : (int) $content['points_down'];
                if ($price <= 0) {
                    ++$skipped;

                    continue;
                }
            }

            $sid = (int) $row['ulog_sid'];
            $nid = (int) $row['ulog_nid'];
            $key = $userId . ':' . $mid . ':' . $dimension . ':' . $targetId . ':' . $sid . ':' . $nid;
            $at  = (int) $row['ulog_time'] > 0 ? date('Y-m-d H:i:s', (int) $row['ulog_time']) : null;

            if (isset($items[$key])) {
                ++$merged;
                $items[$key]['points']     = max((int) $items[$key]['points'], $points);
                $items[$key]['created_at'] = self::earliest($items[$key]['created_at'], $at);

                continue;
            }

            $items[$key] = [
                'user_id'    => $userId,
                'mid'        => $mid,
                'dimension'  => $dimension,
                'target_id'  => $targetId,
                'sid'        => $sid,
                'nid'        => $nid,
                'points'     => $points,
                'created_at' => $at,
            ];
        }

        return [$items, $merged, $skipped];
    }

    /**
     * @return array{0: string, 1: string}|null [目标 mid, dimension]
     */
    private static function classify(int $ulogMid, int $ulogType): ?array
    {
        return match (true) {
            $ulogMid === self::MID_VOD   && $ulogType === self::TYPE_PLAY     => ['vod', 'play'],
            $ulogMid === self::MID_VOD   && $ulogType === self::TYPE_DOWNLOAD => ['vod', 'down'],
            $ulogMid === self::MID_ART   && $ulogType === self::TYPE_BROWSE   => ['art', 'view'],
            $ulogMid === self::MID_MANGA && $ulogType === self::TYPE_BROWSE   => ['manga', 'view'],
            default                                                           => null,
        };
    }

    private static function earliest(?string $a, ?string $b): ?string
    {
        if ($a === null) {
            return $b;
        }

        return $b === null ? $a : min($a, $b);
    }

    /**
     * @param array<string, mixed> $item
     */
    private function writeOne(array $item): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('content_unlock');
        $query->duplicate([
            'points'     => Db::raw('GREATEST(`points`, VALUES(`points`))'),
            'created_at' => Db::raw('CASE WHEN `created_at` IS NULL THEN VALUES(`created_at`) WHEN VALUES(`created_at`) IS NULL THEN `created_at` ELSE LEAST(`created_at`, VALUES(`created_at`)) END'),
        ])->insert($item);
    }

    /**
     * @param array<int, string> $keys 业务键
     *
     * @return array<string, array<string, mixed>> 业务键 => 目标行属性（用于哈希）
     */
    private function loadTargetRows(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $userIds = [];
        foreach ($keys as $key) {
            $userIds[(int) explode(':', $key, 2)[0]] = true;
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('content_unlock')->whereIn('user_id', array_keys($userIds))->select()->toArray();

        $wanted = array_flip($keys);
        $result = [];
        foreach ($rows as $row) {
            $key = self::businessKey($row);
            if (isset($wanted[$key])) {
                $result[$key] = self::attributesForHash($row);
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function businessKey(array $row): string
    {
        return $row['user_id'] . ':' . $row['mid'] . ':' . $row['dimension'] . ':' . $row['target_id'] . ':' . $row['sid'] . ':' . $row['nid'];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        $attributes               = array_intersect_key($row, array_flip(['user_id', 'mid', 'dimension', 'target_id', 'sid', 'nid', 'points', 'created_at']));
        $attributes['created_at'] = $attributes['created_at'] === null ? null : (string) $attributes['created_at'];

        return $attributes;
    }

    // ---- 覆盖保护：以账本为驱动的分页扫描（同 VodPlayFailStep::guard()）----

    private function guard(Report $report): bool
    {
        $ledger      = new Ledger();
        $sourceTable = 'mac_ulog';

        $targetNonEmpty = Db::name('content_unlock')->count() > 0;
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

            $keys = array_column($page, 'rkey');

            $targetRowsByKey = $this->loadTargetRows($keys);
            $sourceKeys      = $this->loadSourceKeys($keys);

            $sourceExists = [];
            $targetExists = [];
            $ledgerPage   = [];
            $targetPage   = [];
            foreach ($keys as $key) {
                $sourceExists[$key] = isset($sourceKeys[$key]);
                $targetExists[$key] = array_key_exists($key, $targetRowsByKey);
                $ledgerPage[]       = ['key' => $key, 'id' => $key];
                if ($targetExists[$key]) {
                    $targetPage[] = ['key' => $key, 'id' => $key, 'attributes' => $targetRowsByKey[$key]];
                }
            }

            if (!ChunkedTargetGuard::checkLedgerPage($report, $this->name(), $sourceTable, $ledgerPage, $sourceExists, $targetExists)) {
                $ok = false;
            }
            if (!ChunkedTargetGuard::checkTargetPage($report, $this->name(), $sourceTable, $targetPage, array_column($page, 'hash', 'rkey'), $sourceExists)) {
                $ok = false;
            }

            $afterKey = $page[array_key_last($page)]['rkey'];
        }

        return $ok;
    }

    /**
     * 这些业务键在源库是否仍有对应的 `mac_ulog` 行（只看 user/mid/type/rid/sid/nid 的匹配，不重放取舍规则）。
     *
     * @param array<int, string> $keys
     *
     * @return array<string, true>
     */
    private function loadSourceKeys(array $keys): array
    {
        $userIds = [];
        foreach ($keys as $key) {
            $userIds[(int) explode(':', $key, 2)[0]] = true;
        }

        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->name('ulog')->whereIn('user_id', array_keys($userIds))
            ->whereIn('ulog_mid', [self::MID_VOD, self::MID_ART, self::MID_MANGA])
            ->whereIn('ulog_type', [self::TYPE_BROWSE, self::TYPE_PLAY, self::TYPE_DOWNLOAD])
            ->field('user_id, ulog_mid, ulog_type, ulog_rid, ulog_sid, ulog_nid')->select()->toArray();

        $wanted = array_flip($keys);
        $result = [];
        foreach ($rows as $row) {
            $classified = self::classify((int) $row['ulog_mid'], (int) $row['ulog_type']);
            if ($classified === null) {
                continue;
            }
            $key = $row['user_id'] . ':' . $classified[0] . ':' . $classified[1] . ':' . $row['ulog_rid'] . ':' . $row['ulog_sid'] . ':' . $row['ulog_nid'];
            if (isset($wanted[$key])) {
                $result[$key] = true;
            }
        }

        return $result;
    }
}
