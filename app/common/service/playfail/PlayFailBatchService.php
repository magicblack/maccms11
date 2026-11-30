<?php

declare(strict_types=1);

namespace app\common\service\playfail;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Content\PlayFailBatchJob;
use app\common\service\VodService;
use think\db\Connection;
use think\facade\Db;
use think\facade\Log;
use think\facade\Queue;
use Throwable;

/**
 * 播放失败按筛选批量处置。
 *
 * - {@see preview()}：只读预检，SQL 聚合出命中失败行数 / 去重影片数 / 按
 *   flag 分组影片数 / 空 flag 跳过数 / 是否超硬顶，绝不写库。
 * - {@see submit()}：同步校验（非法/无收窄/超硬顶/0 命中/重复在途一律 422、
 *   零写入），登记 `content_batch_task`（resource=playfail）并投递队列
 *   `playfail.batch`。
 * - {@see run()}：队列执行体。① 按 `vod_play_fail.id` 游标分块扫命中行，
 *   内存聚合 `Map<flag, Set<vod_id>>`（remove_play_flag）或 `Set<vod_id>`
 *   （disable/recycle），每块写回 `cursor_id/processed`；② 写阶段按 flag 分
 *   块（≤1000 vods/批）调用 {@see VodService::batch()} 的同一套
 *   `remove_play_flag`/`set.status=0`/`recycle` 逻辑（含死锁重试、缓存失效、
 *   索引同步）；③ 收尾按「同一筛选 + `id <=` 扫描结束时的游标快照」分块
 *   `mark_processed`（status=1）或 `delete_records`（删除），不误伤任务开始
 *   后新产生的行（其 id 恒大于快照）。
 * - {@see applySelected()}：次要路径（当页勾选补刀），仅对给定 playfail 行
 *   ids（≤1000）同步执行，同样按 flag 去重后复用 VodService 写逻辑，不做
 *   异步任务。
 *
 * 去重影片数被 {@see self::HARD_CAP_DISTINCT_VODS} 硬顶封顶，因此单次任务
 * 的工作量有界，一个队列 job 内即可完成（worker `--timeout=540` 之内）；
 * 每个块处理后写回进度，刷新页面即可看到推进。已知限制：worker 被硬杀时
 * 任务停留在 running 无自动恢复，与 `content.batch` 的「块已提交、cursor
 * 未写」窗口同类；任何异常标记 failed、不盲目重试。
 *
 * 结果口径：`updated` / `skipped` 按**去重影片**计——每部命中影片只落入
 * 两者之一（同一影片命中多个 flag 也只在 updated 里计一次；空 flag 影片若
 * 同时命中非空 flag 且被更新，不算 skipped）。任一影片被跳过（无该 flag
 * 线路 / 已停用 / 已回收 / 空 flag）都会让任务以 `partial` 而非 `done`
 * 结束，`skipped_ids` 给出 ≤100 条样例，不因单部失败整单静默成功。
 */
final class PlayFailBatchService
{
    public const QUEUE_NAME = 'playfail.batch';

    /** 复用 `content_batch_task` 表时用于区分本任务的 resource 值。 */
    public const RESOURCE = 'playfail';

    public const ACTION_REMOVE_PLAY_FLAG = 'remove_play_flag';
    public const ACTION_DISABLE          = 'disable';
    public const ACTION_RECYCLE          = 'recycle';

    public const ACTIONS = [self::ACTION_REMOVE_PLAY_FLAG, self::ACTION_DISABLE, self::ACTION_RECYCLE];

    public const STATUS_QUEUED  = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_DONE    = 2;
    public const STATUS_FAILED  = 3;
    public const STATUS_PARTIAL = 4;

    private const STATUS_TEXT = [0 => 'queued', 1 => 'running', 2 => 'done', 3 => 'failed', 4 => 'partial'];

    /** 单次任务最大去重影片数。 */
    public const HARD_CAP_DISTINCT_VODS = 20000;

    /** 扫 `vod_play_fail` 时每块行数（id 游标，不做 offset 翻页）。 */
    private const SCAN_CHUNK = 1000;

    /** 每批交给 `VodService::batch()` ids 模式的影片数（其 ids 上限为 1000）。 */
    private const WRITE_CHUNK = 1000;

