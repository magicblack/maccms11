<?php

declare(strict_types=1);

namespace app\common\service\sms;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\http\SafeHttpClient;

/**
 * 腾讯云短信旧版接口驱动：
 * `POST https://yun.tim.qq.com/v5/tlssmssvr/sendsms?sdkappid=…&random=…`，凭据是 SDK AppID（`sms.app_id`）+
 * AppKey（`sms.tencent_v5_appkey`），签名 `sha256("appkey=…&random=…&time=…&mobile=…")`（v10 `calculateSig()`），
 * 国家码固定 `86`、模板变量按位置（v10 `sendWithParam("86", …)`）。
 *
 * 成功判定是应答 `result === 0`（腾讯云 v5 接口约定）。v10 原文判的是 `$rsp['ErrorCode'] !== ''`，v5 应答没有该键，
 * 恒为真，任何应答都当成功——v10 明显 bug，不照搬。出站经 `SafeHttpClient::post()`（v11 取舍 4）。
 */
final class TencentV5SmsDriver implements SmsDriverInterface
{
    private const URL         = 'https://yun.tim.qq.com/v5/tlssmssvr/sendsms';
    private const NATION_CODE = '86';

    public function __construct(private readonly SafeHttpClient $http)
    {
    }

    /**
     * @throws NetworkException
     * @throws BlockedUrlException
     */
    public function send(SmsConfig $config, SmsMessage $message): void
    {
        $this->sendWith($config, $message, random_int(100000, 999999), time());
    }

    /**
     * `send()` 的可测形态：`$random`/`$time` 由调用方给定（v10 `getRandom()` 取 100000-999999）。
     *
     * @throws NetworkException
     * @throws BlockedUrlException
     */
    public function sendWith(SmsConfig $config, SmsMessage $message, int $random, int $time): void
    {
        $sig = hash('sha256', 'appkey=' . $config->appKey . '&random=' . $random . '&time=' . $time . '&mobile=' . $message->to);

        $body = [
            'tel'    => ['nationcode' => self::NATION_CODE, 'mobile' => $message->to],
            'sig'    => $sig,
            'tpl_id' => $message->templateCode,
            'params' => array_values($message->params),
            'sign'   => $config->signName,
            'time'   => $time,
            'extend' => '',
            'ext'    => '',
        ];

        $url      = self::URL . '?sdkappid=' . rawurlencode($config->appId) . '&random=' . $random;
        $response = $this->http->post($url, (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), [
            'Content-Type' => 'application/json',
        ]);

        /** @var mixed $decoded */
        $decoded = json_decode($response->body, true);
        $result  = is_array($decoded) && array_key_exists('result', $decoded) ? $decoded['result'] : null;
        if ($result === 0) {
            return;
        }

        $errmsg = is_array($decoded) ? (string) ($decoded['errmsg'] ?? '') : '响应无法解析';

        throw new NetworkException(
            NetworkErrorKind::ClientError,
            sprintf('腾讯云短信（旧版接口）发送失败 result=%s errmsg=%s', is_scalar($result) ? (string) $result : 'Unknown', $errmsg),
            $response->status,
        );
    }
}
