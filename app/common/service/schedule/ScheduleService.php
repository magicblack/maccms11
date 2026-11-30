<?php

declare(strict_types=1);

namespace app\common\service\schedule;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Schedule\RunJob;
use RuntimeException;
use think\facade\Db;
use think\facade\Queue;

/**
 * 定时任务管理业务逻辑（阶段 12「后台管理全集」计划任务包 12F）。
 *
 * 手动触发走队列（`schedule.run`），本类只负责：校验 key、拿并发锁、
 * 写入 `schedule_run`「running」行、入队——不在请求内同步执行任何命令，
 * 真正的执行与状态回写在 {@see \app\common\job\Schedule\RunJob}。
 *
 * 并发保护（取舍见 `docs/contracts/admin-schedules.md`「并发保护」一节）：
 * `schedule_lock` 每个 key 一行，`trigger()` 在事务内 `SELECT ... FOR
 * UPDATE` 锁该行，写法照抄 `CollectRunService::start()`
 * 「先锁父行再查 active run」的既有范式——同一 key 的并发触发请求会在这里
 * 排队，后进入的一定能看到前一个已提交事务写入的 running 状态。
 *
 * **这把锁只覆盖"后台手动触发之间"，不覆盖 <部署服务器> scheduler 每 60 秒
 * 自动跑的那一份执行**——scheduler 的 shell 循环直接 `php think
 * <command>`，完全不经过这张表。也就是说站长手动点一下的同一秒，
 * scheduler 可能正在跑同一个命令，这种"手动 vs 自动"的并发本类不拦截，
 * 依赖每个被登记命令自身的并发安全（这是登记进 `ScheduleRegistry` 的
 * 前提条件）。详见 admin-schedules.md「并发保护」一节，不要只看这段
 * docblock 就以为点一下按钮能保证独占执行。
 *
 * 看门狗：命中 running 但对应 `schedule_run.started_at` 已超过
 * {@see self::WATCHDOG_TIMEOUT_SECONDS} 视为卡死（承载 Job 的 worker 被杀，
 * 既没有 delete() 也没有 release()），在同一个事务里把旧记录复位为
 * failed、锁复位为 idle，再继续本次触发——惰性检测，不需要独立扫描命令
 * （取舍见类文档与 admin-schedules.md「卡死看门狗」一节）。
 *
 * **已知限制：判定依据是开始时间，不是心跳**，分不清"卡死"和"合法地跑
 * 得比较久"——`user_profile_calc` 这类随数据量线性增长耗时的任务，正常
 * 运行超过阈值会被误判为卡死并被并跑一次。风险清单与后续心跳改造计划
 * 见 admin-schedules.md「卡死看门狗」一节，本包不在此处修复。
 */
final class ScheduleService
{
    /** 看门狗判定阈值：running 状态超过这么多秒无进展即判定为卡死。 */
    private const WATCHDOG_TIMEOUT_SECONDS = 1800;

