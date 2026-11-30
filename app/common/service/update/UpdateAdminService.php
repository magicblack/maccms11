<?php

declare(strict_types=1);

namespace app\common\service\update;

use app\common\service\AppVersionService;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use Closure;
use DateTimeImmutable;
use think\facade\Cache;
use Throwable;

/**
 * 后台更新能力：发现、状态、暂存意图、安装任务、取消与策略。
 *
 * - 所有出站只经 #1731 的 `OfficialManifestFetcher`（https + 已验签 official_hosts + SSRF/大小/超时）；
 *   验签失败不重试、不暂存、不产生任务。
 * - 状态/任务/审计全部落共享存储；本类不写节点本地磁盘。
 * - 首版 `/stage` 只做「重新验签 + 记录暂存意图」，制品下载/落盘由 #1732 宿主执行器在安装前完成
 *   （Web 容器不写宿主版本目录；计划与 openapi 已注明差异）。
 */
final class UpdateAdminService
{
    public const MANUAL_ADMIN_LIMIT = 3;
    public const MANUAL_SITE_LIMIT  = 20;
    public const MANUAL_WINDOW      = 600;
    public const SECURITY_TTL       = 900;
    public const STABLE_TTL         = 21600;
    public const NEGATIVE_TTL       = 600;
    public const ENVELOPE_TTL       = 604800;

    private readonly ConfigService $config;

    /** @var Closure(string): mixed */
    private readonly Closure $cacheGet;

    /** @var Closure(string, mixed, int): void */
    private readonly Closure $cachePut;

