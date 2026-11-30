<?php

declare(strict_types=1);

namespace app\common\service\monitor;

use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\http\SafeHttpClient;
use think\facade\Log;

/**
 * 监控外部心跳（，照 v10 `MonitorCron` 的 `ping` 阶段，`application/common/util/MonitorCron.php:131-140`、`:276-295`）。
 *
 * 每分钟向站长配置的 `monitor.heartbeat_url`（如 healthchecks.io 的 `https://hc-ping.com/<uuid>`）发一次 `GET`，外部服务在请求停止时报警
 * ——整台机器挂掉时站内一切自监控都跟着停，只有外部死人开关能发现。与站内心跳 {@see MonitorHeartbeatService}（scheduler 是否还在跑，
 * 写 Valkey、给后台看）是两回事，互不替代。
 *
 * 照 v10：url trim 后为空 → `null`（未配置，不发请求）；连接 3 秒、总 5 秒、**不跟随重定向**；状态码 200～399 → `true`，其余 → `false`；
 * 不重试（下一分钟再发）。出站经 {@see SafeHttpClient}：发送时含 DNS 结果的 SSRF 复检并把连接钉在已校验的 IP 上，拦截同样算 `false`
 * 且不发请求（v10 `PushHttp::guardUrl()` 失败同样返回 false）。从不抛异常；失败记一行 warning，**只写 host 不写完整 URL**
 * （ping 地址里的 uuid 就是凭据）。
 *
 * 两个调用方：`api.php/monitor/cron` 旧入口（{@see LegacyMonitorCronService}，外部 cron 驱动，同 v10）与 scheduler 的
 * `monitor:heartbeat-ping`（v11 每分钟的角色由 scheduler 承担）。
 */
final class MonitorHeartbeatPinger
{
    public const CONNECT_TIMEOUT = 3.0;

    public const TOTAL_TIMEOUT = 5.0;

    /** 心跳只看状态码；健康检查服务的响应体都很小，上限防止被配到大文件时白白下载。 */
    public const MAX_BYTES = 64 * 1024;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SafeHttpClient $httpClient,
    ) {
    }

    /**
     * @return bool|null null 未配置；true 外部服务应答 2xx/3xx；false 失败（拦截、超时、连接失败、4xx/5xx）
     */
    public function ping(): ?bool
    {
        $config = $this->configService->get('monitor');
        $url    = trim((string) $config['heartbeat_url']);
        if ($url === '') {
            return null;
        }
        // ：照 v10 `PushHttp::guardUrl()`，`webhook_allow_private` 打开时心跳同样不做 IP 判定。
        $http = ($config['webhook_allow_private'] ?? false) === true ? $this->httpClient->withPrivateNetworkAllowed() : $this->httpClient;

        try {
            $http->get($url, self::MAX_BYTES, [], self::CONNECT_TIMEOUT, self::TOTAL_TIMEOUT, false);

            return true;
        } catch (BlockedUrlException) {
            $reason = 'blocked';
        } catch (NetworkException $e) {
            $reason = $e->kind->value . ($e->statusCode !== null ? ' ' . $e->statusCode : '');
        } catch (ResponseTooLargeException) {
            $reason = 'response_too_large';
        }

        Log::warning(sprintf('监控外部心跳失败：host=%s，%s', (string) parse_url($url, PHP_URL_HOST), $reason));

        return false;
    }
}
