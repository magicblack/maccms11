<?php

declare(strict_types=1);

namespace app\common\buffer;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\service\ConfigService;
use app\common\util\DeadlockRetry;
use Redis;
use think\cache\Driver;
use think\db\exception\DuplicateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

/**
 * 累加计数缓冲的公共刷写流程（2026-09-11 计划「异步批量写入」/「阶段 2D」2D1
 * 「组件」）：拿锁 → RENAME → HSCAN → 按 member 排序分块 → 每块一个事务
 * （业务表 upsert + `buffer_flush_log`）→ 提交后 HDEL → 标记已清理 → 释放锁。
 * `php think buffer:flush <name>` 与 `app\common\job\Buffer\FlushJob` 都只是
 * 调用本类。
 *
 * 崩溃恢复（精确一次）说明：同一批次里**只有最后一个已提交的 chunk**可能
 * 处于「已写库、Valkey 侧清理还没做完」的过渡态（chunk 严格按序处理，处理到
 * 第 N 个 chunk 时前面 N-1 个必然已经清理完毕）。
 *
 * 独立审核复核（新 P1-A，取代第一轮 P1-1 点 2 的 pending_cleanup+摘要方案）：
 * 第一轮的做法是把「这个 chunk 提交了哪些 member」写进一个带 TTL 的 Valkey
 * key，恢复时读这个 key 判断要不要重放 HDEL。问题在于 `$redis->get() ===
 * false` 这一个信号，完全无法区分「HDEL 已经做完、本类自己删掉了这个 key」
 * 和「HDEL 根本没做，只是这个 key 自然到期被 Valkey 回收了」——只要进程崩溃
 * 后超过 TTL（1 小时）没有人再调用一次同名 `flush()`，就会把第二种情况误判
 * 成第一种，直接跳过 HDEL，已经落库的 member 原样留在 flushing 哈希里，
 * 被下一轮当成全新增量重新计入，静默重复计数，且没有任何日志
 * （复现脚本 `scratchpad/recheck-2d1/ttl_repro.php`）。这不是并发问题，
 * 单进程、没有第二个 flusher 介入也一样会触发，比第一轮修的并发接管问题
 * 更根本。
 *
 * 修法：**真相只放在 MySQL 里，Valkey 不再存任何清理用的中间状态**。
 * `buffer_flush_log` 每行新增 `members`（这个 chunk 提交时的 member 列表，
 * JSON）与 `cleaned_at`（HDEL 完成后标记，NULL 表示"业务数据已提交但
 * Valkey 侧清理还没做完"）。每次 `flush()` 拿到锁之后，先跑
 * `recoverUncleaned()`：查出**这个 `name` 下所有** `cleaned_at IS NULL` 的行
 * （不局限于当前这一轮 `findLeftoverBatchId()` 找到的那一个 `batch_id`——
 * 见下面崩溃点 F 的说明），逐行按 `members` 精确 HDEL 一次、再标记
 * `cleaned_at`；之后哈希里剩下的 member 才按 `max(chunk_no)+1` 起继续正常
 * 切块。MySQL 行不会"自然过期"，只会被 `cleanupOldLog()` 主动删除（且只
 * 删已经 `cleaned_at` 不为空的行，见该方法说明），因此不存在"崩溃后放太久、
 * 状态自己失效"这种时间窗口。
 *
 * `recoverUncleaned()` 按 `name`（而不是某一个具体 `batch_id`）扫描是安全的：
 * `flush()` 一开始就用 `SET NX` 拿到了这个 `name` 的独占锁。独立审核第三轮
 * P3-2：锁被接管的瞬间，新持锁者可能提前替原进程完成某个 chunk 的 HDEL
 * 与标记 `cleaned_at`，这是安全的——该 chunk 的业务写入已经真正提交（否则
 * 不会有 `cleaned_at IS NULL` 的 log 行可查），新持锁者补做的 HDEL/标记
 * 只是把这次本该由原进程做完的收尾提前做掉；原进程如果之后还醒着、试图
 * 对同一个 chunk 走自己那一份 HDEL 与标记 `cleaned_at`，同样是安全的
 * no-op（崩溃点 C 的推演已经说明重复 HDEL/重复标记没有副作用），而原进程
 * 紧接着下一个 chunk 开始前的续期（`renewLock()`）会因为锁的 token 已经
 * 不再是自己的而失败，立即安全中止（见下面推演点 A）。所以任何这个 `name`
 * 下 `cleaned_at IS NULL` 的行，见到就可以放心补做 HDEL（no-op 也无妨）
 * + 标记，不会因为"另一个进程可能也在场"而产生重复计数或数据损坏。
 *
 * 逐个崩溃点推演（`processBatch()` 里"续期锁 → 事务提交 → HDEL →
 * 标记 cleaned_at"这四步之间）：
 *
 * A. 崩溃在续期成功之后、事务提交之前：`Db::transaction()`/`DeadlockRetry`
 *    自动回滚，本 chunk 的业务写入与 log 行都不存在。下一轮 `recoverUncleaned()`
 *    找不到这个 chunk 的行（根本没插进去），`nextChunkNo` 沿用上一个已提交
 *    chunk 的编号+1，等同于这个 chunk 从未被尝试过，HSCAN 会重新扫到这些
 *    member 并入下一次的切块——不多不少。
 * B. 崩溃在事务提交之后、HDEL 之前（`scratchpad/recheck-2d1/ttl_repro.php`
 *    的场景）：业务表与 log 行（`members` 已写、`cleaned_at` 仍为 NULL）都
 *    已经落库。下一轮 `recoverUncleaned()` 查到这一行 `cleaned_at IS NULL`，
 *    按 `members` 精确 HDEL（这是这些 member 第一次真正从哈希里被移除），
 *    再标记 `cleaned_at`。这些 member 从此不会再被 HSCAN 扫到，不会重复
 *    计入；已经落库的值也没有丢失。
 * C. 崩溃在 HDEL 之后、标记 `cleaned_at` 之前：这些 member 已经真正从哈希里
 *    移除，只是 log 行的 `cleaned_at` 还是 NULL。下一轮 `recoverUncleaned()`
 *    仍然会按 `members` 尝试 HDEL 一次——对已经不存在的哈希字段执行 HDEL
 *    是安全的 no-op（Redis 语义：`HDEL` 对不存在的 field 直接忽略，不报错、
 *    不影响其它 field），然后正常标记 `cleaned_at`。不会重复计数，也不会
 *    因为"重复 HDEL"产生任何副作用。
 * D. 崩溃在标记 `cleaned_at` 之后（整个 chunk 完全落定）：`cleaned_at` 已经
 *    非 NULL，`recoverUncleaned()` 的查询条件天然跳过这一行；`nextChunkNo`
 *    正常从这个 chunk_no+1 继续，等同于没有发生任何异常。
 * E.（第一轮已覆盖，逻辑不变）事务提交阶段撞上 `(batch_id, chunk_no)` 唯一键
 *    冲突（被另一个持有更新令牌的 flusher 抢先提交）：`Db::transaction()`
 *    自动回滚，`processBatch()` 捕获 `DuplicateException`，记 warning 后安全
 *    中止（`aborted=true`），不裸抛异常；不再需要清理 Valkey 侧的清单（新
 *    方案根本没有这份清单）。
 * F. 下一轮自动补齐：某个 chunk 恰好是这个批次里最后剩余的 member，HDEL 之后
 *    哈希自动变空、被 Redis 删除（Redis 对空哈希的语义），但崩溃发生在标记
 *    `cleaned_at` 之前——这个 `batch_id` 从此不会再被 `findLeftoverBatchId()`
 *    扫到（对应的 flushing 哈希已经不存在）。但 `recoverUncleaned()` 并不是
 *    只看 `findLeftoverBatchId()` 找到的那一个 `batch_id`，而是按 `name` 扫
 *    这个 name 下所有 `cleaned_at IS NULL` 的行——不管它属于哪个 `batch_id`、
 *    对应的 flushing 哈希还在不在，都会补做一次 HDEL（哈希已经不存在时是
 *    安全 no-op）再标记 `cleaned_at`。前面已经论证过（见类注释「持锁期间」
 *    一段）持锁期间不可能有第二个进程正在处理同一个 `name`，这里按 name
 *    扫描不会误伤任何"真正还在进行中"的批次。因此这种情况已经不再是残余
 *    风险，而是会在**下一次任意一次 `flush(name)` 调用时被自动补齐**——
 *    不需要等到这个 `name` 恰好又有新的增量数据。
 *
 * 并发接管的三层纵深防御（独立审核第一轮 P1-1 点 1/3，逻辑保留）：
 * 1. 锁带 token；每个 chunk 开始前用 Lua 脚本 compare-and-pexpire 续期，
 *    续期失败立即安全中止本轮：不开事务提交、不做 HDEL，中止点之后的数据
 *    留在 flushing 哈希里等下一轮处理。只要续期正确工作，两个 flusher 就
 *    不可能同时真正拥有这把锁。
 * 2. 见上面推演点 E：`(batch_id, chunk_no)` 唯一键冲突时优雅中止，不裸抛
 *    异常。
 */
