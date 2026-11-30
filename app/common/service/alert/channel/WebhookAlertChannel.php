<?php

declare(strict_types=1);

namespace app\common\service\alert\channel;

use app\common\service\http\SafeHttpClient;

/**
 * 通用 Webhook 渠道。
 *
 * 配置 `monitor.webhook_url`（空则 `not_configured`，不发请求）、`monitor.webhook_secret`。POST JSON（`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`），
 * 体为 `{title, content, site, ts}` 合并上下文 `{status: firing|resolved, severity, rule, metric, value, threshold, start_ts, end_ts}`
 * （同 v10 八项；`severity` 按规则严重度 1/2/3 → info/warning/critical，，见 `AlertDispatcher::renderContext()`）。
 * `webhook_secret` 非空时加请求头 `X-Maccms-Signature: sha256=<HMAC-SHA256(请求体, secret) 的十六进制>`——头名不改（已有接收端按它验签）。
 */
final class WebhookAlertChannel extends AbstractHttpAlertChannel
{
    /**
     * @param array<string, mixed> $config
     * @param callable(): int      $clock    当前 Unix 秒（测试注入固定值）
     * @param string               $siteName 站点名（v10 载荷里的 `site`）
     */
    public function __construct(array $config, SafeHttpClient $http, private readonly mixed $clock, private readonly string $siteName)
    {
        parent::__construct($config, $http);
    }

    public function send(string $subject, string $body, array $context): array
    {
        $url = $this->configString('webhook_url');
        if ($url === '') {
            return self::fail('not_configured');
        }

        $payload = array_merge([
            'title'   => $subject,
            'content' => $body,
            'site'    => $this->siteName,
            'ts'      => ($this->clock)(),
        ], $context);

        $json    = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = ['Content-Type' => 'application/json'];

        $secret = $this->configString('webhook_secret');
        if ($secret !== '') {
            $headers['X-Maccms-Signature'] = 'sha256=' . hash_hmac('sha256', $json, $secret);
        }

        $result = $this->post($url, $json, $headers);

        return is_string($result) ? self::fail($result) : self::success();
    }
}
