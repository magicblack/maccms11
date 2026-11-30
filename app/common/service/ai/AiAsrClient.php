<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\service\http\NetworkException;
use app\common\service\http\SafeHttpClient;

/**
 * OpenAI 兼容的语音转写：`POST <base>/audio/transcriptions`，multipart 字段 `file`、`model`、可选 `language`，
 * `response_format=json`，响应 `{"text": "..."}`。出站地址经 `SafeHttpClient::validateForSend()` 校验（同一套 SSRF 判定），
 * 传输层可注入（测试用假实现，不出站）。
 */
final class AiAsrClient
{
    private const CONNECT_TIMEOUT_SECONDS = 5.0;

    private const TOTAL_TIMEOUT_SECONDS = 60.0;

    public function __construct(
        private readonly SafeHttpClient $httpClient,
        private readonly AiOutboundTransportInterface $transport = new CurlAiTransport(),
    ) {
    }

    /**
     * @return string 转写文本（可能为空串：音频里没有可识别的语音）
     *
     * @throws AiAsrException                               上游返回错误或响应无法识别
     * @throws NetworkException                             超时 / 连接失败
     * @throws \app\common\service\http\BlockedUrlException 端点命中 SSRF 校验
     * @throws AiTestEnvironmentBlockedException            测试环境护栏
     */
    public function transcribe(string $base, string $key, string $model, string $audio, string $mime, ?string $language): string
    {
        $endpoint      = rtrim($base, '/') . '/audio/transcriptions';
        [, $host, $ip] = $this->httpClient->validateForSend($endpoint);

        $boundary = 'cmsai' . bin2hex(random_bytes(12));
        $fields   = ['model' => $model, 'response_format' => 'json'] + ($language === null ? [] : ['language' => $language]);
        $body     = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"audio." . self::extension($mime) . "\"\r\n"
            . "Content-Type: {$mime}\r\n\r\n{$audio}\r\n--{$boundary}--\r\n";

        $response = $this->transport->send(
            $endpoint,
            $host,
            $ip,
            ['Content-Type' => 'multipart/form-data; boundary=' . $boundary, 'Authorization' => 'Bearer ' . $key],
            $body,
            self::CONNECT_TIMEOUT_SECONDS,
            self::TOTAL_TIMEOUT_SECONDS,
        );

        /** @var mixed $json */
        $json = json_decode($response->body, true);
        if ($response->status >= 400 || !is_array($json) || !is_string($json['text'] ?? null)) {
            throw new AiAsrException('http_' . $response->status);
        }

        return trim($json['text']);
    }

    /** 上游按文件名后缀判断格式（OpenAI 的 `/audio/transcriptions` 即如此），按嗅探出的 MIME 给一个后缀。 */
    private static function extension(string $mime): string
    {
        return match ($mime) {
            'audio/webm', 'video/webm'              => 'webm',
            'audio/ogg'                             => 'ogg',
            'audio/mpeg'                            => 'mp3',
            'audio/mp4', 'audio/x-m4a', 'video/mp4' => 'm4a',
            'audio/wav', 'audio/x-wav'              => 'wav',
            'audio/flac', 'audio/x-flac'            => 'flac',
            default                                 => 'bin',
        };
    }
}