    /** `skipped_ids` 最多保留的样例条数。 */
    private const SKIPPED_IDS_SAMPLE = 100;

    /** 当页勾选补刀（applySelected）最多允许的 playfail 行 ids 数。 */
    public const SELECTED_MAX_IDS = 1000;

    /** 任务请求体允许的键。 */
    private const REQUEST_KEYS = ['filter', 'action', 'mark_processed', 'delete_records'];

    /** 勾选补刀请求体允许的键（无 filter，换 ids）。 */
    private const SELECTED_REQUEST_KEYS = ['ids', 'action', 'mark_processed', 'delete_records'];

    public function __construct(private readonly VodService $vodService)
    {
    }

    /**
     * 只读预检：校验 + 安全闸 + SQL 聚合汇总，零写入。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function preview(array $data): array
    {
        $parsed = $this->parseRequest($data);

        $stats = $this->aggregateStats($parsed['filter']);

        return [
            'matched'            => $stats['matched'],
            'distinct_vods'      => $stats['distinct_vods'],
            'flags'              => $stats['flags'],
            'skipped_empty_flag' => $stats['skipped_empty_flag'],
            'over_hard_cap'      => $stats['distinct_vods'] > self::HARD_CAP_DISTINCT_VODS,
            'hard_cap'           => self::HARD_CAP_DISTINCT_VODS,
            'action'             => $parsed['action'],
        ];
    }

    /**
     * 登记任务并投递队列。0 命中 / 超硬顶 / 重复在途一律 422、零写入。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function submit(array $data, ?int $adminId): array
    {
        $parsed = $this->parseRequest($data);

        // 在 MySQL 命名锁内做「查在途 → 插任务」的原子判定，防两个并发相同
        // 提交同时通过检查（ 防重复提交；GET_LOCK 是连接级锁，
        // 拿不到锁说明另一提交正在登记同一 dedupe_key）。
        /** @var Connection $connection */
        $connection = Db::connect();
        $lockName   = 'playfail_batch_dedupe:' . $parsed['dedupe_key'];
        // @phpstan-ignore method.notFound
        $acquired = $connection->query('SELECT GET_LOCK(?, 0) AS acquired', [$lockName]);
        if ((int) ($acquired[0]['acquired'] ?? 0) !== 1) {
            throw $this->inProgressException($parsed['dedupe_key']);
        }

