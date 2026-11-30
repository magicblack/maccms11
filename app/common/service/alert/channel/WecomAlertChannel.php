<?php

declare(strict_types=1);

namespace app\common\service\alert\channel;

/**
 * 企业微信群机器人渠道。`monitor.wecom_key` 必填（空 `not_configured`）。
 * POST `https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=<urlencode(key)>`，体
 * `{"msgtype":"markdown","markdown":{"content":"### <标题>\n<正文>"}}`；同钉钉，HTTP 成功后解析响应 JSON 的 `errcode`。
 */
final class WecomAlertChannel extends AbstractHttpAlertChannel
{
    public function send(string $subject, string $body, array $context): array
    {
        $key = $this->configString('wecom_key');
        if ($key === '') {
            return self::fail('not_configured');
        }

        $payload = ['msgtype' => 'markdown', 'markdown' => ['content' => '### ' . $subject . "\n" . $body]];

        $result = $this->post(
            'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=' . urlencode($key),
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ['Content-Type' => 'application/json'],
        );

        return is_string($result) ? self::fail($result) : self::judgeErrcode($result);
    }
}
