<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Collect\FetchJob;
use app\common\service\http\CredentialMask;
use app\common\service\metric\MetricsService;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;
use think\facade\Queue;

/**
 * 采集运行状态机（阶段 8「采集与数据交换」计划 8B，v11 取舍 1/2）：`collect_run`
 * 落库记录断点（`current_page`）与计数，状态机 `queued→running→done`/`failed`/
 * `cancelled`；断点续采 = 从 `current_page+1` 重新投递 `collect.fetch`。
 *
 * `current_page` 语义：已经**完整处理完**（`collect.ingest` 落库计数完毕）
 * 的最后一页页码；下一个要抓的页 = `current_page + 1`。
 */
final class CollectRunService
{
    use ConcernsStrictIntegers;

    public const STATUS_QUEUED    = 0;
    public const STATUS_RUNNING   = 1;
    public const STATUS_DONE      = 2;
    public const STATUS_FAILED    = 3;
    public const STATUS_CANCELLED = 4;

    private const ACTIVE_STATUSES = [self::STATUS_QUEUED, self::STATUS_RUNNING];

    /** 可续采列表的条数上限（每个资源站至多一条）。 */
    private const RESUMABLE_MAX = 50;

    private const AC_MODES = ['all', 'hours', 'ids'];

    /** 后台发起（`param.trigger`）：翻页按 `collect.page_interval_seconds` 间隔。 */
    public const TRIGGER_ADMIN = 'admin';

    /** 计划任务发起：翻页不间隔（v10 计划任务走 `api.php` 入口，`Collect.php` 在 `ENTRANCE == 'api'` 时直接抓下一页）。 */
    public const TRIGGER_SCHEDULE = 'schedule';

    public function __construct(
        private readonly MetricsService $metricsService,
        private readonly CollectTypeSyncService $typeSyncService,
    ) {
    }

