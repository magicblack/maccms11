<?php

declare(strict_types=1);

namespace app\common\service\sms;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\http\SafeHttpClient;

/**
 * 腾讯云短信驱动（阶段 10「通知体系」计划任务包 10C「短信通道」，v11
 * 取舍 7）：`sms.tencentcloudapi.com`（云 API 3.0，`TC3-HMAC-SHA256`
 * 签名）——腾讯云公共参数文档明确的公开签名算法，非本仓库自创。
 *
 * 公共参数（`Action`/`Timestamp`/`Version`/`Region`）与签名结果
 * （`Authorization`）放 HTTP 头，业务参数（`PhoneNumberSet`/`TemplateId`/
 * `TemplateParamSet` 等）走 GET 查询串（云 API 3.0 支持 GET，复杂类型
 * 用 `.N` 下标展开，官方文档 `SendSms` 示例即此写法）。出站请求经
 * `SafeHttpClient::get()`，不引入任何 curl/stream 直连（v11 取舍 4）。
 */
final class TencentSmsDriver implements SmsDriverInterface
{
    private const HOST      = 'sms.tencentcloudapi.com';
    private const SERVICE   = 'sms';
    private const VERSION   = '2021-01-11';
    private const ACTION    = 'SendSms';
    private const REGION    = 'ap-guangzhou';
    private const ALGORITHM = 'TC3-HMAC-SHA256';

    public function __construct(private readonly SafeHttpClient $http)
    {
    }

    /**
     * @throws NetworkException
     * @throws BlockedUrlException
     */
    public function send(SmsConfig $config, SmsMessage $message): void
    {
        $timestamp = time();

        $businessParams = [
            'Action'           => self::ACTION,
            'PhoneNumberSet.0' => $message->to,
            'Region'           => self::REGION,
            'SignName'         => $config->signName,
            'SmsSdkAppId'      => $config->appId,
            'TemplateId'       => $message->templateCode,
            'Timestamp'        => (string) $timestamp,
            'Version'          => self::VERSION,
        ];

        $i = 0;
        foreach (array_values($message->params) as $value) {
            $businessParams['TemplateParamSet.' . $i] = $value;
            $i++;
        }

        $canonicalQueryString = self::canonicalize($businessParams);
        $authorization        = self::authorization($config, $canonicalQueryString, $timestamp);

        $url = 'https://' . self::HOST . '/?' . $canonicalQueryString;

        $response = $this->http->get($url, SafeHttpClient::MAX_PAGE_BYTES, [
            'Authorization'  => $authorization,
            'Content-Type'   => 'application/x-www-form-urlencoded',
            'Host'           => self::HOST,
            'X-TC-Action'    => self::ACTION,
            'X-TC-Timestamp' => (string) $timestamp,
            'X-TC-Version'   => self::VERSION,
            'X-TC-Region'    => self::REGION,
        ]);

        /** @var mixed $body */
        $body    = json_decode($response->body, true);
        $envelop = is_array($body) && is_array($body['Response'] ?? null) ? $body['Response'] : null;

        $error = is_array($envelop) && is_array($envelop['Error'] ?? null) ? $envelop['Error'] : null;
        if ($error !== null) {
            throw new NetworkException(
                NetworkErrorKind::ClientError,
                sprintf('腾讯云短信发送失败 Code=%s Message=%s', (string) ($error['Code'] ?? 'Unknown'), (string) ($error['Message'] ?? '')),
                $response->status,
            );
        }

        $sendStatusSet = is_array($envelop) && is_array($envelop['SendStatusSet'] ?? null) ? $envelop['SendStatusSet'] : [];
        $sendStatus    = is_array($sendStatusSet[0] ?? null) ? $sendStatusSet[0] : null;
        if ($sendStatus === null || (string) ($sendStatus['Code'] ?? '') !== 'Ok') {
            $code            = is_array($sendStatus) ? (string) ($sendStatus['Code'] ?? 'Unknown') : 'Unknown';
            $providerMessage = is_array($sendStatus) ? (string) ($sendStatus['Message'] ?? '') : '响应无法解析';

            throw new NetworkException(
                NetworkErrorKind::ClientError,
                sprintf('腾讯云短信发送失败 Code=%s Message=%s', $code, $providerMessage),
                $response->status,
            );
        }
    }

    /**
     * @param array<string, string> $businessParams
     */
    private static function canonicalize(array $businessParams): string
    {
        ksort($businessParams, SORT_STRING);

        $pairs = [];
        foreach ($businessParams as $key => $value) {
            $pairs[] = $key . '=' . rawurlencode($value);
        }

        return implode('&', $pairs);
    }

    /**
     * `TC3-HMAC-SHA256` 签名（腾讯云公共参数文档公开算法）：GET 请求的
     * `CanonicalRequest` 用空请求体（`HashedRequestPayload` 是空串的
     * sha256），业务参数放 `CanonicalQueryString`，`Content-Type`/`Host`
     * 两个头参与签名（`SignedHeaders`），密钥派生链
     * `HMAC(HMAC(HMAC("TC3"+SecretKey, Date), Service), "tc3_request")`。
     */
    private static function authorization(SmsConfig $config, string $canonicalQueryString, int $timestamp): string
    {
        $date = gmdate('Y-m-d', $timestamp);

        $canonicalHeaders     = "content-type:application/x-www-form-urlencoded\nhost:" . self::HOST . "\n";
        $signedHeaders        = 'content-type;host';
        $hashedRequestPayload = hash('sha256', '');

        $canonicalRequest = "GET\n/\n{$canonicalQueryString}\n{$canonicalHeaders}\n{$signedHeaders}\n{$hashedRequestPayload}";

        $credentialScope = $date . '/' . self::SERVICE . '/tc3_request';
        $stringToSign    = self::ALGORITHM . "\n{$timestamp}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);

        $secretDate    = hash_hmac('sha256', $date, 'TC3' . $config->accessKeySecret, true);
        $secretService = hash_hmac('sha256', self::SERVICE, $secretDate, true);
        $secretSigning = hash_hmac('sha256', 'tc3_request', $secretService, true);
        $signature     = hash_hmac('sha256', $stringToSign, $secretSigning);

        return self::ALGORITHM . ' Credential=' . $config->accessKeyId . '/' . $credentialScope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
    }
}