        try {
            $existing = $this->findInProgressTaskId($parsed['dedupe_key']);
            if ($existing !== null) {
                throw new ApiException(ErrorCode::PlayFailBatchInProgress, (string) lang('error.play_fail_batch_in_progress', ['task' => $existing]));
            }

            // 先取扫描上界快照，再用同一快照算命中数/硬顶/去重——任务执行期只扫
            // `id <= scan_upper_id`，提交后新产生的失败行不会混入，硬顶不漂移。
            $scanUpperId = (int) Db::name('vod_play_fail')->max('id');
            $stats       = $this->aggregateStats($parsed['filter'], $scanUpperId);
            if ($stats['matched'] === 0) {
                throw new ApiException(ErrorCode::PlayFailBatchNoMatch);
            }
            if ($stats['distinct_vods'] > self::HARD_CAP_DISTINCT_VODS) {
                throw new ApiException(ErrorCode::PlayFailBatchOverHardCap);
            }

            $now = date('Y-m-d H:i:s');
            $id  = (int) Db::name('content_batch_task')->insertGetId([
                'resource' => self::RESOURCE,
                'status'   => self::STATUS_QUEUED,
                'request'  => json_encode(
                    [
                        'filter'        => $parsed['filter']->toArray(),
                        'action'        => $parsed['action'],
                        'finish'        => $parsed['finish'],
                        'scan_upper_id' => $scanUpperId,
                        'dedupe_key'    => $parsed['dedupe_key'],
                        'progress'      => ['distinct_vods' => $stats['distinct_vods'], 'skipped' => 0, 'skipped_ids' => []],
                    ],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                ),
                'matched'    => $stats['matched'],
                'processed'  => 0,
                'updated'    => 0,
                'cursor_id'  => 0,
                'created_by' => $adminId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            Queue::push(PlayFailBatchJob::class, ['task_id' => $id], self::QUEUE_NAME);
        } finally {
            // @phpstan-ignore method.notFound
            $connection->query('SELECT RELEASE_LOCK(?)', [$lockName]);
        }

        return $this->detail($id);
    }

    /**
     * 次要路径：当页勾选补刀。仅对给定 playfail 行 ids
     * （≤1000）同步执行，按 flag 分组去重后复用 VodService 写逻辑；收尾只
     * 作用于这些行。返回 summary（不含任务）。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function applySelected(array $data): array
    {
        $parsed = $this->parseSelectedRequest($data);

        $rows = Db::name('vod_play_fail')->whereIn('id', $parsed['ids'])->field(['id', 'vod_id', 'flag'])->select()->toArray();
        if ($rows === []) {
            return ['matched' => 0, 'updated' => 0, 'skipped' => 0, 'skipped_ids' => []];
        }

        $map       = [];
        $emptyVods = [];
        foreach ($rows as $row) {
            $vodId = (int) $row['vod_id'];
            $flag  = (string) $row['flag'];
            if ($parsed['action'] === self::ACTION_REMOVE_PLAY_FLAG) {
                if ($flag === '') {
                    $emptyVods[$vodId] = true;
                } else {
                    $map[$flag][$vodId] = true;
                }
            } else {
                $map[''][$vodId] = true;
            }
        }

        $write = $this->writeToVods($parsed['action'], ['map' => $map, 'empty_vods' => $emptyVods], null);

        $this->finishPlayFailRowsByIds($parsed['ids'], $parsed['finish']);

        return [
            'matched'     => count($rows),
            'updated'     => $write['updated'],
            'skipped'     => $write['skipped'],
            'skipped_ids' => array_slice($write['skipped_ids'], 0, self::SKIPPED_IDS_SAMPLE),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $row = Db::name('content_batch_task')->where('id', $id)->where('resource', self::RESOURCE)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->format($row);
    }

    /**
     * 队列执行体：单次执行完成整个任务（分阶段见类文档），任何异常标记
     * failed、不重试（写操作不做盲目重跑）。存在 skipped（部分影片未改动）
     * 时任务以 `partial` 结束，不报 done 成功。
     */
    public function run(int $id): void
    {
        $row = Db::name('content_batch_task')->where('id', $id)->where('resource', self::RESOURCE)->find();
        if ($row === null || in_array((int) $row['status'], [self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_PARTIAL], true)) {
            return;
        }

        try {
            $request = json_decode((string) $row['request'], true);
            if (!is_array($request) || !isset($request['filter'], $request['action'], $request['finish'], $request['scan_upper_id'])) {
                $this->markFailed($id, 'request 无法解析');

                return;
            }
            $filter      = PlayFailFilter::fromArray((array) $request['filter']);
            $action      = (string) $request['action'];
            $finish      = (string) $request['finish'];
            $scanUpperId = (int) $request['scan_upper_id'];
            if (!in_array($action, self::ACTIONS, true) || !in_array($finish, ['mark_processed', 'delete_records'], true)) {
                $this->markFailed($id, 'request 字段非法');

                return;
            }

            if ((int) $row['status'] === self::STATUS_QUEUED) {
                Db::name('content_batch_task')->where('id', $id)->update(['status' => self::STATUS_RUNNING, 'updated_at' => date('Y-m-d H:i:s')]);
            }

            // ---- 阶段 1：游标扫命中行（id <= 提交时快照），内存聚合去重 ----
            $aggregated = $this->scanAndAggregate($id, $filter, $action, $scanUpperId);

            // ---- 阶段 2：写影片（复用 VodService::batch 同一套逻辑）----
            $write = $this->writeToVods($action, $aggregated, function (int $updated, int $skipped, array $skippedIds) use ($id): void {
                $this->flushProgress($id, $updated, $skipped, $skippedIds);
            });

            // ---- 阶段 3：收尾（按游标快照，不误伤任务开始后新产生的行）----
            $this->finishPlayFailRows($filter, (int) Db::name('content_batch_task')->where('id', $id)->value('cursor_id'), $finish);

            $now = date('Y-m-d H:i:s');
            $this->persistProgress($id, $write['skipped'], $write['skipped_ids'], [
                'updated'     => $write['updated'],
                'status'      => $write['skipped'] > 0 ? self::STATUS_PARTIAL : self::STATUS_DONE,
                'finished_at' => $now,
            ]);
        } catch (Throwable $e) {
            Log::record(sprintf('playfail.batch task_id=%d 失败：%s', $id, $e->getMessage()), 'warning');
            $this->markFailed($id, $e->getMessage());
        }
    }

    public function markFailed(int $id, string $message): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name('content_batch_task')->where('id', $id)->update([
            'status' => self::STATUS_FAILED, 'error_message' => mb_substr($message, 0, 500), 'finished_at' => $now, 'updated_at' => $now,
        ]);
    }

