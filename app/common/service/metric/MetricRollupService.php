<?php

declare(strict_types=1);

namespace app\common\service\metric;

use app\common\util\Clock;
use DateTime;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Db;
use Throwable;

/**
 * `php think metric:rollup [--at=]` 的业务逻辑（阶段 17「监控与安全」
 * 计划任务包 17B）：把 `MetricsService` 写进 Valkey 的分钟桶汇总成
 * `metric_hour`，再把当天已有的 `metric_hour` 汇总成 `metric_day`
 * ——计划原文「命令 `metric:rollup`（分钟→小时→日）」的两段各对应
 * 一个方法，命令类里顺序各调一次。
 *
 * **`--at` 语义与既有先例一致**（`app\common\service\analytics\
 * StatRollupService`）：直接指定要计算的目标小时（截断到整点），不是
 * "现在几点"；未传时取"最近一个已经完整结束的小时"
 * （`floor(now, 小时) - 1 小时`）。测试固定传 `--at`，不依赖真实时钟，
 * 规避「分钟桶必然涉及时间」的时间边界脆弱性——不需要额外引入
 * `Clock` 依赖，沿用本仓库已验证过的写法。
 *
 * **幂等**：`rollupHour()`/`rollupDay()` 都是「同一事务内先删该 bucket
 * 的既有行、再插入新计算结果」（同 `StatRollupService` 既定写法），
 * `uk_metric_tag_bucket`/`uk_metric_tag_bucket_date` 唯一键是这个方案
 * 的基础。
 *
 * **并发**：「先删后插」在单写者下幂等，但 `schedule:tick`
 * 是把任务投进 `schedule.run` 队列异步执行的（`ScheduleService::enqueue()`
 * → `RunJob`）：`metric_flush_minute` 每分钟一轮、`metric_rollup` 每小时
 * `:10` 一轮，另有手动 `metric:rollup` 与 v10 兼容入口
 * `LegacyAnalyticsApiService::rollupHour()`，两个写者可能同时对同一
 * `(metric, tag, bucket)` 走「各自 DELETE → 各自 INSERT」，后者撞唯一键整笔
 * 回滚（官网 7 天：`metric_minute` 68 次、`metric_hour` 7 次），该整点桶
 * 从此永久缺失（`metric_hour` 不自动回补）。因此三处写入都带
 * `insert ... on duplicate key update`：并发写者已提交的行被本次结果覆盖
 * （最后写入者获胜，与单写者结果一致），不再抛 1062。
 * `rollupDay()` 只处理当天*已经存在于* `metric_hour` 的行
 * （不重新读 Valkey），因此必须先跑 `rollupHour()` 再跑
 * `rollupDay()`——`MetricRollup` 命令类保证这个调用顺序。
 *
 * **串行化**：upsert 只消除 1062，两个写者「各自 DELETE →
 * 各自 INSERT ... ON DUPLICATE」仍会在唯一键索引上互相等待成 1213 死锁（真实
 * 双进程并发用例可复现）。因此三个写路径再加 MySQL 命名锁 `GET_LOCK()`：小时桶
 * 锁住整段 delete+upsert、分钟桶逐分钟锁、日桶锁住整段。锁按 bucket 字符串 sha1
 * 截断到 40 位（< 64 上限），等待 60 秒，`finally` 必须 `RELEASE_LOCK`（连接级锁
 * 不随事务释放）。upsert 保留作为滚动发布期间旧进程仍可能并发的第二道防线。
 */
final class MetricRollupService
{
    /**
     * `rollupDay()` 每页处理的 `(metric, tag)` 分组数。
     *
     * 旧实现把当天 `metric_hour` 全量 `select()` 进 PHP 再聚合：官网单小时最多约
     * 4.4 万个 tag，一天几十万～上百万行，`PDOConnection::getResult()`（`fetchAll`）
     * 在 256M `memory_limit` 下每小时 `:11` 必炸。改成按 `metric` + `tag` 键集分页：
     * 让 MySQL 做 `GROUP BY` 聚合，每页取 1000 组、算完立即批量写入，PHP 侧内存
     * 只与页大小相关，与当天数据量无关。分页键 `tag` 有 `uk_metric_tag_bucket`
     * 索引前缀可用，不需要额外加索引。
     */
    private const DAY_ROLLUP_PAGE_SIZE = 1000;

