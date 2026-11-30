<?php

declare(strict_types=1);

namespace app\common\service\sms;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\http\SafeHttpClient;

/**
 * 阿里云短信驱动（阶段 10「通知体系」计划任务包 10C「短信通道」，v11
 * 取舍 7）：`dysmsapi.aliyuncs.com` 的 RPC 风格签名（Signature Version
 * 1.0，`HMAC-SHA1`）——阿里云经典 RPC API 的公开算法，与 ECS/RDS 等其它
 * 阿里云 RPC 接口同一套签名方式，非本仓库自创。
 *
 * 出站请求经 `SafeHttpClient::get()`（GET 请求，签名参数放查询串——阿里云
 * 官方文档明确 `SendSms` 支持 GET，历史上多数 SDK 也是这样调用的），不引入
 * 任何 curl/stream 直连（v11 取舍 4：出站唯一入口）。
 */
final class AliyunSmsDriver implements SmsDriverInterface
{
    private const ENDPOINT = 'https://dysmsapi.aliyuncs.com/';

    public function __construct(private readonly SafeHttpClient $http)
    {
    }

    /**
     * @throws NetworkException
     * @throws BlockedUrlException
     */
    public function send(SmsConfig $config, SmsMessage $message): void
    {
        $params = [
            'AccessKeyId'      => $config->accessKeyId,
            'Action'           => 'SendSms',
            'Format'           => 'JSON',
            'PhoneNumbers'     => $message->to,
            'RegionId'         => 'cn-hangzhou',
            'SignName'         => $config->signName,
            'SignatureMethod'  => 'HMAC-SHA1',
            'SignatureNonce'   => bin2hex(random_bytes(16)),
            'SignatureVersion' => '1.0',
            'TemplateCode'     => $message->templateCode,
            'TemplateParam'    => (string) json_encode($message->params, JSON_UNESCAPED_UNICODE),
            'Timestamp'        => gmdate('Y-m-d\TH:i:s\Z'),
            'Version'          => '2017-05-25',
        ];

        $params['Signature'] = self::sign($params, $config->accessKeySecret);

        $url = self::ENDPOINT . '?' . self::canonicalize($params);

        $response = $this->http->get($url);

        /** @var mixed $body */
        $body = json_decode($response->body, true);
        $code = is_array($body) ? (string) ($body['Code'] ?? '') : '';

        if ($code !== 'OK') {
            $providerMessage = is_array($body) ? (string) ($body['Message'] ?? '') : '响应无法解析为 JSON';

            throw new NetworkException(
                NetworkErrorKind::ClientError,
                sprintf('阿里云短信发送失败 Code=%s Message=%s', $code !== '' ? $code : 'Unknown', $providerMessage),
                $response->status,
            );
        }
    }

    /**
     * 阿里云经典 RPC 签名算法：参数按 key 字典序排序、`rawurlencode()`
     * 逐个百分号编码（PHP `rawurlencode()` 已经是 RFC 3986 编码——空格
     * 编码成 `%20`、`*` 编码成 `%2A`、`~` 保持原样，与阿里云文档描述的
     * "对 `urlencode()` 结果做 `+`→`%20`/`*`→`%2A`/`%7E`→`~` 替换"殊途
     * 同归，不需要再手工替换），拼成
     * `GET&<percentEncode('/')>&<percentEncode(canonicalizedQueryString)>`
     * 后用 `AccessKeySecret + '&'` 做 `HMAC-SHA1`，base64 编码即签名。
     *
     * @param array<string, string> $params 不含 `Signature` 本身
     */
    private static function sign(array $params, string $secret): string
    {
        $stringToSign = 'GET&' . rawurlencode('/') . '&' . rawurlencode(self::canonicalize($params));

        return base64_encode(hash_hmac('sha1', $stringToSign, $secret . '&', true));
    }

    /**
     * @param array<string, string> $params
     */
    private static function canonicalize(array $params): string
    {
        ksort($params, SORT_STRING);

        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
        }

        return implode('&', $pairs);
    }
}