    /**
     * `GET /admin/schedules`。
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        $latestByKey = [];
        foreach (Db::name('schedule_run')->order('id', 'desc')->select()->toArray() as $row) {
            $key = (string) $row['schedule_key'];
            if (!array_key_exists($key, $latestByKey)) {
                $latestByKey[$key] = $row;
            }
        }

        $disabled = array_flip($this->disabledKeys());

        $items = [];
        foreach (ScheduleRegistry::all() as $entry) {
            /** @var array<string, int|string> $frequency */
            $frequency = $entry['frequency'];
            $items[]   = [
                'key'         => $entry['key'],
                'command'     => $entry['command'],
                'description' => $entry['description'],
                'frequency'   => $frequency,
                'next_run_at' => $this->nextRunAt($frequency),
                'last_run'    => array_key_exists($entry['key'], $latestByKey)
                    ? $this->formatRun($latestByKey[$entry['key']])
                    : null,
                // 不可停用的任务恒为启用，不看库里这一列（见 `docs/contracts/admin-schedules.md`「单任务启停」）。
                'enabled'    => !$entry['toggleable'] || !array_key_exists($entry['key'], $disabled),
                'toggleable' => $entry['toggleable'],
            ];
        }

        return $items;
    }

    /**
     * `schedule_lock.enabled=0` 的 key 清单。**只是库里的原始值**，不看是否可停用——
     * 「不可停用的任务不受清单影响」由调用方（`list()`、`ScheduleTick`）按注册表的 `toggleable` 判断。
     *
     * @return list<string>
     */
    public function disabledKeys(): array
    {
        return array_values(array_map('strval', Db::name('schedule_lock')->where('enabled', 0)->column('schedule_key')));
    }

    /**
     * `PUT /admin/schedules/{key}/enabled`：启用/停用一个声明了可停用的任务。
     *
     * @return array{key: string, enabled: bool, toggleable: bool}
     *
     * @throws ApiException not_found（未登记的 key）/ schedule_not_toggleable
     */
    public function setEnabled(string $key, bool $enabled): array
    {
        $this->assertKnown($key);

        if (!ScheduleRegistry::isToggleable($key)) {
            throw new ApiException(ErrorCode::ScheduleNotToggleable);
        }

        if (Db::name('schedule_lock')->where('schedule_key', $key)->find() === null) {
            // 与 trigger() 同一个不变量：schedule_lock 由迁移按注册表播种，两者必须一致。
            throw new RuntimeException("schedule_lock 缺少 key={$key} 的行，迁移与注册表不一致");
        }

        Db::name('schedule_lock')->where('schedule_key', $key)->update([
            'enabled'    => $enabled ? 1 : 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return ['key' => $key, 'enabled' => $enabled, 'toggleable' => true];
    }

    /**
     * `GET /admin/schedules/{key}/runs`。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     *
     * @throws ApiException not_found（未登记的 key）
     */
    public function listRuns(string $key, int $page, int $perPage): array
    {
        $this->assertKnown($key);

        /** @var \think\db\Query $builder */
        $builder = Db::name('schedule_run')->where('schedule_key', $key);
        $total   = (clone $builder)->count();
        $rows    = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return [
            'items' => array_map($this->formatRun(...), $rows),
            'total' => $total,
        ];
    }

    /**
     * `POST /admin/schedules/{key}/run`。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found（未登记的 key）/ schedule_disabled / schedule_already_running
     */
    public function trigger(string $key, int $adminId): array
    {
        $this->assertKnown($key);

        $runId = Db::transaction(function () use ($key, $adminId): int {
            $lock = Db::name('schedule_lock')->where('schedule_key', $key)->lock(true)->find();
            if ($lock === null) {
                // 理论上到不了：schedule_lock 由迁移按 ScheduleRegistry::keys()
                // 逐一播种，两者必须始终一致（tests/Unit/Schedule/
                // ScheduleRegistryTest.php 断言过这个不变量）。
                throw new RuntimeException("schedule_lock 缺少 key={$key} 的行，迁移与注册表不一致");
            }

            // 照 v10：停用的任务连手动立即执行也不跑（`Timming.php:56`，`enforce` 也在 `status=='1'` 里面）。
            // 只对声明了可停用的任务生效；在已持有的行锁内判断，不多一次查询。
            if (ScheduleRegistry::isToggleable($key) && (int) $lock['enabled'] === 0) {
                throw new ApiException(ErrorCode::ScheduleDisabled);
            }

            $now = date('Y-m-d H:i:s');

            if ($lock['status'] === 'running') {
                $currentRun = $lock['current_run_id'] !== null
                    ? Db::name('schedule_run')->where('id', $lock['current_run_id'])->find()
                    : null;

                $stuck = $currentRun !== null
                    && $currentRun['status'] === 'running'
                    && strtotime((string) $currentRun['started_at']) < time() - self::WATCHDOG_TIMEOUT_SECONDS;

                if (!$stuck) {
                    throw new ApiException(ErrorCode::ScheduleAlreadyRunning);
                }

                // 看门狗复位：旧记录判定为卡死，置为 failed，锁复位后继续本次触发。
                Db::name('schedule_run')->where(['id' => $currentRun['id'], 'status' => 'running'])->update([
                    'status'      => 'failed',
                    'finished_at' => $now,
                    'output'      => '看门狗判定超时：运行记录超过 ' . self::WATCHDOG_TIMEOUT_SECONDS . ' 秒无进展，自动置为失败',
                    'updated_at'  => $now,
                ]);
            }

            $runId = (int) Db::name('schedule_run')->insertGetId([
                'schedule_key' => $key,
                'trigger_type' => 'manual',
                'status'       => 'running',
                'admin_id'     => $adminId,
                'started_at'   => $now,
                'finished_at'  => null,
                'output'       => null,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);

            Db::name('schedule_lock')->where('schedule_key', $key)->update([
                'status'         => 'running',
                'current_run_id' => $runId,
                'updated_at'     => $now,
            ]);

            return $runId;
        });

        Queue::push(RunJob::class, ['run_id' => $runId, 'key' => $key], 'schedule.run');

        $row = Db::name('schedule_run')->where('id', $runId)->find();

        return $this->formatRun($row);
    }

    /**
     * @throws ApiException not_found
     */
    private function assertKnown(string $key): void
    {
        if (!ScheduleRegistry::isKnown($key)) {
            throw new ApiException(ErrorCode::NotFound);
        }
    }

    /**
     * 「下次预计时间」口径见 `docs/contracts/admin-schedules.md`：
     * every_cycle 类任务没有独立的下一次时刻，恒返回 null；daily_at/
     * hourly_at 按 scheduler「命中 `date +%H%M`/`date +%M` 即触发」的实际
     * 行为算下一次命中时刻。
     *
     * @param array<string, int|string> $frequency
     */
    private function nextRunAt(array $frequency): ?string
    {
        $now = time();

        return match ($frequency['type']) {
            'every_cycle' => null,
            'daily_at'    => $this->nextDailyAt((string) $frequency['time'], $now),
            'hourly_at'   => $this->nextHourlyAt((int) $frequency['minute'], $now),
            default       => null,
        };
    }

    private function nextDailyAt(string $time, int $now): string
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        // mktime() 静态类型是 int|false，但入参全部来自 (int) date(...)/已校验的
        // 常量范围（0-23 时 0-59 分），实际不会返回 false；(int) 转换只是满足
        // PHPStan（strtotime()/date() 第二个参数要求 int|null，不接受 int|false）。
        $candidate = (int) mktime($hour, $minute, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
        if ($candidate <= $now) {
            $candidate = (int) strtotime('+1 day', $candidate);
        }

        return date('Y-m-d H:i:s', $candidate);
    }

    private function nextHourlyAt(int $minute, int $now): string
    {
        $candidate = (int) mktime((int) date('H', $now), $minute, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
        if ($candidate <= $now) {
            $candidate = (int) strtotime('+1 hour', $candidate);
        }

        return date('Y-m-d H:i:s', $candidate);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatRun(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'schedule_key' => (string) $row['schedule_key'],
            'trigger_type' => (string) $row['trigger_type'],
            'status'       => (string) $row['status'],
            'admin_id'     => $row['admin_id'] !== null ? (int) $row['admin_id'] : null,
            'started_at'   => (string) $row['started_at'],
            'finished_at'  => $row['finished_at'] !== null ? (string) $row['finished_at'] : null,
            'output'       => $row['output']      !== null ? (string) $row['output'] : null,
        ];
    }
}
