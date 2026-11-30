<?php

declare(strict_types=1);

namespace app\common\service\update;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\social\SocialRateLimiter;
use Closure;

/**
 * 官方更新「唤醒检查」触发器。
 *
 * 唯一职责：把「下一次定时检查」提前，**不携带任何授权**。能否安装仍由
 * `update.auto_install_security` + 官方签名 + 时效 + 兼容性共同决定，判定全部复用
 * `UpdateAdminService::check()`（`$force = true` 只跳过「缓存新鲜度」，其余门禁一律不变）。
 *
 * 三道闸（都只防「出站放大」，不限制安装次数）：
 * 1. 同 IP 1 次 / 60 s（超限 429 `update_rate_limited`）；
 * 2. 全局出站最短 60 s（抢不到即合并：仍回 202，不排队、不累加）；
 * 3. 并发同一时刻最多一次出站（由 2 的原子认领天然保证）。
 *
 * 计数一律在共享存储（Valkey，`SocialRateLimiter::claimOnce()`），不落节点本地磁盘；
 * Valkey 不可用时按该类既有的 fail-closed 口径返回 429 `too_many_requests`
 * （宁可拒绝唤醒，也不在故障期放开出站；与配额限流的 `update_rate_limited` 区分）。
 *
 * 响应体由控制器固定为 `{"status":"ok"}`：有更新、无更新、验签失败、官网不可达都同形，
 * 分类只写 `update.wake.trigger` 审计（不含 IP 明文与响应正文）。
 */
final class UpdateWakeService
{
    /** 同 IP 限流窗口（秒）。 */
    public const IP_WINDOW_SECONDS = 60;

    /** 全局出站最短间隔（秒）。 */
    public const OUTBOUND_WINDOW_SECONDS = 60;

    /** 同 IP 限流键里保留的哈希前缀长度（协议 §18.2：`sha256(ip)` 前 32 位，不存明文 IP）。 */
    public const IP_HASH_PREFIX = 32;

    /** 审计 `actor` 里保留的哈希前缀长度（协议 §18.6：`wake:<ip 哈希前 16>`）。 */
    public const ACTOR_HASH_PREFIX = 16;

    private const IP_DOMAIN       = 'update_wake_ip';
    private const OUTBOUND_DOMAIN = 'update_wake_outbound';

    private readonly ConfigService $config;

    private readonly SocialRateLimiter $limiter;

    /** @var Closure(): array<string, mixed> */
    private readonly Closure $checker;

    /** @var Closure(string): string */
    private readonly Closure $ipHash;

    public function __construct(
        ?SocialRateLimiter $limiter = null,
        private readonly UpdateAuditService $audit = new UpdateAuditService(),
        ?ConfigService $config = null,
        ?Closure $checker = null,
        ?Closure $ipHash = null,
    ) {
        $this->limiter = $limiter ?? new SocialRateLimiter(cache());
        $this->config  = $config  ?? app(ConfigService::class);
        $this->checker = $checker ?? static fn (): array => (new UpdateAdminService())->check(false, 0, true);
        $this->ipHash  = $ipHash  ?? static fn (string $ip): string => hash('sha256', $ip);
    }

    /**
     * 触发器开关（§18.1）：默认开启，缺键兜底开启；只有显式 false 才是关闭。
     */
    public function enabled(): bool
    {
        $value = $this->config->get('update')['wake_enabled'] ?? true;

        return (bool) $value;
    }

    /**
     * 执行一次唤醒。返回值仅用于测试与审计，控制器不据此改响应体。
     *
     * @param string $ip 访客来源 IP（控制器从 `ClientIp::resolve()` 取）：只在这里算哈希，不落库、不进审计明文
     *
     * @throws ApiException 404（触发器关闭）、429（同 IP 超限）
     */
    public function wake(string $ip): string
    {
        if (!$this->enabled()) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $hash  = ($this->ipHash)($ip);
        $actor = 'wake:' . substr($hash, 0, self::ACTOR_HASH_PREFIX);

        // 限流身份按协议 §18.2 用 sha256 前 32 位；审计 actor 用前 16 位（§18.6），两者都不落明文 IP。
        if (!$this->limiter->claimOnce(self::IP_DOMAIN, substr($hash, 0, self::IP_HASH_PREFIX), self::IP_WINDOW_SECONDS)) {
            throw new ApiException(ErrorCode::UpdateRateLimited, null, ['Retry-After' => (string) self::IP_WINDOW_SECONDS]);
        }

        // 全局闸抢不到 = 这一分钟已经出站过：合并（仍 202），不排队、不累加。
        if (!$this->limiter->claimOnce(self::OUTBOUND_DOMAIN, 'outbound', self::OUTBOUND_WINDOW_SECONDS)) {
            $this->audit->record('update.wake.trigger', $actor, 'coalesced');

            return 'coalesced';
        }

        $status = ($this->checker)();
        $result = (string) ($status['state'] ?? '') === 'install_queued' ? 'install_queued' : 'checked';
        $error  = is_string($status['error'] ?? null) && $status['error'] !== '' ? (string) $status['error'] : null;
        $this->audit->record(
            'update.wake.trigger',
            $actor,
            $result,
            null,
            is_string($status['latest_version'] ?? null) ? (string) $status['latest_version'] : null,
            null,
            $error,
        );

        return $result;
    }
}