final class BufferFlushService
{
    /** 刷写锁 TTL：默认批量参数下（chunk 500 / max_rows 50000）单轮刷写
     * 正常应在几秒内完成，30 秒留出充分余量；不做成可配置项——计划「配置」
     * 只列了 driver/interval/batch_size/backlog_multiplier/chunk/max_rows
     * 六项。独立审核第一轮 P1-1/P2-3：允许继续写死这个常量的前提是补上了
     * 逐 chunk 续期（见类顶部说明），锁不会再因为「一直不续期」而
     * 在一次仍在正常进行的刷写中途过期。 */
    private const LOCK_TTL_MS = 30000;

    /** 计划「异步批量写入」要求：刷写结束时清理 buffer_flush_log 里超过
     * 这么多天、且已经清理完毕（`cleaned_at` 不为空）的旧行。 */
    private const LOG_RETENTION_DAYS = 7;

    /** 每次清理最多删除这么多行，避免一次性删太多拖慢刷写。 */
    private const LOG_CLEANUP_BATCH = 5000;

    public function __construct(
        private readonly BufferRegistry $registry,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @param (callable(int): void)|null $afterCommitHook 仅供测试使用：每个 chunk
     *        的事务提交之后、HDEL 之前调用一次，参数是该 chunk 的全局 chunk_no。
     *        用于「注入崩溃」的场景——从这里抛出异常即可模拟进程在这个时间点
     *        退出（对应类顶部推演的崩溃点 B）。
     * @param (callable(int): void)|null $afterHdelHook 仅供测试使用：每个 chunk
     *        HDEL 完成之后、标记 `cleaned_at` 之前调用一次，参数同上。用于
     *        模拟崩溃点 C。
     *
     * @return array{locked: bool, batches: int, rows: int, aborted: bool}
     */
    public function flush(string $name, mixed $afterCommitHook = null, mixed $afterHdelHook = null): array
    {
        $this->registry->assertKnown($name);

        $fields    = $this->registry->fields($name);
        $flusher   = $this->registry->flusher($name);
        $cfg       = $this->configService->get('buffer');
        $chunkSize = (int) $cfg['chunk'];
        if ($chunkSize < 1) {
            $chunkSize = 1;
        }
        $maxRows = max(1, (int) $cfg['max_rows']);

        $store   = Cache::store('redis');
        $lockKey = $store->getCacheKey(BufferKeys::lock($name));
        $token   = bin2hex(random_bytes(16));

        $acquired = RawRedis::run($store, static function (Redis $redis) use ($lockKey, $token) {
            $redis->clearLastError();
            $result = $redis->set($lockKey, $token, ['nx', 'px' => self::LOCK_TTL_MS]);
            if ($result === false && $redis->getLastError() !== null) {
                throw new RedisCommandException('缓冲刷写锁获取失败：' . $redis->getLastError());
            }

            return $result;
        });
        if ($acquired !== true) {
            return ['locked' => false, 'batches' => 0, 'rows' => 0, 'aborted' => false];
        }

        try {
            return RawRedis::run($store, fn (Redis $redis): array => $this->flushRaw(
                $redis,
                $store,
                $lockKey,
                $token,
                $name,
                $fields,
                $flusher,
                $chunkSize,
                $maxRows,
                $afterCommitHook,
                $afterHdelHook,
            ));
        } finally {
            RawRedis::run($store, fn (Redis $redis) => $this->releaseLock($redis, $lockKey, $token));
        }
    }

    /**
     * @param array<int, string>        $fields
     * @param positive-int             $chunkSize
     * @param (callable(int): void)|null $afterCommitHook
     * @param (callable(int): void)|null $afterHdelHook
     *
     * @return array{locked: bool, batches: int, rows: int, aborted: bool}
     */
    private function flushRaw(
        Redis $redis,
        Driver $store,
        string $lockKey,
        string $token,
        string $name,
        array $fields,
        FlusherInterface $flusher,
        int $chunkSize,
        int $maxRows,
        mixed $afterCommitHook,
        mixed $afterHdelHook,
    ): array {
        // 计划步骤 6：刷写开始时把 pending 近似值归零，不参与正确性，只影响
        // 下次触发提前刷写的判断。
        $redis->clearLastError();
        $pending = $redis->getSet($store->getCacheKey(BufferKeys::pending($name)), '0');
        if ($pending === false && $redis->getLastError() !== null) {
            throw new RedisCommandException('缓冲 pending 归零失败：' . $redis->getLastError());
        }

        // 崩溃恢复：拿到这个 name 的独占锁之后立即做，不局限于接下来
        // findLeftoverBatchId() 会找到的那一个 batch_id——按 name 扫这个
        // name 下所有 cleaned_at IS NULL 的行，覆盖类顶部推演点 B/C/F。
        // 没有任何增量可刷、这里也是空查询的情况下同样安全、无操作。
        $this->recoverUncleaned($redis, $store, $name, $fields);

        $batchId = $this->findLeftoverBatchId($redis, $store, $name, $fields);

        if ($batchId === null) {
            $batchId = $this->renameToNewBatch($redis, $store, $name, $fields);
            if ($batchId === null) {
                // 没有任何增量可刷，正常收尾。
                $this->markFlushed($store, $name);
                $this->cleanupOldLog();

                return ['locked' => true, 'batches' => 0, 'rows' => 0, 'aborted' => false];
            }
        }

        $nextChunkNo = $this->nextChunkNo($batchId);

        $result = $this->processBatch(
            $flusher,
            $store,
            $redis,
            $lockKey,
            $token,
            $name,
            $fields,
            $batchId,
            $nextChunkNo,
            $chunkSize,
            $maxRows,
            $afterCommitHook,
            $afterHdelHook,
        );

        $this->markFlushed($store, $name);
        $this->cleanupOldLog();

        return [
            'locked'  => true,
            'batches' => $result['batches'],
            'rows'    => $result['rows'],
            'aborted' => $result['aborted'],
        ];
    }

    /**
     * @param array<int, string> $fields
     * @param positive-int       $chunkSize
     *
     * @return array{batches: int, rows: int, aborted: bool}
     */
    private function processBatch(
        FlusherInterface $flusher,
        Driver $store,
        Redis $redis,
        string $lockKey,
        string $token,
        string $name,
        array $fields,
        string $batchId,
        int $startChunkNo,
        int $chunkSize,
        int $maxRowsBudget,
        mixed $afterCommitHook,
        mixed $afterHdelHook,
    ): array {
        /** @var array<string, array<string, string>> $fieldMaps field => [member => 原始字符串增量] */
        $fieldMaps = [];
        foreach ($fields as $field) {
            $key               = $store->getCacheKey(BufferKeys::counterFlushing($name, $field, $batchId));
            $fieldMaps[$field] = $this->hscanAll($redis, $key);
        }

        /** @var array<string, true> $memberSet */
        $memberSet = [];
        foreach ($fieldMaps as $map) {
            foreach (array_keys($map) as $member) {
                $memberSet[$member] = true;
            }
        }

        $members = array_keys($memberSet);
        sort($members, SORT_STRING);
        $total = count($members);

        $processed = 0;
        $batches   = 0;
        $chunkNo   = $startChunkNo;
        $cursor    = 0;
        $aborted   = false;

        // 独立审核第一轮 P2-1：max_rows 必须是严格上限——按「剩余预算」截断
        // 最后一块，而不是「整块处理完再判断超没超」，chunk 与 log 行仍然
        // 一一对应，只是这一块可能比配置的 chunk 更小。
        while ($cursor < $total) {
            $remainingBudget = $maxRowsBudget - $processed;
            if ($remainingBudget <= 0) {
                break;
            }

            $take = min($chunkSize, $remainingBudget, $total - $cursor);
            /** @var array<int, string> $chunkMembers */
            $chunkMembers = array_slice($members, $cursor, $take);

            // 独立审核第一轮 P1-1 点 1：每个 chunk 开始前续期，续期失败说明
            // 锁已经不再属于自己，立即安全中止——不提交、不 HDEL（崩溃点 A）。
            if (!$this->renewLock($redis, $lockKey, $token)) {
                Log::record(sprintf(
                    'buffer flush 续期失败（锁已不属于自己），安全中止本轮：name=%s batch_id=%s chunk_no=%d',
                    $name,
                    $batchId,
                    $chunkNo,
                ), 'warning');
                $aborted = true;

                break;
            }

            /** @var array<string, array<string, int>> $rows */
            $rows = [];
            foreach ($chunkMembers as $member) {
                $row = [];
                foreach ($fields as $field) {
                    if (array_key_exists($member, $fieldMaps[$field])) {
                        $row[$field] = (int) $fieldMaps[$field][$member];
                    }
                }
                $rows[$member] = $row;
            }

            $membersJson = (string) json_encode($chunkMembers, JSON_THROW_ON_ERROR);

            try {
                DeadlockRetry::run(function () use ($flusher, $rows, $batchId, $chunkNo, $name, $membersJson): void {
                    Db::transaction(function () use ($flusher, $rows, $batchId, $chunkNo, $name, $membersJson): void {
                        $flusher->upsertChunk($rows);

                        Db::name('buffer_flush_log')->insert([
                            'batch_id'   => $batchId,
                            'chunk_no'   => $chunkNo,
                            'name'       => $name,
                            'rows'       => count($rows),
                            'members'    => $membersJson,
                            'cleaned_at' => null,
                            'created_at' => date('Y-m-d H:i:s'),
                        ]);
                    });
                });
            } catch (DuplicateException $e) {
                // 独立审核第一轮 P1-1 点 3（崩溃点 E）：(batch_id, chunk_no) 唯一键
                // 冲突——判定为被并发接管（另一个持有更新令牌的 flusher 已经提交
                // 了同一个 chunk_no），优雅中止，不裸抛异常。事务已被
                // Db::transaction() 自动回滚（upsertChunk 的写入不生效）。
                Log::record(sprintf(
                    'buffer flush (batch_id=%s, chunk_no=%d) 唯一键冲突，判定为被并发接管，安全中止：%s',
                    $batchId,
                    $chunkNo,
                    $e->getMessage(),
                ), 'warning');
                $aborted = true;

                break;
            }

            if (is_callable($afterCommitHook)) {
                $afterCommitHook($chunkNo);
            }

            $this->deleteMembers($redis, $store, $name, $batchId, $fields, $fieldMaps, $chunkMembers);

            if (is_callable($afterHdelHook)) {
                $afterHdelHook($chunkNo);
            }

            Db::name('buffer_flush_log')
                ->where(['batch_id' => $batchId, 'chunk_no' => $chunkNo])
                ->update(['cleaned_at' => date('Y-m-d H:i:s')]);

            $processed += count($chunkMembers);
            $cursor    += count($chunkMembers);
            $batches++;
            $chunkNo++;
        }

        if ($cursor >= $total && !$aborted) {
            foreach ($fields as $field) {
                if ($redis->del($store->getCacheKey(BufferKeys::counterFlushing($name, $field, $batchId))) === false) {
                    throw new RedisCommandException('缓冲刷写批次删除失败');
                }
            }
        }

        return ['batches' => $batches, 'rows' => $processed, 'aborted' => $aborted];
    }

    /**
     * @param array<int, string>                   $fields
     * @param array<string, array<string, string>> $fieldMaps
     * @param array<int, string>                    $members
     */
    private function deleteMembers(Redis $redis, Driver $store, string $name, string $batchId, array $fields, array $fieldMaps, array $members): void
    {
        foreach ($fields as $field) {
            $membersInField = array_values(array_intersect($members, array_keys($fieldMaps[$field])));
            if ($membersInField !== []) {
                $this->deleteHashMembers($redis, $store->getCacheKey(BufferKeys::counterFlushing($name, $field, $batchId)), $membersInField);
            }
        }
    }

    /**
     * @param array<int, string> $members
     */
    private function deleteHashMembers(Redis $redis, string $key, array $members): void
    {
        if ($redis->hDel($key, ...$members) === false) {
            throw new RedisCommandException('缓冲刷写成员删除失败：key=' . $key);
        }
    }

    /**
     * 崩溃恢复：查出**这个 `name` 下所有**「业务数据已提交、但 Valkey 侧清理
     * 还没做完」（`cleaned_at IS NULL`）的行——不局限于某一个具体
     * `batch_id`，逐行按各自的 `batch_id`/`members` 精确重放 HDEL，再标记
     * `cleaned_at`。真相完全来自 MySQL（不会"过期"），对应类顶部推演的
     * 崩溃点 B（真正需要补做 HDEL）、崩溃点 C（HDEL 已经做过、重放是安全的
     * no-op）与崩溃点 F（对应的 flushing 哈希可能已经因为 HDEL 掉最后一批
     * member 被 Redis 自动删除，此时 HDEL 同样是安全 no-op，只是把
     * `cleaned_at` 补上）。
     *
     * 按 `name` 而不是按 `findLeftoverBatchId()` 当次找到的那一个 `batch_id`
     * 扫描为什么安全（含锁被接管瞬间的情况）：见类顶部推演点 F 上方那一段
     * 说明。
     *
     * @param array<int, string> $fields
     */
    private function recoverUncleaned(Redis $redis, Driver $store, string $name, array $fields): void
    {
        /** @var array<int, array{batch_id: string, chunk_no: int, members: mixed}> $rows */
        $rows = Db::name('buffer_flush_log')
            ->where('name', $name)
            ->whereNull('cleaned_at')
            ->field(['batch_id', 'chunk_no', 'members'])
            ->select()
            ->toArray();

        foreach ($rows as $row) {
            $batchId = (string) $row['batch_id'];

            /** @var mixed $decoded */
            $decoded    = is_string($row['members']) ? json_decode($row['members'], true) : $row['members'];
            $memberList = is_array($decoded) ? array_map('strval', $decoded) : [];

            if ($memberList !== []) {
                foreach ($fields as $field) {
                    $this->deleteHashMembers($redis, $store->getCacheKey(BufferKeys::counterFlushing($name, $field, $batchId)), $memberList);
                }
            }

            Db::name('buffer_flush_log')
                ->where(['batch_id' => $batchId, 'chunk_no' => (int) $row['chunk_no']])
                ->update(['cleaned_at' => date('Y-m-d H:i:s')]);
        }
    }

    /**
     * 附带修复的一个既有小 bug：think-orm 的 `Db::max()` 在没有任何匹配行时
     * 不会返回 `null`，而是返回聚合函数的占位默认值 `0`（`PDOConnection::
     * aggregate()` 内部 `$this->value($query, $field, 0, false)` 硬编码的
     * 缺省值，`force` 参数只影响要不要转 float，不影响这个缺省值本身）——
     * 直接判断 `$max === null` 永远不成立，导致「全新批次」也会被当成
     * 「已经有 chunk_no=0 提交过」。改为先 `count()` 判断这个 batch 是否真的
     * 有任何一行，有才去问真正的 `max(chunk_no)`，没有则从 0 起。
     */
    private function nextChunkNo(string $batchId): int
    {
        $exists = Db::name('buffer_flush_log')->where('batch_id', $batchId)->count();
        if ($exists === 0) {
            return 0;
        }

        return (int) Db::name('buffer_flush_log')->where('batch_id', $batchId)->max('chunk_no') + 1;
    }

    /**
     * @param array<int, string> $fields
     *
     * @return string|null 新批次号；本轮没有任何增量数据可刷时返回 null
     */
    private function renameToNewBatch(Redis $redis, Driver $store, string $name, array $fields): ?string
    {
        $batchId = $this->newBatchId();
        $renamed = false;

        foreach ($fields as $field) {
            $src = $store->getCacheKey(BufferKeys::counter($name, $field));
            $dst = $store->getCacheKey(BufferKeys::counterFlushing($name, $field, $batchId));

            $redis->clearLastError();
            $exists = $redis->exists($src);
            if ($exists === false && $redis->getLastError() !== null) {
                throw new RedisCommandException('缓冲计数键存在性查询失败：' . $redis->getLastError());
            }
            if ((int) $exists > 0) {
                if ($redis->rename($src, $dst) === false) {
                    throw new RedisCommandException('缓冲刷写批次重命名失败');
                }
                $renamed = true;
            }
        }

        return $renamed ? $batchId : null;
    }

    /**
     * @param array<int, string> $fields
     */
    private function findLeftoverBatchId(Redis $redis, Driver $store, string $name, array $fields): ?string
    {
        // SCAN_RETRY：避免 phpredis 在某次内部游标扫描恰好没有命中任何 key 时
        // 把这一轮直接判定成「结束」（返回 false）——那样会在哈希还有数据、
        // 只是这一批游标没扫到的情况下过早跳出循环。
        if ($redis->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY) === false) {
            throw new RedisCommandException('缓冲扫描选项设置失败');
        }

        foreach ($fields as $field) {
            $pattern = $store->getCacheKey(BufferKeys::counterFlushingPattern($name, $field));
            $cursor  = null;

            do {
                $redis->clearLastError();
                /** @var array<int, string>|false $keys */
                $keys = $redis->scan($cursor, $pattern, 100);
                if ($keys === false && $redis->getLastError() !== null) {
                    throw new RedisCommandException('缓冲遗留批次扫描失败：' . $redis->getLastError());
                }
                if (is_array($keys)) {
                    foreach ($keys as $key) {
                        if (preg_match('/:flushing:([^:]+)$/', $key, $matches) === 1) {
                            return $matches[1];
                        }
                    }
                }
            } while ($cursor);
        }

        return null;
    }

