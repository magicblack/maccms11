<?php

declare(strict_types=1);

namespace app\common\service\system;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\System\MigrateJob;
use app\common\service\CacheClearService;
use think\App;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Queue;
use Throwable;

/**
 * 待执行的数据库迁移与后台执行入口。
 *
 * - 待执行数：`database/migrations/*.php` 中版本号不在 `migrations` 表的个数（只看核心迁移；插件迁移各记各的表，由插件
 *   安装/升级执行）。
 * - 执行：入队 `system.migrate`（`queue-db` 角色，同数据库备份/还原的长任务 worker），状态存 Valkey（无状态，任何节点都能读）。
 *   多节点时队列只交给一个 worker，执行前再取一把 Valkey 锁兜底（同一消息被重投、或两次入队几乎同时出队时只执行一次）。
 * - 不自动重试：迁移半途中断时库可能处在中间状态，重跑交给人工核对后重新触发（同 `RestoreJob` 的裁定）。
 */
final class MigrationStatusService
{
    public const QUEUE = 'system.migrate';

    public const LOCK_KEY = 'system:migrate:lock';

    public const STATE_KEY = 'system:migrate:state';

    /** 锁的上限略大于 `queue-db` worker 的 `--timeout=3300`，进程被杀时到期自动释放。 */
    public const LOCK_TTL_SECONDS = 3600;

    private const STATE_TTL_SECONDS = 7 * 86400;

    private const OUTPUT_MAX_LENGTH = 20000;

    private const RELEASE_LUA = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] then
            return redis.call('DEL', KEYS[1])
        end
        return 0
        LUA;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * @return array{pending: int, pending_versions: list<string>, run: array<string, mixed>|null}
     */
    public function status(): array
    {
        $pending = $this->pendingMigrations();

        return ['pending' => count($pending), 'pending_versions' => $pending, 'run' => $this->state()];
    }

    /**
     * @return array{pending: int, pending_versions: list<string>, run: array<string, mixed>|null}
     *
     * @throws ApiException migration_already_running
     */
    public function enqueue(): array
    {
        $state = $this->state();
        if ($state !== null && in_array($state['status'] ?? null, ['queued', 'running'], true) && !$this->isStale($state)) {
            throw new ApiException(ErrorCode::MigrationAlreadyRunning);
        }

        $this->saveState(['status' => 'queued', 'output' => '', 'queued_at' => date(DATE_ATOM), 'started_at' => null, 'finished_at' => null]);
        Queue::connection('db')->push(MigrateJob::class, [], self::QUEUE);

        return $this->status();
    }

    /**
     * 队列任务体。返回 false 表示没有执行（锁被占或状态不是 queued）。
     */
    public function execute(bool $firstAttempt): bool
    {
        $state = $this->state();
        if (!$firstAttempt) {
            // 不自动重试：上一次执行被中断（worker 被杀、超时），库的状态需要人工核对。
            $this->finish('failed', (string) ($state['output'] ?? '') . "\n执行被中断，未自动重跑；请核对数据库状态后重新触发。");

            return false;
        }

        $token = bin2hex(random_bytes(16));
        if (!$this->acquireLock($token)) {
            return false;
        }

        try {
            $this->saveState(['status' => 'running', 'started_at' => date(DATE_ATOM)] + ($state ?? ['output' => '', 'queued_at' => date(DATE_ATOM), 'finished_at' => null]));
            try {
                $output = (string) $this->app->console->call('migrate:run')->fetch();
            } catch (Throwable $e) {
                $this->finish('failed', $e->getMessage());

                return true;
            }
            $this->app->make(CacheClearService::class)->clearAll();
            $this->finish('done', $output);
        } finally {
            $this->releaseLock($token);
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public function pendingMigrations(): array
    {
        $files = glob($this->app->getRootPath() . 'database/migrations/*.php') ?: [];
        /** @var array<int, int|string> $done */
        $done   = Db::name('migrations')->column('version');
        $doneBy = array_flip(array_map('strval', $done));

        $pending = [];
        foreach ($files as $file) {
            $name    = basename($file, '.php');
            $version = strstr($name, '_', true);
            if ($version !== false && !isset($doneBy[$version])) {
                $pending[] = $name;
            }
        }
        sort($pending);

        return $pending;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function state(): ?array
    {
        /** @var mixed $state */
        $state = Cache::store('redis')->get(self::STATE_KEY);

        return is_array($state) ? $state : null;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function saveState(array $state): void
    {
        Cache::store('redis')->set(self::STATE_KEY, $state, self::STATE_TTL_SECONDS);
    }

    private function finish(string $status, string $output): void
    {
        $state = $this->state() ?? ['queued_at' => date(DATE_ATOM), 'started_at' => null];
        $this->saveState([
            'status'      => $status,
            'output'      => mb_substr(trim($output), 0, self::OUTPUT_MAX_LENGTH),
            'finished_at' => date(DATE_ATOM),
        ] + $state);
    }

    /**
     * 排队或执行超过锁的上限仍没有结束（worker 没起、进程被杀），不再拦新的触发。
     *
     * @param array<string, mixed> $state
     */
    private function isStale(array $state): bool
    {
        $since = strtotime((string) ($state['started_at'] ?? $state['queued_at'] ?? '')) ?: 0;

        return time() - $since > self::LOCK_TTL_SECONDS;
    }

    /** 同 `MeiliOperationLock`：走 RawRedis 入口，键带缓存前缀（与 `Cache::store('redis')` 写的键同一命名空间）。 */
    private function acquireLock(string $token): bool
    {
        $store = Cache::store('redis');
        $key   = $store->getCacheKey(self::LOCK_KEY);

        /** @var bool $acquired phpredis `set()` 传选项数组时按 `bool` 返回是否成功 */
        $acquired = RawRedis::run($store, function (\Redis $handler) use ($key, $token): bool {
            $handler->clearLastError();
            $result = $handler->set($key, $token, ['NX', 'EX' => self::LOCK_TTL_SECONDS]);
            if ($result === false && $handler->getLastError() !== null) {
                throw new RedisCommandException('数据库迁移锁申请失败');
            }

            return $result;
        });

        return $acquired;
    }

    private function releaseLock(string $token): void
    {
        $store = Cache::store('redis');
        $key   = $store->getCacheKey(self::LOCK_KEY);

        RawRedis::run($store, function (\Redis $handler) use ($key, $token): void {
            if ($handler->eval(self::RELEASE_LUA, [$key, $token], 1) === false) {
                throw new RedisCommandException('数据库迁移锁释放失败');
            }
        });
    }
}
