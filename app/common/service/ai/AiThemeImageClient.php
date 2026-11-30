<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\http\SafeHttpClient;
use app\common\util\FormatCharGuard;
use app\common\util\SecretMask;

/**
 * AI 通道的「图片生成」操作：OpenAI 兼容的 `images/generations`，
 * 逐项照 v10 `ThemeDesign::gen_image`（`self-operated-site` 分支 `:5852`）。
 *
 * 请求：`POST {base}/images/generations`，Bearer 认证，`{model, prompt, n:1, size:'1024x1024'}`，
 * 按模型名（小写子串）追加参数：含 `gpt-image` → `quality:'medium'`，`logo` 再加
 * `background:'transparent'`；含 `dall-e-3` → `quality:'standard'`；其它模型不追加。
 * 出站走 `SafeHttpClient::validateForSend()`（与 `AiClient` 同款 SSRF 校验）和可注入的
 * `AiOutboundTransportInterface`（默认 `CurlAiTransport`，测试环境护栏照抄）；默认传输层把
 * 响应体读取上限放宽到 16MB——1024x1024 的 `b64_json` 通常 2–4MB，沿用文本通道的 1MB 会把
 * JSON 截坏。
 *
 * 响应：先看 `error.message`（存在则回显，去掉密钥与控制字符后截 240 字）；`data[0].b64_json`
 * 非空则严格 base64 解码（非法即失败，**不**回退 `url`，v10 是 `if/elseif`）；否则
 * `data[0].url`——**仅 https**，下载经 `SafeHttpClient::get($url, MAX_IMAGE_BYTES)`
 * （公网主机、重定向逐跳复检），最终地址同样须是 https。两种来源的字节都不得超过 10MB
 * （v10 下载没有大小上限，补上）。
 *
 * 失败分类：确定性失败抛 {@see ThemeAiImageException}；超时/连接失败/5xx 抛 `NetworkException`
 * （任务层按类别决定是否重试）；SSRF 命中抛 `BlockedUrlException`。
 */
final class AiThemeImageClient
{
    /** v10 `gen_image:5890`：`size` 恒 1024x1024。 */
    public const SIZE = '1024x1024';

    /** 图片字节上限：10MB（`SafeHttpClient::MAX_IMAGE_BYTES`，补 v10 下载无上限的缺口）。 */
    public const MAX_IMAGE_BYTES = SafeHttpClient::MAX_IMAGE_BYTES;

    /** 默认传输层的响应体读取上限：16MB（10MB 图片的 base64 约 13.4MB，另含 JSON 外壳）。 */
    public const RESPONSE_MAX_BYTES = 16 * 1024 * 1024;

    /** v10 `gen_image:5919`：`error.message` 截 240 字。 */
    public const ERROR_MESSAGE_MAX = 240;

    private const CONNECT_TIMEOUT_SECONDS = 5.0;

    public function __construct(
        private readonly SafeHttpClient $httpClient,
        private readonly AiOutboundTransportInterface $transport = new CurlAiTransport(self::RESPONSE_MAX_BYTES),
    ) {
    }

