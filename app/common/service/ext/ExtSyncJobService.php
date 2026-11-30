<?php

declare(strict_types=1);

namespace app\common\service\ext;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\DeadlockRetry;
use app\common\util\FormatCharGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;

/**
 * 后台外部数据源同步任务 CRUD（阶段 8「采集与数据交换」计划任务包 8E，
 * 权限点 `ext.read`/`ext.create`/`ext.update`/`ext.delete`）。真正的抓取
 * 由 `app\common\job\Ext\SyncJob`（队列 `ext.sync`）执行，投递时机由
 * `php think collect:dispatch-due`（`app\common\command\CollectDispatchDue`）
 * 按 `status=1 AND next_run_at<=now()` 扫描投递——本类只做行的增删改查，
 * 不在这里发起任何队列调用。
 *
 * `retry`（连续失败次数）与 `last_run_at`（上次执行时间）是系统维护字段，
 * 不接受客户端写入（不在 `ALLOWED_TOP_LEVEL_KEYS` 内，出现即 422）；
 * `next_run_at` 同理由系统维护——创建时置为当前时间（立即到期，等下一次
 * `dispatch-due` 扫描即可投递），`SyncJob`/`CollectDispatchDue` 每次执行后
 * 按 `interval_sec` 往后推。
 */
final class ExtSyncJobService
{
    use ConcernsStrictIntegers;

    private const ALLOWED_TOP_LEVEL_KEYS = ['provider_code', 'type', 'status', 'param', 'interval_sec'];

    private const TYPE_MAX_LENGTH = 32;
    private const MIN_INTERVAL    = 60;
    private const MAX_INTERVAL    = 2592000; // 30 天

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name('ext_sync_job');
        $total = (clone $query)->count();

        $rows = $query->order('id', 'asc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        return $this->format($this->findOrFail($id));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        return $this->save(null, $data);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        return $this->save($id, $data);
    }

    public function delete(int $id): void
    {
        DeadlockRetry::run(function () use ($id): void {
            Db::transaction(function () use ($id): void {
                $row = Db::name('ext_sync_job')->where('id', $id)->lock(true)->find();
                if ($row === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                Db::name('ext_sync_job')->where('id', $id)->delete();
            });
        });
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function save(?int $id, array $data): array
    {
        $this->assertNoUnknownKeys($data);

        $jobId = DeadlockRetry::run(function () use ($id, $data): int {
            return Db::transaction(function () use ($id, $data): int {
                return $this->persist($id, $data);
            });
        });

        return $this->detail($jobId);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function persist(?int $id, array $data): int
    {
        $isNew = $id === null;
        $now   = date('Y-m-d H:i:s');

        if (!$isNew) {
            $existing = Db::name('ext_sync_job')->where('id', $id)->lock(true)->find();
            if ($existing === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        $attributes = [];

        if (array_key_exists('provider_code', $data)) {
            if (!is_string($data['provider_code']) || $data['provider_code'] === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $provider = Db::name('ext_provider')->where('code', $data['provider_code'])->find();
            if ($provider === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['provider_code'] = $data['provider_code'];
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('type', $data)) {
            $type = $data['type'];
            if (!is_string($type)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $type = trim($type);
            if ($type === '' || mb_strlen($type) > self::TYPE_MAX_LENGTH || FormatCharGuard::hasDisallowedChar($type)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['type'] = $type;
        } elseif ($isNew) {
            $attributes['type'] = 'feed_recent';
        }

        if (array_key_exists('status', $data)) {
            if (!$this->strictUint($data['status']) || (int) $data['status'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['status'] = (int) $data['status'];
        } elseif ($isNew) {
            $attributes['status'] = 1;
        }

        if (array_key_exists('param', $data)) {
            $attributes['param'] = json_encode($this->assertParam($data['param']), JSON_UNESCAPED_UNICODE);
        } elseif ($isNew) {
            $attributes['param'] = json_encode(new \stdClass(), JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('interval_sec', $data)) {
            if (!$this->strictUint($data['interval_sec']) || (int) $data['interval_sec'] < self::MIN_INTERVAL || (int) $data['interval_sec'] > self::MAX_INTERVAL) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['interval_sec'] = (int) $data['interval_sec'];
        } elseif ($isNew) {
            $attributes['interval_sec'] = 3600;
        }

        if ($isNew) {
            $attributes['retry']       = 0;
            $attributes['last_run_at'] = null;
            // 立即到期：下一次 `collect:dispatch-due` 扫描即可投递，站长
            // 新建任务后不需要空等一个完整 interval_sec 周期。
            $attributes['next_run_at'] = $now;
            $attributes['created_at']  = $now;
            $attributes['updated_at']  = $now;

            return (int) Db::name('ext_sync_job')->insertGetId($attributes);
        }

        $attributes['updated_at'] = $now;
        Db::name('ext_sync_job')->where('id', $id)->update($attributes);

        return (int) $id;
    }

    /**
     * `param` 白名单：目前只支持 `page`（下一次抓取从远端第几页开始，默认
     * 1）。`app\common\job\Ext\SyncJob` 每次只拉一页，不在任务内部递归翻页
     * （与 8B `collect.fetch`/`collect.ingest` 断点续采的完整状态机相比是
     * 刻意简化——`ext.sync` 定位是"定期拉取最新一页做索引"，不是把资源站
     * 整站分页采集，故未复用 `collect_run` 那套状态机）。
     *
     * @return array<string, mixed>
     */
    private function assertParam(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        foreach (array_keys($value) as $key) {
            if ($key !== 'page') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $page = 1;
        if (array_key_exists('page', $value)) {
            if (!$this->strictPosInt($value['page'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $page = (int) $value['page'];
        }

        return ['page' => $page];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertNoUnknownKeys(array $data): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::ALLOWED_TOP_LEVEL_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('ext_sync_job')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'provider_code' => (string) $row['provider_code'],
            'type'          => (string) $row['type'],
            'status'        => (int) $row['status'],
            'param'         => (array) json_decode((string) $row['param'], true),
            'interval_sec'  => (int) $row['interval_sec'],
            'retry'         => (int) $row['retry'],
            'last_run_at'   => $row['last_run_at'],
            'next_run_at'   => $row['next_run_at'],
            'created_at'    => $row['created_at'],
            'updated_at'    => $row['updated_at'],
        ];
    }
}