    public function __construct(
        private readonly UpdateStateService $state = new UpdateStateService(),
        private readonly UpdateTaskService $tasks = new UpdateTaskService(),
        ?ConfigService $config = null,
        private readonly AppVersionService $version = new AppVersionService(),
        private readonly ?OfficialManifestFetcher $fetcher = null,
        private readonly ?TrustRootLoader $trustRootLoader = null,
        ?Closure $cacheGet = null,
        ?Closure $cachePut = null,
        private readonly ?Closure $clock = null,
    ) {
        $this->config   = $config   ?? app(ConfigService::class);
        $this->cacheGet = $cacheGet ?? static fn (string $key): mixed => Cache::store('redis')->get($key);
        $this->cachePut = $cachePut ?? static function (string $key, mixed $value, int $ttl): void {
            Cache::store('redis')->set($key, $value, $ttl);
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $channel = $this->channel();
        $row     = $this->state->get($channel);

        return $this->present($channel, $row);
    }

    /**
     * 拉取并验签官方清单。
     *
     * `$force` 只对**自动**检查有意义：为 true 时跳过「缓存新鲜度」判定（ 的唤醒触发器用它把
     * 下一次检查提前），其余门禁——`official_hosts`、https、SSRF/大小/超时、时效与重放、信任根、兼容性、
     * `auto_install_security` 判定、站点级安装互斥——一律不变。手动检查（`$manual`）本来就忽略缓存。
     *
     * @return array<string, mixed>
     */
    public function check(bool $manual, int $adminId, bool $force = false): array
    {
        $channel = $this->channel();
        $now     = $this->now();
        $row     = $this->state->get($channel);
        if ($manual && !$this->consumeManualQuota($adminId)) {
            throw new UpdateVerificationException(UpdateErrorCode::RATE_LIMITED);
        }
        if (!$manual && !$force && $this->hasFreshCheck($row, $channel, $now)) {
            return $this->present($channel, $row);
        }

        $url = trim((string) (($this->config->get('update')['check_url']) ?? ''));
        if ($url === '') {
            return $this->fail($channel, UpdateErrorCode::TRUST_UNAVAILABLE, $now);
        }

        try {
            $trustRoot = ($this->trustRootLoader ?? new TrustRootLoader())->load($now, $this->state->trustIssuedAt($channel));
            $this->state->recordTrust($trustRoot);
            $envelope = ($this->fetcher ?? new OfficialManifestFetcher())->fetch($url, $trustRoot);
            $manifest = (new UpdateManifestVerifier($trustRoot))->verify(
                $envelope,
                $channel,
                new SiteState($this->version->version(), (int) $row['highest_sequence'], $this->schemaVersion(), PHP_VERSION, 'mysql', $this->runtime()),
                $now,
            );
        } catch (UpdateVerificationException $exception) {
            return $this->fail($channel, $exception->errorCode, $now);
        } catch (BlockedUrlException) {
            return $this->fail($channel, UpdateErrorCode::BLOCKED, $now);
        } catch (ResponseTooLargeException) {
            return $this->fail($channel, UpdateErrorCode::MANIFEST_TOO_LARGE, $now);
        } catch (NetworkException) {
            return $this->fail($channel, UpdateErrorCode::UNREACHABLE, $now);
        } catch (Throwable) {
            return $this->fail($channel, UpdateErrorCode::UNREACHABLE, $now);
        }

        $this->state->recordManifest($manifest, $now);
        $this->state->save($channel, [
            'state'      => $manifest->isUpdate ? 'available' : 'up_to_date',
            'last_error' => null,
        ]);
        ($this->cachePut)($this->envelopeKey($channel), ['envelope' => $envelope, 'manifest' => $manifest], self::ENVELOPE_TTL);
        ($this->cachePut)($this->negativeKey($channel), false, self::NEGATIVE_TTL);

        // 无人值守：已开启站点安装授权，且清单是有效 security 补丁时才自动建任务。
        // scheduler 的 adminId=0 不能手动确认；普通版本/普通更新一律不自动安装。
        if (!$manual
            && $manifest->isUpdate
            && $manifest->patchKind === 'security'
            && $manifest->severity  === 'security'
            && $this->autoInstallEnabled()) {
            // ：旧站点的 `update_site_state.auto_install_security` 可能还是旧默认 0；
            // 宿主执行器（`UpdateTask` → `policyEnabled()`）按该列复核授权。配置已按出厂 true 生效时，
            // 在真正建任务前把共享状态镜像对齐，否则会出现「配置说开、执行器拒装」。
            if ((int) ($this->state->get($channel)['auto_install_security'] ?? 0) !== 1) {
                $this->state->save($channel, ['auto_install_security' => 1]);
            }
            try {
                (new UpdateInstallPolicy())->decide($manifest, true, null, 0);
                // 同一 (action, channel, version) 只有一个任务：已装成功不再重排队；在途保持原样；
                // 失败过则按重试闸决定是否自动重试。
                $existing = $this->tasks->findByVersion(UpdateTaskService::ACTION_INSTALL, $channel, $manifest->version);
                if ($existing !== null) {
                    $status = (string) ($existing['status'] ?? '');
                    if ($status === UpdateTaskService::STATUS_INSTALL_FAILED) {
                        if ($this->tasks->requeueFailed((string) $existing['task_id'], UpdateTaskService::MAX_AUTO_ATTEMPTS, 'scheduler:auto-security')) {
                            $this->state->save($channel, ['state' => 'install_queued', 'install_task_id' => (string) $existing['task_id']]);
                        }
                    } elseif (in_array($status, [
                        UpdateTaskService::STATUS_QUEUED,
                        UpdateTaskService::STATUS_INSTALLING,
                        UpdateTaskService::STATUS_CANCEL_REQUESTED,
                    ], true)) {
                        $this->state->save($channel, ['state' => 'install_queued', 'install_task_id' => (string) $existing['task_id']]);
                    }
                } else {
                    $task = $this->tasks->create(
                        UpdateTaskService::ACTION_INSTALL,
                        $channel,
                        $manifest->version,
                        $manifest->artifact['sha256'],
                        $manifest->manifestSha256,
                        $envelope,
                        $manifest->sequence,
                        0,
                        $this->now()->modify('+2 hours'),
                        'scheduler:auto-security',
                    );
                    $this->state->save($channel, ['state' => 'install_queued', 'install_task_id' => (string) $task['task_id']]);
                }
            } catch (Throwable) {
                // 自动安装失败只影响本次任务创建；状态仍是 available，留给后台提示/人工确认。
            }
        }

        return $this->present($channel, $this->state->get($channel));
    }

    /**
     * @return array<string, mixed>
     */
    public function stage(string $version): array
    {
        $channel  = $this->channel();
        $manifest = $this->verifiedManifest($channel);
        if ($manifest->version !== $version) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'version');
        }
        $this->state->save($channel, [
            'state'          => 'staged',
            'staged_version' => $manifest->version,
            'staged_sha256'  => $manifest->artifact['sha256'],
            'staged_at'      => date('Y-m-d H:i:s'),
        ]);

