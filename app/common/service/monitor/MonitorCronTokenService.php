<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\service\ConfigService;
use app\common\util\Clock;
use Closure;

/**
 * 监控 cron 地址与令牌（，照 v10 `admin/controller/Monitor.php:340-366` `cron_token_reset()`、`:730-738` `cronUrl()`）。
 *
 * 令牌存在 `legacy.monitor_cron_token`（`api.php/monitor/cron` 鉴权用，见 {@see LegacyMonitorCronService}）。重置后旧令牌立即失效，
 * 站长需要同步更新服务器上的 crontab（后台按钮先确认）。
 */
final class MonitorCronTokenService
{
    /** v10 `mac_get_rndstr()` 的字符集（`application/common.php:737`）：没有 `1`。 */
    public const CHARSET = '234567890ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public const LENGTH = 32;

    /**
     * @param (Closure(int, int): int)|null $random 仅供测试：替换随机源（参数同 `random_int()`）；生产为空，用 `random_int()`
     */
    public function __construct(
        private readonly ConfigService $configService,
        private readonly MonitorHeartbeatService $heartbeatService,
        private readonly Clock $clock,
        private readonly ?Closure $random = null,
    ) {
    }

    /**
     * 照 v10 `mac_get_rndstr(32)`：逐位从字符集取，结果以 `0` 开头时把首位换成 1–9（v10 注释「优化导出格式问题」）。
     * 随机源用 `random_int()`，不照抄 `mt_rand`（随机源强度不是业务结果，同  `GenerateLegacySecrets`）。
     */
    public function generate(): string
    {
        $random = $this->random ?? static fn (int $min, int $max): int => random_int($min, $max);
        $max    = strlen(self::CHARSET) - 1;
        $token  = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $token .= self::CHARSET[$random(0, $max)];
        }
        if (str_starts_with($token, '0')) {
            $token = $random(1, 9) . substr($token, 1);
        }

        return $token;
    }

    /** v10 `cronUrl()`：`rtrim(site_url, '/') . '/api.php/monitor/cron?token=' . token`；不传 token 时用当前配置的。 */
    public function cronUrl(?string $token = null): string
    {
        $token ??= (string) ($this->configService->get('legacy')['monitor_cron_token'] ?? '');
        $host = rtrim((string) ($this->configService->get('site')['url'] ?? ''), '/');

        return $host . '/api.php/monitor/cron?token=' . $token;
    }

    /**
     * `POST /admin/monitor/cron-token/reset`。
     *
     * @return array{token: string, cron_url: string}
     */
    public function reset(): array
    {
        $token = $this->generate();
        $this->configService->update('legacy', ['monitor_cron_token' => $token]);

        return ['token' => $token, 'cron_url' => $this->cronUrl($token)];
    }

    /**
     * `GET /admin/monitor/cron-status`：v10 首页与设置页渲染时给的 `cron_url` 与心跳。
     *
     * @return array{cron_url: string, heartbeat: array{last: int, age: int, alive: bool}}
     */
    public function status(): array
    {
        return ['cron_url' => $this->cronUrl(), 'heartbeat' => $this->heartbeatService->legacyStatus((int) $this->clock->now())];
    }
}
