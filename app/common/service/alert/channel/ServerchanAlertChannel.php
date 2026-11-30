<?php

declare(strict_types=1);

namespace app\common\service\alert\channel;

/**
 * Server 酱渠道。`monitor.serverchan_key` 必填（空 `not_configured`）。
 * POST `https://sctapi.ftqq.com/<rawurlencode(key)>.send`，表单体 `title=<标题>&desp=<正文>`（`application/x-www-form-urlencoded`）；
 * 不解析响应内容（v10 同）。
 */
final class ServerchanAlertChannel extends AbstractHttpAlertChannel
{
    public function send(string $subject, string $body, array $context): array
    {
        $key = $this->configString('serverchan_key');
        if ($key === '') {
            return self::fail('not_configured');
        }

        $result = $this->post(
            'https://sctapi.ftqq.com/' . rawurlencode($key) . '.send',
            http_build_query(['title' => $subject, 'desp' => $body]),
            ['Content-Type' => 'application/x-www-form-urlencoded'],
        );

        return is_string($result) ? self::fail($result) : self::success();
    }
}