    /**
     * 并发/重跑写入的幂等键：命中唯一键时用本次算出的值覆盖，不报 1062。
     * `created_at` 故意不覆盖——保留该行第一次落库的时间。
     */
    private const UPSERT_HOUR_FIELDS   = ['event_count', 'sum_value', 'max_value', 'min_value', 'minute_count', 'computed_at', 'updated_at'];
    private const UPSERT_MINUTE_FIELDS = ['event_count', 'sum_value', 'max_value', 'min_value'];
    private const UPSERT_DAY_FIELDS    = ['event_count', 'sum_value', 'max_value', 'min_value', 'minute_count', 'computed_at', 'updated_at'];

    /** `rollupHour()` 批量写入 `metric_hour` 的每批行数：官网单小时约 4.4 万 tag，整批拼 SQL 没必要。 */
    private const HOUR_INSERT_CHUNK = 500;

    /**
     * `Db::name()` 的声明返回类型是 `think\db\BaseQuery`（无 `duplicate()`），运行时是
     * `think\db\Query`；用 `@var` 显式标注给 PHPStan，不改变运行时行为（同
     * `TypeI18n::upsert()`、`ContentQualityService`）。
     */
    /** @param list<array<string, mixed>> $rows */
    private static function upsertHourRows(array $rows): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('metric_hour');
        $query->duplicate(self::UPSERT_HOUR_FIELDS)->insertAll($rows);
    }

    /** @param list<array<string, mixed>> $rows */
    private static function upsertMinuteRows(array $rows): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('metric_minute');
        $query->duplicate(self::UPSERT_MINUTE_FIELDS)->insertAll($rows);
    }

    /** @param list<array<string, mixed>> $rows */
    private static function upsertDayRows(array $rows): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('metric_day');
        $query->duplicate(self::UPSERT_DAY_FIELDS)->insertAll($rows);
    }

    public function __construct(private readonly MetricsService $metricsService, private readonly Clock $clock)
    {
    }

    /**
     * @return array{bucket_start: string, groups: int}
     *
     * @throws InvalidArgumentException `--at` 格式非法
     */
    public function rollupHour(?string $at): array
    {
        $bucketStart = self::resolveHourBucket($at);
        $aggregated  = $this->metricsService->readHourBuckets((int) strtotime($bucketStart));
        $now         = date('Y-m-d H:i:s');

        $this->withBucketLock('hour:' . $bucketStart, static function () use ($aggregated, $bucketStart, $now): void {
            Db::startTrans();
            try {
                Db::name('metric_hour')->where('bucket_start', $bucketStart)->delete();
                $rows = [];
                foreach ($aggregated as $groupKey => $value) {
                    [$metric, $tag] = explode('|', $groupKey, 2);
                    $rows[]         = [
                        'metric'       => $metric,
                        'tag'          => $tag,
                        'bucket_start' => $bucketStart,
                        'event_count'  => $value['count'],
                        'sum_value'    => $value['sum'],
                        'max_value'    => $value['max'],
                        'min_value'    => $value['min'],
                        'minute_count' => $value['minutes'],
                        'computed_at'  => $now,
                        'created_at'   => $now,
                        'updated_at'   => $now,
                    ];
                    if (count($rows) >= self::HOUR_INSERT_CHUNK) {
                        self::upsertHourRows($rows);
                        $rows = [];
                    }
                }
                if ($rows !== []) {
                    self::upsertHourRows($rows);
                }
                Db::commit();
            } catch (Throwable $e) {
                Db::rollback();

                throw $e;
            }
        });

        // ：顺带把这一小时的 60 个分钟写进 `metric_minute`（`metric:flush-minute` 漏跑的分钟在这里补齐）。
        $startMinute = MetricsService::minuteEpoch((float) strtotime($bucketStart));
        $this->persistMinutes($startMinute, $startMinute + 59);

        return ['bucket_start' => $bucketStart, 'groups' => count($aggregated)];
    }

    /**
     * ：`metric:flush-minute` 的落点。把最近 `$lookback` 个**已经结束**的分钟（不含当前这一分钟）写进 `metric_minute`。
     *
     * @return array{minutes: int, rows: int}
     *
     * @throws MetricsUnavailableException Valkey 不可用
     */
    public function flushRecentMinutes(int $lookback = 5): array
    {
        $current = MetricsService::minuteEpoch($this->clock->now());

        return $this->persistMinutes($current - max(1, $lookback), $current - 1);
    }

    /**
     * 把 `[$fromMinute, $toMinute]`（分钟纪元，闭区间）每个分钟的 Valkey 分钟桶写进 `metric_minute`：同一分钟先删后插（重写覆盖、
     * 可重复执行）。**桶读出来是空的不删表里已有的行**——Valkey 分钟桶只保留 2 小时，`metric:rollup --at=<更早的整点>` 补跑时
     * 读到的是已过期的空桶，删掉就把之前写好的分钟数据清空了；真正没有流量的分钟本来就没有行，不删也不会多出数据。
     *
     * @return array{minutes: int, rows: int}
     *
     * @throws MetricsUnavailableException Valkey 不可用
     */
    public function persistMinutes(int $fromMinute, int $toMinute): array
    {
        $minutes = 0;
        $rows    = 0;
        for ($minute = $fromMinute; $minute <= $toMinute; ++$minute) {
            $bucket = $this->metricsService->readMinuteBucket($minute);
            if ($bucket === []) {
                continue;
            }
            $bucketStart = date('Y-m-d H:i:00', $minute * 60);
            $now         = date('Y-m-d H:i:s');
            $this->withBucketLock('minute:' . $bucketStart, static function () use ($bucket, $bucketStart, $now): void {
                Db::transaction(static function () use ($bucket, $bucketStart, $now): void {
                    Db::name('metric_minute')->where('bucket_start', $bucketStart)->delete();
                    $insert = [];
                    foreach ($bucket as $groupKey => $value) {
                        [$metric, $tag] = explode('|', $groupKey, 2);
                        $insert[]       = [
                            'metric'       => $metric,
                            'tag'          => $tag,
                            'bucket_start' => $bucketStart,
                            'event_count'  => $value['count'],
                            'sum_value'    => $value['sum'],
                            'max_value'    => $value['max'],
                            'min_value'    => $value['min'],
                            'created_at'   => $now,
                        ];
                    }
                    self::upsertMinuteRows($insert);
                });
            });
            ++$minutes;
            $rows += count($bucket);
        }

        return ['minutes' => $minutes, 'rows' => $rows];
    }

    /**
     * 把 `metric_hour` 里 `bucket_date` 当天的全部行按 `metric`+`tag`
     * 重新求和，覆盖写 `metric_day` 对应的行。`sum_value` 只要当天任意
     * 一个小时非 `NULL` 就参与求和（`NULL` 视为"这个小时没有该分组的
     * 直方图观测"，不是 0，两者混合求和时 `NULL` 直接跳过）。
     *
     * @return array{bucket_date: string, groups: int}
     *
     * @throws InvalidArgumentException `--at` 格式非法
     */
    public function rollupDay(?string $at): array
    {
        $bucketDate = self::resolveDayBucket($at);
        $from       = $bucketDate . ' 00:00:00';
        $to         = date('Y-m-d 00:00:00', (int) strtotime($bucketDate . ' +1 day'));
        $now        = date('Y-m-d H:i:s');

        /** @var \think\db\Query $metricsQuery */
        $metricsQuery = Db::name('metric_hour');

        /** @var list<string> $metrics 当天有数据的所有指标名（数量是常数级，不会随 tag 数增长） */
        $metrics = $metricsQuery
            ->where('bucket_start', '>=', $from)
            ->where('bucket_start', '<', $to)
            ->group('metric')
            ->order('metric', 'asc')
            ->column('metric');

        $groups = 0;

        $this->withBucketLock('day:' . $bucketDate, function () use ($metrics, $bucketDate, $from, $to, $now, &$groups): void {
            Db::startTrans();
            try {
                Db::name('metric_day')->where('bucket_date', $bucketDate)->delete();
                foreach ($metrics as $metric) {
                    $groups += $this->rollupDayMetric((string) $metric, $bucketDate, $from, $to, $now);
                }
                Db::commit();
            } catch (Throwable $e) {
                Db::rollback();

                throw $e;
            }
        });

        return ['bucket_date' => $bucketDate, 'groups' => $groups];
    }

    /**
     * 单个指标的当日汇总：按 `tag` 键集分页（`WHERE tag > ? ORDER BY tag LIMIT n`），
     * 聚合交给 MySQL（`SUM`/`MAX`/`MIN` 与旧 PHP 实现的 NULL 语义一致），每页写入
     * `metric_day` 后丢弃，内存只与页大小相关。
     *
     * @return int 写入的分组数
     */
    private function rollupDayMetric(string $metric, string $bucketDate, string $from, string $to, string $now): int
    {
        $written = 0;
        $lastTag = null;

        while (true) {
            /** @var \think\db\Query $query */
            $query = Db::name('metric_hour');

            $query
                ->field('tag, SUM(event_count) AS event_count, SUM(sum_value) AS sum_value, MAX(max_value) AS max_value, MIN(min_value) AS min_value, SUM(minute_count) AS minute_count')
                ->where('metric', $metric)
                ->where('bucket_start', '>=', $from)
                ->where('bucket_start', '<', $to)
                ->group('tag')
                ->order('tag', 'asc')
                ->limit(self::DAY_ROLLUP_PAGE_SIZE);
            if ($lastTag !== null) {
                $query->where('tag', '>', $lastTag);
            }

            /** @var list<array<string, mixed>> $page */
            $page = $query->select()->toArray();
            if ($page === []) {
                break;
            }

            $rows = [];
            foreach ($page as $row) {
                $rows[] = [
                    'metric'       => $metric,
                    'tag'          => (string) $row['tag'],
                    'bucket_date'  => $bucketDate,
                    'event_count'  => $row['event_count'],
                    'sum_value'    => $row['sum_value'],
                    'max_value'    => $row['max_value'],
                    'min_value'    => $row['min_value'],
                    'minute_count' => $row['minute_count'],
                    'computed_at'  => $now,
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ];
            }
            self::upsertDayRows($rows);
            $written += count($rows);

            $lastTag = (string) $page[count($page) - 1]['tag'];
            if (count($page) < self::DAY_ROLLUP_PAGE_SIZE) {
                break;
            }
        }

        return $written;
    }

    /**
     * MySQL 命名锁串行化同一 bucket 的 delete+upsert。
     *
     * `GET_LOCK` 是连接级锁、与事务无关，必须在 finally 释放；拿不到锁抛
     * RuntimeException，让 schedule:tick 记失败而不是静默留下缺桶。
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function withBucketLock(string $bucket, callable $callback): mixed
    {
        $name = 'cmsai:metric:' . substr(sha1($bucket), 0, 40);
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        /** @var list<array<string, mixed>> $rows */
        $rows = $connection->query('SELECT GET_LOCK(?, 60) AS acquired', [$name]);
        if ((int) ($rows[0]['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('metric bucket lock timeout: ' . $bucket);
        }

        try {
            return $callback();
        } finally {
            $connection->query('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function resolveHourBucket(?string $at): string
    {
        if ($at === null) {
            return date('Y-m-d H:00:00', (int) strtotime('-1 hour'));
        }

        $parsed = DateTime::createFromFormat('Y-m-d H:i', $at) ?: DateTime::createFromFormat('Y-m-d H:i:s', $at);
        if ($parsed === false) {
            throw new InvalidArgumentException('--at 格式非法，需要 "Y-m-d H:i" 形如 2026-09-20 13:00');
        }

        return $parsed->format('Y-m-d H:00:00');
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function resolveDayBucket(?string $at): string
    {
        if ($at === null) {
            return date('Y-m-d', (int) strtotime('-1 day'));
        }

        $parsed = DateTime::createFromFormat('Y-m-d H:i', $at) ?: DateTime::createFromFormat('Y-m-d H:i:s', $at);
        if ($parsed === false) {
            throw new InvalidArgumentException('--at 格式非法，需要 "Y-m-d H:i" 形如 2026-09-20 13:00');
        }

        return $parsed->format('Y-m-d');
    }
}
