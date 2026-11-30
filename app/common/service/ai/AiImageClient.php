<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\SafeHttpClient;

/** OpenAI-compatible image generation client. */
final class AiImageClient
{
    public function __construct(
        private readonly SafeHttpClient $httpClient,
        private readonly AiOutboundTransportInterface $transport = new CurlAiTransport(),
    ) {
    }

    /**
     * @param array<string,mixed> $config
     * @return array{result:array{pic:string,pic_thumb:string,pic_original:string},output_tokens:int}
     */
    public function generate(array $config, string $prompt): array
    {
        $base  = rtrim((string) ($config['api_base'] ?? ''), '/');
        $key   = trim((string) ($config['api_key'] ?? ''));
        $model = trim((string) ($config['model'] ?? 'gpt-image-1'));
        if ($base === '' || $key === '') {
            throw new ApiException(ErrorCode::AiCoverKeyMissing);
        }
        $endpoint      = $base . '/images/generations';
        [, $host, $ip] = $this->httpClient->validateForSend($endpoint);
        $body          = [
            'model'  => $model,
            'prompt' => $prompt,
            'n'      => 1,
            'size'   => self::size((string) ($config['size'] ?? '1024x1536')),
        ];
        if (self::usesQuality($model)) {
            $body['quality'] = self::quality($model, (string) ($config['quality'] ?? 'medium'));
        }
        $response = $this->transport->send(
            $endpoint,
            $host,
            $ip,
            ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $key],
            (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            5.0,
            max(1.0, (float) ($config['timeout'] ?? 120)),
        );
        $decoded = json_decode($response->body, true);
        if ($response->status >= 400 || !is_array($decoded) || !is_array($decoded['data'] ?? null) || !isset($decoded['data'][0])) {
            throw new ApiException(ErrorCode::AiCoverResponseInvalid);
        }
        $item = $decoded['data'][0];
        $pic  = (string) ($item['url'] ?? '');
        if ($pic === '' && isset($item['b64_json']) && is_string($item['b64_json'])) {
            $raw = base64_decode($item['b64_json'], true);
            if ($raw === false || $raw === '') {
                throw new ApiException(ErrorCode::AiCoverResponseInvalid);
            }
            $pic = 'data:image/png;base64,' . base64_encode($raw);
        }
        if ($pic === '') {
            throw new ApiException(ErrorCode::AiCoverResponseInvalid);
        }

        return ['result' => ['pic' => $pic, 'pic_thumb' => '', 'pic_original' => ''], 'output_tokens' => (int) ($decoded['usage']['output_tokens'] ?? 0)];
    }

    private static function size(string $size): string
    {
        return match (strtolower(trim($size))) {
            '1024x1792'                                                         => '1024x1536',
            '1792x1024'                                                         => '1536x1024',
            '1024x1024', '1024x1536', '1536x1024', '512x512', '256x256', 'auto' => strtolower(trim($size)),
            default                                                             => '1024x1536',
        };
    }

    private static function usesQuality(string $model): bool
    {
        $model = strtolower($model);
        return str_contains($model, 'gpt-image') || str_contains($model, 'dall-e-3');
    }

    private static function quality(string $model, string $quality): string
    {
        $quality = strtolower(trim($quality));
        if (str_contains(strtolower($model), 'dall-e-3')) {
            return in_array($quality, ['hd', 'standard'], true) ? $quality : 'standard';
        }
        return match ($quality) {
            'low', 'medium', 'high', 'auto' => $quality,
            'hd'                            => 'high',
            'standard'                      => 'medium',
            default                         => 'medium',
        };
    }
}