    /**
     * @return array<string, string> member => 原始字符串值
     */
    private function hscanAll(Redis $redis, string $key): array
    {
        /** @var array<string, string> $result */
        $result = [];
        $cursor = null;

        do {
            $redis->clearLastError();
            /** @var array<string, string>|false $chunk */
            $chunk = $redis->hscan($key, $cursor, null, 1000);
            if ($chunk === false && $redis->getLastError() !== null) {
                throw new RedisCommandException('缓冲刷写哈希扫描失败：key=' . $key . '，' . $redis->getLastError());
            }
            if (is_array($chunk)) {
                foreach ($chunk as $member => $value) {
                    $result[(string) $member] = (string) $value;
                }
            }
        } while ($cursor);

        return $result;
    }

    private function markFlushed(Driver $store, string $name): void
    {
        if ($store->set(BufferKeys::lastFlush($name), time()) === false) {
            throw new RedisCommandException('缓冲最近刷写时间写入失败');
        }
    }

    /**
     * 独立审核第一轮 P2-2：计划要求刷写结束时清理旧台账行，每次最多
     * `LOG_CLEANUP_BATCH` 行，避免一次性删太多拖慢刷写；与具体某个 `name`
     * 无关，每次成功拿到锁的 `flush()` 都顺带跑一次——多个 name 并发各自
     * 触发只是重复扫同一批过期行，`DELETE ... LIMIT` 本身可重入，没有正确
     * 性问题。
     *
     * 独立审核复核（新 P1-A）：只删除 `cleaned_at IS NOT NULL`（清理已经做
     * 完）且早于 `LOG_RETENTION_DAYS` 天的行。`cleaned_at IS NULL` 的行说明
     * 对应的 Valkey 侧清理还没做完——正常情况下这类行会在下一次任意一次
     * `flush(name)` 调用时被 `recoverUncleaned()` 按 `name` 扫描自动补齐
     * （含类顶部推演点 F 那种"flushing 哈希已经因为 HDEL 掉最后一批 member
     * 被 Redis 自动删除"的情况——`recoverUncleaned()` 不依赖这个哈希还存
     * 不存在），理论上不应该在这里存活超过 `LOG_RETENTION_DAYS` 天。真的
     * 出现这种超龄未清理的行，只可能是这个 `name` 从此再也没有人调用过
     * `flush()`（没有增量数据、没有 scheduler/触发），或者出现了本类没有
     * 预见到的其它 bug——只记 error 日志，把这个信号交给人工介入排查，
     * 不主动删除：删掉会让"这个 name 是不是卡住了"这件事彻底失去线索。
     */
    private function cleanupOldLog(): void
    {
        $cutoff = date('Y-m-d H:i:s', time() - self::LOG_RETENTION_DAYS * 86400);

        Db::name('buffer_flush_log')
            ->whereNotNull('cleaned_at')
            ->where('cleaned_at', '<', $cutoff)
            ->limit(self::LOG_CLEANUP_BATCH)
            ->delete();

        $stuck = Db::name('buffer_flush_log')
            ->whereNull('cleaned_at')
            ->where('created_at', '<', $cutoff)
            ->count();

        if ($stuck > 0) {
            Log::record(sprintf(
                'buffer_flush_log 存在 %d 行超过 %d 天仍未标记 cleaned_at（Valkey 侧清理未完成或该批次的 flushing 哈希已消失），需要人工介入排查',
                $stuck,
                self::LOG_RETENTION_DAYS,
            ), 'error');
        }
    }

    private function renewLock(Redis $redis, string $lockKey, string $token): bool
    {
        $script = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('pexpire', KEYS[1], ARGV[2]) else return 0 end";
        $result = $redis->eval($script, [$lockKey, $token, (string) self::LOCK_TTL_MS], 1);
        if ($result === false) {
            throw new RedisCommandException('缓冲刷写锁续期命令失败');
        }

        return (int) $result === 1;
    }

    private function releaseLock(Redis $redis, string $lockKey, string $token): void
    {
        $script = "if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) else return 0 end";
        if ($redis->eval($script, [$lockKey, $token], 1) === false) {
            throw new RedisCommandException('缓冲刷写锁释放命令失败');
        }
    }

    private function newBatchId(): string
    {
        return sprintf('%d-%s', (int) (microtime(true) * 1000), bin2hex(random_bytes(6)));
    }
}
