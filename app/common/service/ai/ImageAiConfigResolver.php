<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use Closure;
use Throwable;

/**
 * AI 生成 Logo/头像的图像凭据解析。逐项照 v10
 * `ThemeDesign::resolveImageAiConfig`（`self-operated-site` 分支 `:5940`）：
 * 图像凭据**独立于**文本凭据——文本模型可能是不支持画图的 Claude，图像必须走
 * OpenAI 兼容的 Images 接口。优先级：
 *
 * 1. `ai_cover`（AI 封面同款配置）：`enabled=true` 且 `api_key` 非空。`api_base`
 *    为空取 `https://api.openai.com/v1`，`model` 为空取 `gpt-image-1`，
 *    `timeout` 钳制到 30–300；
 * 2. `theme_ai`（须 `enabled=true`）的 `image_api_base`/`image_api_key`/`image_model`，
 *    **逐项**为空时回退该 scope 文本端点的 `api_base`/`api_key`（v10 对两项各自
 *    独立判空）；`image_model` 为空取 `gpt-image-1`，`timeout` 钳制到 30–300；
 * 3. 解析不出 base/key：`theme_ai.enabled=false` → {@see ErrorCode::ThemeAiImageDisabled}
 *    （v10 `gen_disabled`），否则 {@see ErrorCode::ThemeAiImageKeyMissing}
 *    （v10 `gen_no_key`）。
 *
 * `ai_cover` scope 读取失败（scope 不存在、读取抛错）一律视为第一级未启用，不向外
 * 抛——#39 的 scope 合并前后本类无需改动即可生效。不回退 `ai` scope（v10 没有）。
 * 密钥只存在于返回数组里，调用方不得写进任务记录或日志。
 */
final class ImageAiConfigResolver
{
    public const DEFAULT_BASE  = 'https://api.openai.com/v1';
    public const DEFAULT_MODEL = 'gpt-image-1';

    /** v10 `resolveImageAiConfig:5964/5978`：`max(30, min(300, timeout))`。 */
    public const TIMEOUT_MIN = 30;
    public const TIMEOUT_MAX = 300;

    /** 缺省超时（v10 `intval(isset(...) ? ... : 120)`）。 */
    private const TIMEOUT_DEFAULT = 120;

    /** @var Closure(string): array<string, mixed> */
    private readonly Closure $scopeReader;

    /**
     * @param (Closure(string): array<string, mixed>)|null $scopeReader 读 scope 的缝，默认走 `ConfigService::get()`；
     *                                                                    测试用它模拟「`ai_cover` scope 不存在」
     */
    public function __construct(ConfigService $configService, ?Closure $scopeReader = null)
    {
        $this->scopeReader = $scopeReader ?? static fn (string $scope): array => $configService->get($scope);
    }

    /**
     * @return array{base: string, key: string, model: string, timeout: int, source: string}
     *
     * @throws ApiException theme_ai_image_disabled / theme_ai_image_key_missing
     */
    public function resolve(): array
    {
        $cover = $this->readOptionalScope('ai_cover');
        if (($cover['enabled'] ?? false) === true && trim((string) ($cover['api_key'] ?? '')) !== '') {
            $base  = trim((string) ($cover['api_base'] ?? ''));
            $model = trim((string) ($cover['model'] ?? ''));

            return [
                'base'    => rtrim($base !== '' ? $base : self::DEFAULT_BASE, '/'),
                'key'     => trim((string) $cover['api_key']),
                'model'   => $model !== '' ? $model : self::DEFAULT_MODEL,
                'timeout' => self::clampTimeout($cover['timeout'] ?? self::TIMEOUT_DEFAULT),
                'source'  => 'ai_cover',
            ];
        }

        $theme = ($this->scopeReader)('theme_ai');
        if (($theme['enabled'] ?? false) !== true) {
            throw new ApiException(ErrorCode::ThemeAiImageDisabled);
        }

        $imageBase = trim((string) ($theme['image_api_base'] ?? ''));
        $imageKey  = trim((string) ($theme['image_api_key'] ?? ''));
        $base      = $imageBase !== '' ? $imageBase : trim((string) ($theme['api_base'] ?? ''));
        $key       = $imageKey  !== '' ? $imageKey : trim((string) ($theme['api_key'] ?? ''));
        if ($base === '' || $key === '') {
            throw new ApiException(ErrorCode::ThemeAiImageKeyMissing);
        }

        $model = trim((string) ($theme['image_model'] ?? ''));

        return [
            'base'    => rtrim($base, '/'),
            'key'     => $key,
            'model'   => $model !== '' ? $model : self::DEFAULT_MODEL,
            'timeout' => self::clampTimeout($theme['timeout'] ?? self::TIMEOUT_DEFAULT),
            'source'  => 'theme_ai',
        ];
    }

    private static function clampTimeout(mixed $value): int
    {
        return max(self::TIMEOUT_MIN, min(self::TIMEOUT_MAX, (int) (is_scalar($value) ? $value : self::TIMEOUT_DEFAULT)));
    }

    /**
     * 读 scope 失败（scope 不存在等）返回空数组，调用方按「未启用」处理。
     *
     * @return array<string, mixed>
     */
    private function readOptionalScope(string $scope): array
    {
        try {
            return ($this->scopeReader)($scope);
        } catch (Throwable) {
            return [];
        }
    }
}
