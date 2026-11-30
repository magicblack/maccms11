<?php

declare(strict_types=1);

namespace app\common\service\openapi;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\DeadlockRetry;
use app\common\util\FormatCharGuard;
use app\common\util\RandomSource;
use app\common\util\SecretMask;
use app\common\validate\ConcernsStrictIntegers;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 第三方应用凭据 CRUD（阶段 15「API 平台」计划任务包 15A，权限点
 * `open_app.read`/`open_app.update`/`open_app.delete`，见
 * `docs/contracts/open-api.md`）。
 *
 * **取舍 2（secret 存储与回显）**：`app_secret` 明文落库，`create()`/
 * `resetSecret()` 各自唯一一次返回真实值，此后 `format()` 一律经
 * `SecretMask::hide()` 掩码——完整理由见迁移文件
 * `20260920000101_create_open_app_table.php` 类注释与
 * `docs/contracts/open-api.md`。
 *
 * **取舍 6（scope 默认最小）**：`create()` 未显式提供 `scope` 时写入
 * `OpenAppScope::DEFAULT_SCOPES`（仅 `content:read`），显式提供的集合必须
 * 逐项落在 `OpenAppScope::ALL` 白名单内（`assertScopes()`），不接受任何
 * 未登记的取值——这条白名单过滤是"防御性单行"：删掉它，`scope` 字段就
 * 退化成自由字符串数组，往里塞任意值都会被当成合法 scope 落库，15B/15D
 * 之后按 scope 做的权限判断就形同虚设。
 *
 * **取舍 7（禁用立即生效）**：`create()`/`update()`/`updateStatus()`/
 * `resetSecret()`/`delete()` 任何会影响鉴权判断结果的写操作，落库事务
 * 提交后都必须调 `OpenAppCredentialCache::forget()` 精确失效该应用 id
 * 的缓存条目，不依赖 TTL 自然过期。
 */
final class OpenAppService
{
    use ConcernsStrictIntegers;

    /** `open_app.status`。 */
    public const STATUS_DISABLED = 0;
    public const STATUS_ENABLED  = 1;

    private const ALLOWED_STATUS_VALUES = [self::STATUS_DISABLED, self::STATUS_ENABLED];

    private const ALLOWED_CREATE_KEYS = ['name', 'scope', 'daily_quota', 'remark'];
    private const ALLOWED_UPDATE_KEYS = ['name', 'scope', 'daily_quota', 'remark'];
    private const ALLOWED_LIST_KEYS   = ['page', 'per_page', 'status'];
    private const ALLOWED_STATUS_KEYS = ['status'];

    private const NAME_MAX_LENGTH   = 80;
    private const REMARK_MAX_LENGTH = 255;

    /** app_key 唯一索引冲突时的重试上限（128 位随机空间，实际不可能触发）。 */
    private const APP_KEY_RETRY_LIMIT = 5;