        return $this->present($channel, $this->state->get($channel));
    }

    /**
     * @return array<string, mixed>
     */
    public function install(int $adminId, string $version, string $confirmVersion): array
    {
        if ($version !== $confirmVersion) {
            throw new UpdateVerificationException(UpdateErrorCode::NOT_AUTHORIZED, 'confirm');
        }
        $channel  = $this->channel();
        $manifest = $this->verifiedManifest($channel);
        if ($manifest->version !== $version) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_INVALID, 'version');
        }
        $policy = new UpdateInstallPolicy();
        $policy->decide($manifest, $this->autoInstallEnabled(), $confirmVersion, $adminId);

        $cached   = ($this->cacheGet)($this->envelopeKey($channel));
        $envelope = is_array($cached) && is_string($cached['envelope'] ?? null) ? $cached['envelope'] : '';
        if ($envelope === '') {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_EXPIRED);
        }
        $task = $this->tasks->create(
            UpdateTaskService::ACTION_INSTALL,
            $channel,
            $manifest->version,
            $manifest->artifact['sha256'],
            $manifest->manifestSha256,
            $envelope,
            $manifest->sequence,
            $adminId,
            $this->now()->modify('+2 hours'),
            'admin:' . $adminId,
        );
        $this->state->save($channel, ['state' => 'install_queued', 'install_task_id' => (string) $task['task_id'], 'staged_version' => $manifest->version]);

        return $this->present($channel, $this->state->get($channel));
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(int $adminId, string $taskId): array
    {
        $status = $this->tasks->requestCancel($taskId, 'admin:' . $adminId);
        $this->state->save($this->channel(), [
            'state'           => $status === UpdateTaskService::STATUS_CANCELLED ? 'cancelled' : 'cancel_requested',
            'install_task_id' => $taskId,
        ]);

        return $this->present($this->channel(), $this->state->get($this->channel()));
    }

    /**
     * @return array<string, mixed>
     */
    public function setPolicy(int $adminId, bool $enabled): array
    {
        $this->state->setPolicy($enabled, 'admin:' . $adminId);
        $this->config->update('update', ['auto_install_security' => $enabled]);

        return $this->present($this->channel(), $this->state->get($this->channel()));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function present(string $channel, array $row): array
    {
        $latest = is_string($row['latest_version'] ?? null) ? $row['latest_version'] : null;

        return [
            'channel'               => $channel,
            'state'                 => (string) ($row['state'] ?? 'idle'),
            'current_version'       => $this->version->version(),
            'latest_version'        => $latest,
            'severity'              => is_string($row['latest_severity'] ?? null) ? $row['latest_severity'] : null,
            'published_at'          => $this->rfc3339($row['latest_published_at'] ?? null),
            'expires_at'            => $this->rfc3339($row['latest_expires_at'] ?? null),
            'last_checked_at'       => $this->rfc3339($row['last_checked_at'] ?? null),
            'signature_verified'    => $latest !== null && is_string($row['manifest_sha256'] ?? null) && (string) $row['manifest_sha256'] !== '',
            'staged_version'        => is_string($row['staged_version'] ?? null) ? $row['staged_version'] : null,
            'install_task_id'       => is_string($row['install_task_id'] ?? null) ? $row['install_task_id'] : null,
            'auto_install_security' => $this->autoInstallEnabled(),
            // ：后台可追溯「于某时自动安装了哪个版本」；源数据只读 `update_task`。
            'last_auto_install' => $this->lastAutoInstall(),
            'error'             => is_string($row['last_error'] ?? null) && $row['last_error'] !== '' ? $row['last_error'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fail(string $channel, string $error, DateTimeImmutable $now): array
    {
        $this->state->save($channel, [
            'state'           => 'check_failed',
            'last_checked_at' => UpdateStateService::format($now),
            'last_error'      => $error,
        ]);

        return $this->present($channel, $this->state->get($channel));
    }

    private function verifiedManifest(string $channel): VerifiedManifest
    {
        $cached = ($this->cacheGet)($this->envelopeKey($channel));
        if (!is_array($cached) || !is_string($cached['envelope'] ?? null)) {
            throw new UpdateVerificationException(UpdateErrorCode::MANIFEST_EXPIRED, 'no manifest');
        }
        $trustRoot = ($this->trustRootLoader ?? new TrustRootLoader())->load($this->now(), $this->state->trustIssuedAt($channel));
        $row       = $this->state->get($channel);

        return (new UpdateManifestVerifier($trustRoot))->verify(
            $cached['envelope'],
            $channel,
            new SiteState($this->version->version(), max(0, (int) $row['highest_sequence']), $this->schemaVersion(), PHP_VERSION, 'mysql', $this->runtime()),
            $this->now(),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hasFreshCheck(array $row, string $channel, DateTimeImmutable $now): bool
    {
        $checked = is_string($row['last_checked_at'] ?? null) ? strtotime((string) $row['last_checked_at']) : false;
        if ($checked === false) {
            return false;
        }
        $ttl = ($row['state'] ?? '') === 'check_failed' ? self::NEGATIVE_TTL : $this->scheduledTtl($channel);

        return $checked + $ttl > $now->getTimestamp();
    }

    private function consumeManualQuota(int $adminId): bool
    {
        $adminKey = 'update:manual:admin:' . $adminId;
        $siteKey  = 'update:manual:site';
        foreach ([$adminKey, $siteKey] as $index => $key) {
            $count = (int) (($this->cacheGet)($key) ?? 0);
            $limit = $index === 0 ? self::MANUAL_ADMIN_LIMIT : self::MANUAL_SITE_LIMIT;
            if ($count >= $limit) {
                return false;
            }
        }
        foreach ([$adminKey, $siteKey] as $key) {
            ($this->cachePut)($key, (int) (($this->cacheGet)($key) ?? 0) + 1, self::MANUAL_WINDOW);
        }

        return true;
    }

    public function channel(): string
    {
        $channel = (string) (($this->config->get('update')['channel'] ?? 'stable'));

        return in_array($channel, ['stable', 'security'], true) ? $channel : 'stable';
    }

    private function autoInstallEnabled(): bool
    {
        // ：配置项是站长可见可关的唯一开关，出厂 true、缺键兜底 true。
        // `update_site_state.auto_install_security` 是协议 §10.2 的共享状态镜像（宿主执行器
        // `UpdateTask` 用它复核授权），由 `setPolicy()` 与配置同时写；这里**不能**再 OR 它，
        // 否则通过通用配置接口关闭（只写 config）后状态行仍是 1，会继续自动安装。
        $values = $this->config->get('update');

        return array_key_exists('auto_install_security', $values)
            ? (bool) $values['auto_install_security']
            : true;
    }

    /**
     * @return array{version: string, installed_at: ?string, task_id: string}|null
     */
    private function lastAutoInstall(): ?array
    {
        $row = $this->tasks->lastAutoInstalled();
        if ($row === null) {
            return null;
        }

        return [
            'version'      => $row['version'],
            'installed_at' => $this->rfc3339($row['installed_at']),
            'task_id'      => $row['task_id'],
        ];
    }

    /**
     * 当前 web 运行时（协议 §5.2 的 `runtime.web` 比对用）。
     *
     * 优先取执行器/编排注入的 `UPDATE_RUNTIME`；Web 进程默认没有这个变量，所以再按 SAPI 判定，
     * 避免 nginx + php-fpm 站点因为缺环境变量被当成 `frankenphp` 而误判兼容性。
     */
    private function runtime(): string
    {
        $runtime = getenv('UPDATE_RUNTIME');
        if (is_string($runtime) && in_array($runtime, ['frankenphp', 'fpm'], true)) {
            return $runtime;
        }

        $sapi = strtolower(PHP_SAPI);
        if (str_contains($sapi, 'fpm')) {
            return 'fpm';
        }

        // frankenphp 的 SAPI 名与 CLI 都落到这里：保持旧默认，避免测试/CLI 行为漂移。
        return 'frankenphp';
    }

    /**
     * 定时检查的缓存新鲜度：security 固定 900 s（协议 §8），其余按 `update.check_interval_minutes`
     * （下限 15 分钟，避免有人把它配成比 security 通道还激进）。
     */
    private function scheduledTtl(string $channel): int
    {
        if ($channel === 'security') {
            return self::SECURITY_TTL;
        }

        $minutes = (int) (($this->config->get('update')['check_interval_minutes'] ?? 360));

        return max(self::SECURITY_TTL, min(1440, max(15, $minutes)) * 60);
    }

    private function schemaVersion(): int
    {
        try {
            $connection = \think\facade\Db::connect();
            /** @var \think\db\PDOConnection $connection */
            $rows = $connection->query('SELECT MAX(`version`) AS `v` FROM `migrations`');
        } catch (Throwable) {
            return 0;
        }

        return isset($rows[0]['v']) ? (int) $rows[0]['v'] : 0;
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock !== null ? ($this->clock)() : ProtocolCodec::nowUtc();
    }

    private function envelopeKey(string $channel): string
    {
        return 'cmsai:update-envelope:v2:' . $channel;
    }

    private function negativeKey(string $channel): string
    {
        return 'cmsai:update-negative:v2:' . $channel;
    }

    private function rfc3339(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $time = strtotime($value);

        return $time === false ? null : gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
