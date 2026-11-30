<?php

declare(strict_types=1);

namespace app\common\service\alert\channel;

use app\common\service\http\SafeHttpClient;

/**
 * 钉钉群机器人渠道。`monitor.dingtalk_token` 必填（空 `not_configured`）。
 * POST `https://oapi.dingtalk.com/robot/send?access_token=<urlencode(token)>`；`dingtalk_secret` 非空时追加
 * `&timestamp=<毫秒>&sign=<urlencode(base64(HMAC-SHA256(key=secret, msg=timestamp."\n".secret)))>`（加签模式）；
 * 体 `{"msgtype":"markdown","markdown":{"title":<标题>,"text":"### <标题>\n\n<正文>"}}`。HTTP 成功后还要解析响应 JSON，
 * `errcode != 0` 视为失败（`client_error`），上游 `errmsg` 不带出（token 在查询串里，日志不得出现 URL）。
 */
final class DingtalkAlertChannel extends AbstractHttpAlertChannel
{
    /**
     * @param array<string, mixed> $config
     * @param callable(): int      $clockMs 当前 Unix 毫秒（测试注入固定值）
     */
    public function __construct(array $config, SafeHttpClient $http, private readonly mixed $clockMs)
    {
        parent::__construct($config, $http);
    }

    public function send(string $subject, string $body, array $context): array
    {
        $token = $this->configString('dingtalk_token');
        if ($token === '') {
            return self::fail('not_configured');
        }

        $url = 'https://oapi.dingtalk.com/robot/send?access_token=' . urlencode($token);

        $secret = $this->configString('dingtalk_secret');
        if ($secret !== '') {
            $timestamp = (string) ($this->clockMs)();
            $sign      = base64_encode(hash_hmac('sha256', $timestamp . "\n" . $secret, $secret, true));
            $url .= '&timestamp=' . $timestamp . '&sign=' . urlencode($sign);
        }

        $payload = [
            'msgtype'  => 'markdown',
            'markdown' => ['title' => $subject, 'text' => '### ' . $subject . "\n\n" . $body],
        ];

        $result = $this->post($url, (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ['Content-Type' => 'application/json']);

        return is_string($result) ? self::fail($result) : self::judgeErrcode($result);
    }
}