    public function __construct(
        private readonly OpenAppCredentialCache $cache,
        private readonly CounterBuffer $counterBuffer,
        private readonly RandomSource $randomSource,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(array $query, int $page, int $perPage): array
    {
        $this->assertNoUnknownKeys($query, self::ALLOWED_LIST_KEYS);

        $builder = Db::name('open_app');

        if (array_key_exists('status', $query) && $query['status'] !== '' && $query['status'] !== null) {
            $builder = $builder->where('status', $this->assertStatus($query['status']));
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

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
     * 创建应用：生成 `app_key`/`app_secret`，`app_secret` 明文只在本次
     * 响应里出现一次（取舍 2）。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_CREATE_KEYS);

        if (!array_key_exists('name', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $name = $this->assertGuardedString($data['name'], self::NAME_MAX_LENGTH, true);

        $scope = array_key_exists('scope', $data)
            ? $this->assertScopes($data['scope'])
            : OpenAppScope::DEFAULT_SCOPES;

        $dailyQuota = array_key_exists('daily_quota', $data) ? $this->assertQuota($data['daily_quota']) : 10000;
        $remark     = array_key_exists('remark', $data) ? $this->assertGuardedString($data['remark'], self::REMARK_MAX_LENGTH) : '';

        $secret = $this->generateSecret();
        $now    = date('Y-m-d H:i:s');

        $id = null;
        for ($attempt = 0; $attempt < self::APP_KEY_RETRY_LIMIT; $attempt++) {
            $appKey = $this->generateAppKey();

            try {
                $id = (int) Db::name('open_app')->insertGetId([
                    'name'           => $name,
                    'app_key'        => $appKey,
                    'app_secret'     => $secret,
                    'status'         => self::STATUS_ENABLED,
                    'scope'          => json_encode($scope, JSON_UNESCAPED_UNICODE),
                    'daily_quota'    => $dailyQuota,
                    'remark'         => $remark,
                    'last_called_at' => null,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]);

                break;
            } catch (DuplicateException) {
                // app_key 冲突（128 位随机空间，理论概率极低）：换一个重新
                // 生成再插入，不复用同一个失败的 app_key。
                continue;
            }
        }

        if ($id === null) {
            throw new ApiException(ErrorCode::InternalError);
        }

        $row                     = $this->findOrFail($id);
        $formatted               = $this->format($row);
        $formatted['app_secret'] = $secret;

        return $formatted;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_UPDATE_KEYS);

        DeadlockRetry::run(function () use ($id, $data): void {
            Db::transaction(function () use ($id, $data): void {
                $existing = Db::name('open_app')->where('id', $id)->lock(true)->find();
                if ($existing === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                $attributes = [];

                if (array_key_exists('name', $data)) {
                    $attributes['name'] = $this->assertGuardedString($data['name'], self::NAME_MAX_LENGTH, true);
                }

                if (array_key_exists('scope', $data)) {
                    $attributes['scope'] = json_encode($this->assertScopes($data['scope']), JSON_UNESCAPED_UNICODE);
                }

                if (array_key_exists('daily_quota', $data)) {
                    $attributes['daily_quota'] = $this->assertQuota($data['daily_quota']);
                }

                if (array_key_exists('remark', $data)) {
                    $attributes['remark'] = $this->assertGuardedString($data['remark'], self::REMARK_MAX_LENGTH);
                }

                if ($attributes === []) {
                    return;
                }

                $attributes['updated_at'] = date('Y-m-d H:i:s');

                Db::name('open_app')->where('id', $id)->update($attributes);
            });
        });

        // 取舍 7：scope/status 都可能影响鉴权结果，写操作提交后立即精确失效。
        $this->cache->forget($id);

        return $this->detail($id);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function updateStatus(int $id, array $data): array
    {
        $this->assertNoUnknownKeys($data, self::ALLOWED_STATUS_KEYS);

        if (!array_key_exists('status', $data)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $status = $this->assertStatus($data['status']);

        DeadlockRetry::run(function () use ($id, $status): void {
            Db::transaction(function () use ($id, $status): void {
                $existing = Db::name('open_app')->where('id', $id)->lock(true)->find();
                if ($existing === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                Db::name('open_app')->where('id', $id)->update([
                    'status'     => $status,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            });
        });

        // 取舍 7 的核心验收点：状态变更后必须精确失效，不等 TTL。
        $this->cache->forget($id);

        return $this->detail($id);
    }

    /**
     * 重置密钥：生成新的 `app_secret`（`app_key` 保持不变），旧值立即失效
     * ——覆盖写入，不保留旧值任何形式的副本。新值明文只在本次响应里出现
     * 一次（取舍 2）。
     *
     * @return array<string, mixed>
     */
    public function resetSecret(int $id): array
    {
        $secret = $this->generateSecret();

        DeadlockRetry::run(function () use ($id, $secret): void {
            Db::transaction(function () use ($id, $secret): void {
                $existing = Db::name('open_app')->where('id', $id)->lock(true)->find();
                if ($existing === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                Db::name('open_app')->where('id', $id)->update([
                    'app_secret' => $secret,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            });
        });

        // 取舍 7：secret 同样是鉴权判断的一部分，重置后旧值必须立即不可用。
        $this->cache->forget($id);

        $formatted               = $this->detail($id);
        $formatted['app_secret'] = $secret;

        return $formatted;
    }

    public function delete(int $id): void
    {
        DeadlockRetry::run(function () use ($id): void {
            Db::transaction(function () use ($id): void {
                $row = Db::name('open_app')->where('id', $id)->lock(true)->find();
                if ($row === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                Db::name('open_app')->where('id', $id)->delete();
            });
        });

        $this->cache->forget($id);
    }

    /**
     * 鉴权判断用的凭据视图（15B 消费点）：id 精确缓存 + 精确失效（取舍 7）。
     * 只暴露鉴权需要的字段，`app_secret` 恒不出现在这个视图里——签名校验
     * 需要真实 secret 的地方（15B）另行按 id 直查 `open_app`，不经这层
     * 缓存，避免明文 secret 长期驻留 Valkey。
     *
     * @return array{id: int, status: int, scope: array<int, string>, daily_quota: int}
     */
    public function getEffective(int $id): array
    {
        $cached = $this->cache->get($id);
        if ($cached !== null) {
            /** @var array{id: int, status: int, scope: array<int, string>, daily_quota: int} $cached */
            return $cached;
        }

        $row = $this->findOrFail($id);

        $effective = [
            'id'          => (int) $row['id'],
            'status'      => (int) $row['status'],
            'scope'       => (array) json_decode((string) $row['scope'], true),
            'daily_quota' => (int) $row['daily_quota'],
        ];

        $this->cache->put($id, $effective);

        return $effective;
    }

    /**
     * 调用流水写入端（15B/15D 消费点，本包只交付写入路径本身）：只把增量
     * 记进 `CounterBuffer`（缓冲名 `open_app_log`，见 `config/buffer.php`），
     * 真正落库由 `php think buffer:flush open_app_log` 完成
     * （`OpenAppLogFlusher`），不在请求内 INSERT。
     */
    public function logCall(int $appId, string $appKey, string $method, string $path, int $statusCode, string $ip): void
    {
        $member = sprintf(
            '%d|%s|%s|%d|%s|%s',
            $appId,
            $appKey,
            $method,
            $statusCode,
            $ip,
            base64_encode($path),
        );

        $this->counterBuffer->incr('open_app_log', $member, 'count', 1);
    }

    /**
     * `app_key`（64 位十六进制）经注入的 RandomSource 生成，见该类文档——
     * 返工新增：原先直接静态调用 random_bytes()，CSPRNG 降级为弱 PRNG 时
     * 全量套件无感知，现改走可测的接口。
     */
    private function generateAppKey(): string
    {
        return bin2hex($this->randomSource->bytes(16));
    }

    private function generateSecret(): string
    {
        return bin2hex($this->randomSource->bytes(32));
    }

    /**
     * @return array<int, string>
     */
    private function assertScopes(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $scopes = [];
        foreach ($value as $scope) {
            if (!is_string($scope) || !OpenAppScope::isKnown($scope)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $scopes[] = $scope;
        }

        return array_values(array_unique($scopes));
    }

    private function assertQuota(mixed $value): int
    {
        if (!$this->strictUint($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return (int) $value;
    }

    private function assertStatus(mixed $value): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $status = (int) $value;
        if (!in_array($status, self::ALLOWED_STATUS_VALUES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $status;
    }

    private function assertGuardedString(mixed $value, int $maxLength, bool $required = false): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($required && $value === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (mb_strlen($value) > $maxLength || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string>   $allowedKeys
     */
    private function assertNoUnknownKeys(array $data, array $allowedKeys): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('open_app')->where('id', $id)->find();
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
            'id'      => (int) $row['id'],
            'name'    => (string) $row['name'],
            'app_key' => (string) $row['app_key'],
            // 取舍 2：读取接口一律掩码，明文只在 create()/resetSecret() 的
            // 一次性响应里出现。
            'app_secret'     => SecretMask::hide((string) $row['app_secret']),
            'status'         => (int) $row['status'],
            'scope'          => (array) json_decode((string) $row['scope'], true),
            'daily_quota'    => (int) $row['daily_quota'],
            'remark'         => (string) $row['remark'],
            'last_called_at' => $row['last_called_at'],
            'created_at'     => $row['created_at'],
            'updated_at'     => $row['updated_at'],
        ];
    }
}