    // ==================================================================
    // 内部实现
    // ==================================================================

    /**
     * 校验任务请求体，返回规范化后的 filter / action / finish / dedupe key。
     *
     * @param array<string, mixed> $data
     *
     * @return array{filter: PlayFailFilter, action: string, finish: string, dedupe_key: string}
     */
    private function parseRequest(array $data): array
    {
        if (array_diff_key($data, array_flip(self::REQUEST_KEYS)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $action = $this->parseAction($data);

        if (!array_key_exists('filter', $data) || !is_array($data['filter']) || ($data['filter'] !== [] && array_is_list($data['filter']))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $filter = PlayFailFilter::fromArray($data['filter']);
        if (!$filter->hasNarrowingCondition()) {
            throw new ApiException(ErrorCode::PlayFailBatchNoNarrowing);
        }

        [$finish] = $this->parseFinish($data, $action);

        return [
            'filter'     => $filter,
            'action'     => $action,
            'finish'     => $finish,
            'dedupe_key' => md5($action . '|' . json_encode($filter->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * 校验勾选补刀请求体（ids + action + 收尾选项，无 filter）。
     *
     * @param array<string, mixed> $data
     *
     * @return array{ids: array<int, int>, action: string, finish: string}
     */
    private function parseSelectedRequest(array $data): array
    {
        if (array_diff_key($data, array_flip(self::SELECTED_REQUEST_KEYS)) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $action = $this->parseAction($data);

        if (!array_key_exists('ids', $data) || !is_array($data['ids']) || !array_is_list($data['ids']) || $data['ids'] === []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($data['ids']) > self::SELECTED_MAX_IDS) {
            throw new ApiException(ErrorCode::PlayFailBatchTooMany);
        }
        $ids = [];
        foreach ($data['ids'] as $id) {
            if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $id = (int) $id;
            if ($id < 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));

        [$finish] = $this->parseFinish($data, $action);

        return ['ids' => $ids, 'action' => $action, 'finish' => $finish];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function parseAction(array $data): string
    {
        if (!array_key_exists('action', $data) || !is_string($data['action']) || !in_array($data['action'], self::ACTIONS, true)) {
            throw new ApiException(ErrorCode::PlayFailBatchActionInvalid);
        }

        return $data['action'];
    }

    /**
     * 解析收尾选项。`mark_processed`/`delete_records` 都可省略；显式 `false`
     * 表达「不做该收尾」，因此 `delete_records: false`（recycle 时）＝保留
     * 记录改标已处理，不再落入默认「回收即删记录」分支。
     *
     * @param array<string, mixed> $data
     *
     * @return array{string, bool|null, bool|null} [finish, markProcessed, deleteRecords]
     */
    private function parseFinish(array $data, string $action): array
    {
        $markProcessed = $this->optionalBool($data, 'mark_processed');
        $deleteRecords = $this->optionalBool($data, 'delete_records');
        if ($markProcessed === true && $deleteRecords === true) {
            throw new ApiException(ErrorCode::PlayFailBatchFinishConflict);
        }

        $finish = match (true) {
            $deleteRecords === true                 => 'delete_records',
            $markProcessed === true                 => 'mark_processed',
            $deleteRecords === false                => 'mark_processed',
            $markProcessed === false                => 'delete_records',
            $action        === self::ACTION_RECYCLE => 'delete_records',
            default                                 => 'mark_processed',
        };

        return [$finish, $markProcessed, $deleteRecords];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalBool(array $data, string $key): ?bool
    {
        if (!array_key_exists($key, $data)) {
            return null;
        }
        if (!is_bool($data[$key])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $data[$key];
    }

    private function inProgressException(string $dedupeKey): ApiException
    {
        return new ApiException(ErrorCode::PlayFailBatchInProgress, (string) lang('error.play_fail_batch_in_progress', ['task' => $this->findInProgressTaskId($dedupeKey)]));
    }

    /**
     * 查同一筛选 + action 的在途任务 id（resource=playfail + queued/running）。
     * 任务数量少，直接 PHP 逐条解 request JSON 比 dedupe_key 列（
     * `content_batch_task` 没有该列）更简单；调用方必须在 GET_LOCK 内。
     */
    private function findInProgressTaskId(string $dedupeKey): ?int
    {
        $rows = Db::name('content_batch_task')
            ->where('resource', self::RESOURCE)
            ->whereIn('status', [self::STATUS_QUEUED, self::STATUS_RUNNING])
            ->field(['id', 'request'])
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $request = json_decode((string) $row['request'], true);
            if (is_array($request) && ($request['dedupe_key'] ?? null) === $dedupeKey) {
                return (int) $row['id'];
            }
        }

        return null;
    }

    /**
     * 读任务 request JSON 里的 progress 段（distinct_vods / skipped / skipped_ids）。
     *
     * @param array<string, mixed> $row
     *
     * @return array{distinct_vods: int, skipped: int, skipped_ids: array<int, int>}
     */
    private function readProgress(array $row): array
    {
        $request  = json_decode((string) $row['request'], true);
        $progress = is_array($request) && is_array($request['progress'] ?? null) ? $request['progress'] : [];

        return [
            'distinct_vods' => (int) ($progress['distinct_vods'] ?? 0),
            'skipped'       => (int) ($progress['skipped'] ?? 0),
            'skipped_ids'   => array_values(array_map('intval', is_array($progress['skipped_ids'] ?? null) ? $progress['skipped_ids'] : [])),
        ];
    }

    /**
     * 读-改-写任务 request JSON 里的 progress.skipped / skipped_ids，连同额外列一并写回。
     *
     * @param array<int, int>      $skippedIds
     * @param array<string, mixed> $extra
     */
    private function persistProgress(int $id, int $skipped, array $skippedIds, array $extra): void
    {
        $row = Db::name('content_batch_task')->where('id', $id)->field(['request'])->find();
        if ($row === null) {
            return;
        }
        $request = json_decode((string) $row['request'], true);
        if (!is_array($request)) {
            return;
        }
        $request['progress'] = array_merge(is_array($request['progress'] ?? null) ? $request['progress'] : [], [
            'skipped'     => $skipped,
            'skipped_ids' => array_slice($skippedIds, 0, self::SKIPPED_IDS_SAMPLE),
        ]);
        Db::name('content_batch_task')->where('id', $id)->update(array_merge([
            'request'    => json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'updated_at' => date('Y-m-d H:i:s'),
        ], $extra));
    }

    /**
     * SQL 聚合汇总（与 DB 一致，不逐行扫）。`$upperId` 非空时只统计
     * `id <= $upperId`（submit 用提交时快照保证硬顶不漂移）。
     *
     * @return array{matched: int, distinct_vods: int, flags: array<int, array{flag: string, vods: int}>, skipped_empty_flag: int}
     */
    private function aggregateStats(PlayFailFilter $filter, ?int $upperId = null): array
    {
        $query = Db::name('vod_play_fail');
        if ($upperId !== null) {
            $query->where('id', '<=', $upperId);
        }
        $filter->applyToQuery($query);

        $matched      = (int) (clone $query)->count();
        $distinctVods = (int) (clone $query)->count('DISTINCT vod_id');

        /** @var \think\db\Query $groupQuery Db::name() 声明返回 BaseQuery（无 group()），实际运行是 Query */
        $groupQuery = clone $query;
        $groups     = $groupQuery
            ->fieldRaw('flag, COUNT(*) AS fail_rows, COUNT(DISTINCT vod_id) AS vods')
            ->group('flag')
            ->order('vods', 'desc')->order('flag', 'asc')
            ->select()->toArray();

        $flags            = [];
        $skippedEmptyFlag = 0;
        foreach ($groups as $group) {
            $flag = (string) $group['flag'];
            $vods = (int) $group['vods'];
            if ($flag === '') {
                $skippedEmptyFlag = $vods;
            } else {
                $flags[] = ['flag' => $flag, 'vods' => $vods];
            }
        }

        return ['matched' => $matched, 'distinct_vods' => $distinctVods, 'flags' => $flags, 'skipped_empty_flag' => $skippedEmptyFlag];
    }

    /**
     * 阶段 1：按 `vod_play_fail.id` 游标分块扫命中行（`id <= $upperId` 提交
     * 时快照），内存聚合去重。
     *
     * @return array{map: array<string, array<int, true>>, empty_vods: array<int, true>}
     *         `map` 对 remove_play_flag 是 `flag => Set<vod_id>`；对
     *         disable/recycle 是 `'' => Set<vod_id>`（key 恒为 ''，只取 vod 去重）。
     */
    private function scanAndAggregate(int $id, PlayFailFilter $filter, string $action, int $upperId): array
    {
        $map       = [];
        $emptyVods = [];
        $cursor    = 0;
        $processed = 0;

        while (true) {
            $query = Db::name('vod_play_fail')->where('id', '>', $cursor)->where('id', '<=', $upperId)->order('id', 'asc')->limit(self::SCAN_CHUNK)->field(['id', 'vod_id', 'flag']);
            $filter->applyToQuery($query);
            $rows = $query->select()->toArray();
            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                $vodId = (int) $row['vod_id'];
                $flag  = (string) $row['flag'];
                if ($action === self::ACTION_REMOVE_PLAY_FLAG) {
                    if ($flag === '') {
                        $emptyVods[$vodId] = true;
                    } else {
                        $map[$flag][$vodId] = true;
                    }
                } else {
                    $map[''][$vodId] = true;
                }
                $cursor = max($cursor, (int) $row['id']);
            }
            $processed += count($rows);

            Db::name('content_batch_task')->where('id', $id)->update([
                'cursor_id'  => $cursor,
                'processed'  => $processed,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            if (count($rows) < self::SCAN_CHUNK) {
                break;
            }
        }

        return ['map' => $map, 'empty_vods' => $emptyVods];
    }

    /**
     * 阶段 2：写影片。`updated` / `skipped` 按去重影片计——写前先按实际会
     * 变更的条件筛选（有该 flag 线路 / 未停用 / 未回收），只对真正会变更的
     * 影片调用 `VodService::batch()`，避免把 `$guaranteed`（`set.status=0`）
     * 或同片多 flag 的情况重复计 updated；每部命中影片只落入 updated 或
     * skipped 之一。
     *
     * @param array{map: array<string, array<int, true>>, empty_vods: array<int, true>} $aggregated
     * @param ?callable(int, int, array<int, int>): void                                         $flush
     *
     * @return array{updated: int, skipped: int, skipped_ids: array<int, int>}
     */
    private function writeToVods(string $action, array $aggregated, ?callable $flush): array
    {
        $updatedSet = [];
        $skippedSet = [];

        if ($action === self::ACTION_REMOVE_PLAY_FLAG) {
            foreach ($aggregated['map'] as $flag => $vodSet) {
                $vods = array_map('intval', array_keys($vodSet));
                foreach (array_chunk($vods, self::WRITE_CHUNK) as $chunk) {
                    $have = array_flip(array_map('intval', Db::name('vod_play_source')->whereIn('vod_id', $chunk)->where('flag', $flag)->column('vod_id')));
                    foreach ($chunk as $vodId) {
                        if (isset($have[$vodId])) {
                            $updatedSet[$vodId] = true;
                        } else {
                            $skippedSet[$vodId] = true;
                        }
                    }
                    $toUpdate = array_values(array_intersect($chunk, array_keys($have)));
                    if ($toUpdate !== []) {
                        $this->vodService->batch(['ids' => $toUpdate, 'remove_play_flag' => $flag]);
                    }
                    if ($flush !== null) {
                        $flush(count($updatedSet), count($skippedSet), array_keys($skippedSet));
                    }
                }
            }
            // 空 flag 行没有可移除的线路；若该影片已在某非空 flag 被更新，不算 skipped。
            foreach (array_keys($aggregated['empty_vods']) as $vodId) {
                $vodId = (int) $vodId;
                if (!isset($updatedSet[$vodId])) {
                    $skippedSet[$vodId] = true;
                }
            }
        } else {
            $vods = array_map('intval', array_keys($aggregated['map'][''] ?? []));
            foreach (array_chunk($vods, self::WRITE_CHUNK) as $chunk) {
                if ($action === self::ACTION_RECYCLE) {
                    $active = array_map('intval', Db::name('vod')->whereIn('id', $chunk)->whereNull('recycled_at')->column('id'));
                } else {
                    $active = array_map('intval', Db::name('vod')->whereIn('id', $chunk)->where('status', '<>', 0)->column('id'));
                }
                $activeSet = array_flip($active);
                foreach ($chunk as $vodId) {
                    if (isset($activeSet[$vodId])) {
                        $updatedSet[$vodId] = true;
                    } else {
                        $skippedSet[$vodId] = true;
                    }
                }
                if ($active !== []) {
                    $ops = $action === self::ACTION_RECYCLE
                        ? ['ids' => $active, 'recycle' => true]
                        : ['ids' => $active, 'set' => ['status' => 0]];
                    $this->vodService->batch($ops);
                }
                if ($flush !== null) {
                    $flush(count($updatedSet), count($skippedSet), array_keys($skippedSet));
                }
            }
        }

        // 关键：同一影片在某个 flag 被更新、另一个 flag 无对应线路被跳过时，只算 updated（去重影片口径， P2-5）。
        $skippedSet = array_diff_key($skippedSet, $updatedSet);

        return ['updated' => count($updatedSet), 'skipped' => count($skippedSet), 'skipped_ids' => array_keys($skippedSet)];
    }

    /**
     * @param array<int, int> $skippedIds
     */
    private function flushProgress(int $id, int $updated, int $skipped, array $skippedIds): void
    {
        $this->persistProgress($id, $skipped, $skippedIds, ['updated' => $updated]);
    }

    /**
     * 阶段 3（任务）：按「同一筛选 + id <= 游标快照」分块 mark_processed /
     * delete_records；快照 = 阶段 1 结束时扫过的最大 `vod_play_fail.id`，
     * 任务开始后新产生的行 id 恒大于它，不会被误伤。
     */
    private function finishPlayFailRows(PlayFailFilter $filter, int $snapshot, string $finish): void
    {
        $cursor = 0;
        while (true) {
            $query = Db::name('vod_play_fail')->where('id', '>', $cursor)->where('id', '<=', $snapshot)->order('id', 'asc')->limit(self::SCAN_CHUNK)->field(['id']);
            $filter->applyToQuery($query);
            $ids = array_map('intval', $query->column('id'));
            if ($ids === []) {
                return;
            }

            $this->finishPlayFailRowsByIds($ids, $finish);
            $cursor = max($ids);

            if (count($ids) < self::SCAN_CHUNK) {
                return;
            }
        }
    }

    /**
     * 对给定的 playfail 行 ids 执行收尾（mark_processed / delete_records）。
     *
     * @param array<int, int> $ids
     */
    private function finishPlayFailRowsByIds(array $ids, string $finish): void
    {
        if ($finish === 'delete_records') {
            Db::name('vod_play_fail')->whereIn('id', $ids)->delete();
        } else {
            Db::name('vod_play_fail')->whereIn('id', $ids)->update(['status' => 1]);
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        $progress = $this->readProgress($row);

        return [
            'task_id'       => (int) $row['id'],
            'status'        => self::STATUS_TEXT[(int) $row['status']] ?? 'failed',
            'matched'       => (int) $row['matched'],
            'processed'     => (int) $row['processed'],
            'updated'       => (int) $row['updated'],
            'skipped'       => $progress['skipped'],
            'skipped_ids'   => $progress['skipped_ids'],
            'error_message' => $row['error_message'] === null ? null : (string) $row['error_message'],
            'created_at'    => (string) $row['created_at'],
            'finished_at'   => $row['finished_at'] === null ? null : (string) $row['finished_at'],
        ];
    }
}