    /**
     * `auto_bind`（布尔，服务层默认 false）为真时，启动前照 v10「一键采集」先静默自动绑定
     * 一次分类（`CollectTypeSyncService::autoBindSilently()`，失败不阻塞、只记日志）；
     * 后台手动入口默认传 true，计划任务路径（`CollectRunAction`）不传，保持 v10 定时采集
     * 不做绑定的行为。静默绑定在事务之前完成——`FetchJob` 一入队就可能被 worker 取走，
     * 绑定必须先于入队落库。`auto_bind` 不进 `param` 快照。
     *
     * `$trigger`写进 `param.trigger`，`IngestJob` 据此决定翻页是否间隔；只从方法参数取，请求体里的同名字段
     * 被 `normalizeStartParams()` 丢弃。
     *
     * @param array<string, mixed> $params `ac`（all/hours/ids）、`h`（ac=hours 必填）、
     *                                      `ids`（ac=ids 必填，正整数或原样保留的远端 ID 字符串列表）、`start_page`（默认 1）、
     *                                      `auto_bind`（默认 false）；可选的按次参数见 {@see CollectRunOverrides}
     * @param self::TRIGGER_*      $trigger
     *
     * @return array<string, mixed>
     */
    public function start(int $collectId, array $params, string $trigger = self::TRIGGER_ADMIN): array
    {
        $normalized            = $this->normalizeStartParams($params);
        $normalized['trigger'] = $trigger;

        $autoBind = false;
        if (array_key_exists('auto_bind', $params)) {
            if (!is_bool($params['auto_bind'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $autoBind = $params['auto_bind'];
        }

        if ($autoBind) {
            $this->typeSyncService->autoBindSilently($collectId);
        }

        $runId = Db::transaction(function () use ($collectId, $normalized): int {
            // 独立审核第二轮返工 P1-1：先锁父行 `collect` 再查 active run——
            // 原来 `collect` 查询在事务外、不加锁，两个并发的「启动」请求可能
            // 都读到"资源站存在"这个快照后，各自进入事务查 active run（这一步
            // 有锁，但锁的是 collect_run 而不是 collect，且此时对方事务可能
            // 还没插入那一行），仍然都判定"没有 active run"而双双插入。改成
            // 先 `SELECT ... FOR UPDATE` 锁住 `collect` 这一行本身，同一
            // `collect_id` 的并发启动请求会在这里排队，后进入的一定能看到前一个
            // 已提交事务插入的 active run。
            $collect = Db::name('collect')->where('id', $collectId)->lock(true)->find();
            if ($collect === null) {
                throw new ApiException(ErrorCode::NotFound);
            }

            // ：同一资源站允许并行运行（v10 多窗口采集），只拒绝参数完全相同的副本。
            $this->assertNoSameParamsActive($collectId, $normalized, 0);

            $now = date('Y-m-d H:i:s');

            return (int) Db::name('collect_run')->insertGetId([
                'collect_id'    => $collectId,
                'status'        => self::STATUS_RUNNING,
                'param'         => json_encode($normalized, JSON_UNESCAPED_UNICODE),
                'current_page'  => $normalized['start_page'] - 1,
                'total_pages'   => 0,
                'success_count' => 0,
                'skipped_count' => 0,
                'failed_count'  => 0,
                'last_error'    => null,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
        });

        Queue::push(FetchJob::class, ['run_id' => $runId, 'page' => $normalized['start_page']], 'collect.fetch');

        return $this->detail($runId);
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(int $runId): array
    {
        Db::transaction(function () use ($runId): void {
            $run = Db::name('collect_run')->where('id', $runId)->lock(true)->find();
            if ($run === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
            if (!in_array((int) $run['status'], self::ACTIVE_STATUSES, true)) {
                throw new ApiException(ErrorCode::CollectRunNotCancellable);
            }

            Db::name('collect_run')->where('id', $runId)->update([
                'status'     => self::STATUS_CANCELLED,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        });

        return $this->detail($runId);
    }

    /**
     * 续采：只允许 `failed`/`cancelled` 状态，从 `current_page + 1` 重新投递。
     *
     * @return array<string, mixed>
     */
    public function resume(int $runId): array
    {
        $nextPage = Db::transaction(function () use ($runId): int {
            $run = Db::name('collect_run')->where('id', $runId)->find();
            if ($run === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
            // 与 start() 同一把锁（先父行 collect 再 collect_run），续采出的运行也不能与在跑运行参数相同。
            Db::name('collect')->where('id', $run['collect_id'])->lock(true)->find();
            $run = Db::name('collect_run')->where('id', $runId)->lock(true)->find();
            if ($run === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
            if (!in_array((int) $run['status'], [self::STATUS_FAILED, self::STATUS_CANCELLED], true)) {
                throw new ApiException(ErrorCode::CollectRunNotResumable);
            }
            $this->assertNoSameParamsActive((int) $run['collect_id'], (array) json_decode((string) $run['param'], true), $runId);

            Db::name('collect_run')->where('id', $runId)->update([
                'status'     => self::STATUS_RUNNING,
                'last_error' => null,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return (int) $run['current_page'] + 1;
        });

        Queue::push(FetchJob::class, ['run_id' => $runId, 'page' => $nextPage], 'collect.fetch');

        return $this->detail($runId);
    }

    /**
     * 可续采的运行：
     * 每个资源站只看**最近一个**运行，它是 `failed`/`cancelled` 才列出——v10 断点缓存只保留最近那次、采完即清，
     * 更早的中断已被后来的运行覆盖，不再续采。每项是运行详情加 `collect_name`，按运行 id 倒序，最多 {@see RESUMABLE_MAX} 条。
     *
     * @return list<array<string, mixed>>
     */
    public function resumable(): array
    {
        // `group()` 只在 Query 上声明，同 `DashboardTrendsService` 加标注收窄。
        /** @var \think\db\Query $query */
        $query     = Db::name('collect_run');
        $latestIds = $query->group('collect_id')->column('MAX(id)');
        if ($latestIds === []) {
            return [];
        }

        $rows = Db::name('collect_run')
            ->whereIn('id', array_map('intval', $latestIds))
            ->whereIn('status', [self::STATUS_FAILED, self::STATUS_CANCELLED])
            ->order('id', 'desc')
            ->limit(self::RESUMABLE_MAX)
            ->select()->toArray();
        $names = Db::name('collect')->whereIn('id', array_column($rows, 'collect_id'))->column('name', 'id');

        return array_values(array_map(fn (array $row): array => $this->format($row) + ['collect_name' => (string) ($names[$row['collect_id']] ?? '')], $rows));
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $collectId, int $page, int $perPage): array
    {
        $query = Db::name('collect_run')->where('collect_id', $collectId);
        $total = (clone $query)->count();

        $rows = $query->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $runId): array
    {
        return $this->format($this->findOrFail($runId));
    }

    /**
     * @return array<string, mixed>
     */
    public function findRaw(int $runId): array
    {
        return $this->findOrFail($runId);
    }

    /**
     * 供 `IngestJob` 在处理完一页后调用：累加计数、推进 `current_page`，
     * 到达最后一页时置 `done`。
     *
     * 独立审核第二轮返工 P1-1：改成一次带 `WHERE status=running AND
     * current_page=page-1` 条件的原子 `UPDATE`（计数用 `Db::raw()` 在同一条
     * SQL 里原地累加），不再是"先 `SELECT ... FOR UPDATE` 读整行、算好新值
     * 再 `UPDATE`"——两页的 `IngestJob` 因为 think-queue 的 at-least-once
     * 语义被重复投递/乱序到达时，`current_page=page-1` 这个条件天然只会在
     * "这一页确实是下一页要处理的页"时才匹配：同一页重复执行，第二次
     * `current_page` 已经推进过，条件不匹配，不会重复计数；末页 `done` 之后
     * 一个迟到的、更早页码的 `IngestJob` 到达时，`current_page` 早就前进到
     * 了末页，同样不匹配，不会把 `done` 的状态和计数往回改。返回是否真的
     * 生效——调用方（`IngestJob`）据此决定要不要投递下一页 `FetchJob`。
     */
    public function completePage(int $runId, int $page, int $inserted, int $updated, int $skipped, int $failed): bool
    {
        $affected = Db::name('collect_run')
            ->where('id', $runId)
            ->where('status', self::STATUS_RUNNING)
            ->where('current_page', $page - 1)
            ->update([
                'current_page'  => $page,
                'success_count' => Db::raw('success_count + ' . ($inserted + $updated)),
                'skipped_count' => Db::raw('skipped_count + ' . $skipped),
                'failed_count'  => Db::raw('failed_count + ' . $failed),
                'status'        => Db::raw('CASE WHEN total_pages > 0 AND total_pages <= ' . $page . ' THEN ' . self::STATUS_DONE . ' ELSE ' . self::STATUS_RUNNING . ' END'),
                'updated_at'    => date('Y-m-d H:i:s'),
            ]);

        // 阶段 17「监控与安全」计划任务包 17B「指标与监控」：只在这次
        // 更新真的把 run 推进到终态 done 时才计一次「采集运行成功」——
        // 用一次额外的 SELECT 确认（而不是在 PHP 里重算上面那条 CASE
        // 表达式的条件），避免两处对"是否到达末页"的判断各写一份、日后
        // 改其中一处漏改另一处。`$affected === 0` 时这次调用本身就没有
        // 生效（迟到/重复的页，见类文档），不查也不计。
        if ($affected > 0) {
            $status = Db::name('collect_run')->where('id', $runId)->value('status');
            if ((int) $status === self::STATUS_DONE) {
                $this->metricsService->incrementCounter(MetricsService::METRIC_COLLECT_RUN_SUCCESS);
            }
        }

        return $affected > 0;
    }

    public function setTotalPages(int $runId, int $totalPages): void
    {
        Db::name('collect_run')->where('id', $runId)->update([
            'total_pages' => $totalPages,
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 网络/解析错误：写 `last_error` 并置 `failed`，停止自动续页——恢复靠
     * 站长显式调用「续采」。独立审核第二轮返工 P1-2：`ClientError`/解析
     * 失败/`BlockedUrlException`，以及可重试的网络错误耗尽重试次数后，
     * 均落到这里；仅当 run 仍是 `running` 时才生效（同 `completePage()`
     * 的思路——挡住一个迟到的、针对已经 `done`/`cancelled` 的 run 的失败
     * 回调把状态往回改成 `failed`）。
     */
    public function markFailed(int $runId, string $message): void
    {
        $affected = Db::name('collect_run')
            ->where('id', $runId)
            ->where('status', self::STATUS_RUNNING)
            ->update([
                'status'     => self::STATUS_FAILED,
                'last_error' => CredentialMask::mask($message),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

        // 阶段 17「监控与安全」计划任务包 17B：只在这次调用真的把 run
        // 推进到 failed 时才计数——挡住一个迟到的、针对已经终态的 run
        // 的失败回调重复计数（同 `completePage()` 的思路）。
        if ($affected > 0) {
            $this->metricsService->incrementCounter(MetricsService::METRIC_COLLECT_RUN_FAILURE);
        }
    }

    /**
     * 独立审核第二轮返工 P1-2：可重试的网络错误（`NetworkErrorKind::Timeout`/
     * `ServerError`/`ConnectionFailed` 且未达到重试上限）只记录 `last_error`，
     * 不改变 `status`/计数——run 仍是 `running`，`FetchJob` 随后会 `release()`
     * 把同一页重新入队重试。
     */
    public function recordTransientError(int $runId, string $message): void
    {
        Db::name('collect_run')
            ->where('id', $runId)
            ->where('status', self::STATUS_RUNNING)
            ->update([
                'last_error' => CredentialMask::mask($message),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }

    public function isCancelled(int $runId): bool
    {
        $status = Db::name('collect_run')->where('id', $runId)->value('status');

        return $status !== null && (int) $status === self::STATUS_CANCELLED;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function normalizeStartParams(array $params): array
    {
        $ac = $params['ac'] ?? null;
        if (!is_string($ac) || !in_array($ac, self::AC_MODES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $h = null;
        if ($ac === 'hours') {
            if (!array_key_exists('h', $params) || !$this->strictPosInt($params['h'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $h = (int) $params['h'];
        }

        $ids = [];
        if ($ac === 'ids') {
            if (!array_key_exists('ids', $params) || !is_array($params['ids']) || !array_is_list($params['ids']) || $params['ids'] === []) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            foreach ($params['ids'] as $id) {
                if (!(is_int($id) && $id > 0) && !(is_string($id) && preg_match('/\A[^\s,\p{Z}\p{Cc}\x{FEFF}]+\z/u', $id) === 1)) {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
                $ids[] = $id;
            }
        }

        $startPage = 1;
        if (array_key_exists('start_page', $params)) {
            if (!$this->strictPosInt($params['start_page'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $startPage = (int) $params['start_page'];
        }

        return ['ac' => $ac, 'h' => $h, 'ids' => $ids, 'start_page' => $startPage] + CollectRunOverrides::normalize($params);
    }

    /**
     * 该资源站已有参数相同（{@see paramsSignature()}）的进行中运行时拒绝；调用方须已锁住 `collect` 父行。
     *
     * @param array<string, mixed> $params
     */
    private function assertNoSameParamsActive(int $collectId, array $params, int $excludeRunId): void
    {
        $signature = self::paramsSignature($params);
        $active    = Db::name('collect_run')
            ->where('collect_id', $collectId)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->where('id', '<>', $excludeRunId)
            ->lock(true)
            ->column('param');
        foreach ($active as $param) {
            if (self::paramsSignature((array) json_decode((string) $param, true)) === $signature) {
                throw new ApiException(ErrorCode::CollectRunAlreadyActive);
            }
        }
    }

    /**
     * 运行参数的比较签名：去掉发起方 `trigger`，补齐缺省值（`h`/`ids`/`start_page`），`ids` 不计顺序，键排序。
     * 早期落库的 `param` 可能只有 `ac`，补齐后与完整快照可比。
     *
     * @param array<string, mixed> $params
     */
    public static function paramsSignature(array $params): string
    {
        unset($params['trigger']);
        $params += ['h' => null, 'ids' => [], 'start_page' => 1];
        $ids = array_map('strval', (array) $params['ids']);
        sort($ids);
        $params['ids'] = $ids;
        ksort($params);

        return (string) json_encode($params, JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $runId): array
    {
        $row = Db::name('collect_run')->where('id', $runId)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * `last_error` 输出时再打码一次：修复前落库的旧行可能带 appkey 明文。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'collect_id' => (int) $row['collect_id'],
            'status'     => match ((int) $row['status']) {
                self::STATUS_QUEUED    => 'queued',
                self::STATUS_RUNNING   => 'running',
                self::STATUS_DONE      => 'done',
                self::STATUS_FAILED    => 'failed',
                self::STATUS_CANCELLED => 'cancelled',
                default                => 'unknown',
            },
            'param'         => (array) json_decode((string) $row['param'], true),
            'current_page'  => (int) $row['current_page'],
            'total_pages'   => (int) $row['total_pages'],
            'success_count' => (int) $row['success_count'],
            'skipped_count' => (int) $row['skipped_count'],
            'failed_count'  => (int) $row['failed_count'],
            'last_error'    => $row['last_error'] !== null ? CredentialMask::mask((string) $row['last_error']) : null,
            'created_at'    => $row['created_at'],
            'updated_at'    => $row['updated_at'],
        ];
    }
}