    /**
     * @param array{base: string, key: string, model: string, timeout: int} $credential
     *
     * @return string 图片字节（未校验图片格式，交给上传落地三件套）
     *
     * @throws ThemeAiImageException 确定性失败
     * @throws NetworkException      超时/连接失败/5xx（可重试类由任务层判定）
     * @throws BlockedUrlException   端点命中 SSRF 校验
     */
    public function generate(array $credential, string $prompt, string $kind): string
    {
        $endpoint      = $credential['base'] . '/images/generations';
        [, $host, $ip] = $this->httpClient->validateForSend($endpoint);

        $response = $this->transport->send(
            $endpoint,
            $host,
            $ip,
            ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $credential['key']],
            (string) json_encode(self::requestBody($credential['model'], $prompt, $kind), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            self::CONNECT_TIMEOUT_SECONDS,
            (float) $credential['timeout'],
        );

        /** @var mixed $json */
        $json = json_decode($response->body, true);
        if (!is_array($json)) {
            if ($response->status >= 500) {
                throw NetworkException::serverError($endpoint, $response->status);
            }
            throw new ThemeAiImageException('bad_response');
        }

        $error = $json['error'] ?? null;
        if (is_array($error) && is_scalar($error['message'] ?? null) && (string) $error['message'] !== '') {
            throw new ThemeAiImageException('provider_error: ' . self::scrubMessage((string) $error['message'], $credential['key']));
        }
        if ($response->status >= 500) {
            throw NetworkException::serverError($endpoint, $response->status);
        }
        if ($response->status >= 400) {
            throw new ThemeAiImageException('provider_http_' . $response->status);
        }

        $item = is_array($json['data'] ?? null) && is_array($json['data'][0] ?? null) ? $json['data'][0] : [];

        $b64 = $item['b64_json'] ?? null;
        if (is_string($b64) && $b64 !== '') {
            $raw = base64_decode($b64, true);
            if ($raw === false) {
                throw new ThemeAiImageException('bad_base64');
            }

            return self::assertSize($raw);
        }

        $url = $item['url'] ?? null;
        if (is_string($url) && $url !== '') {
            return $this->download($url);
        }

        throw new ThemeAiImageException('empty_image');
    }

    /**
     * 请求体（v10 `gen_image:5887-5905`）。公开静态以便测试直接断言字面量。
     *
     * @return array<string, mixed>
     */
    public static function requestBody(string $model, string $prompt, string $kind): array
    {
        $body = [
            'model'  => $model,
            'prompt' => $prompt,
            'n'      => 1,
            'size'   => self::SIZE,
        ];

        $lower = strtolower($model);
        if (str_contains($lower, 'gpt-image')) {
            $body['quality'] = 'medium';
            if ($kind === ThemeImagePrompt::KIND_LOGO) {
                $body['background'] = 'transparent';
            }
        } elseif (str_contains($lower, 'dall-e-3')) {
            $body['quality'] = 'standard';
        }

        return $body;
    }

    /** v10 `downloadImageSafe:6014`：仅 https + 公网主机；v11 经 `SafeHttpClient`，补 10MB 上限。 */
    private function download(string $url): string
    {
        $url = trim($url);
        if (strncasecmp($url, 'https://', 8) !== 0) {
            throw new ThemeAiImageException('url_not_https');
        }

        try {
            $response = $this->httpClient->get($url, self::MAX_IMAGE_BYTES);
        } catch (BlockedUrlException) {
            throw new ThemeAiImageException('url_blocked');
        } catch (ResponseTooLargeException) {
            throw new ThemeAiImageException('image_too_large');
        } catch (NetworkException) {
            throw new ThemeAiImageException('download_failed');
        }

        // 重定向由 SafeHttpClient 逐跳复检公网主机；终址仍须 https（v10 不跟随重定向，
        // 不会落到 http）。
        if (strncasecmp($response->finalUrl, 'https://', 8) !== 0) {
            throw new ThemeAiImageException('url_not_https');
        }

        return self::assertSize($response->body);
    }

    private static function assertSize(string $bytes): string
    {
        if ($bytes === '') {
            throw new ThemeAiImageException('empty_image');
        }
        if (strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw new ThemeAiImageException('image_too_large');
        }

        return $bytes;
    }

    /** 服务商的错误文案可能回显密钥（如 `Incorrect API key provided: sk-...`）：先去掉密钥与控制字符，再截 240。 */
    private static function scrubMessage(string $message, string $key): string
    {
        if ($key !== '') {
            $message = str_replace($key, SecretMask::MASK, $message);
        }

        return mb_substr(trim(FormatCharGuard::strip($message)), 0, self::ERROR_MESSAGE_MAX);
    }
}
