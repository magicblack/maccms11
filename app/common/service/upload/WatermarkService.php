<?php

declare(strict_types=1);

namespace app\common\service\upload;

use app\common\service\ConfigService;

/** 统一消费 watermark 配置的图片重编码入口。 */
final class WatermarkService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly ImageRecoder $imageRecoder,
        private readonly WatermarkAssetService $assetService,
    ) {
    }

    /** @return array{bytes: string, ext: string, mime: string}|null */
    public function recode(string $bytes, string $mime, int $quality, bool $preserveOriginal = false): ?array
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->configService->get('watermark');
        if ($preserveOriginal && (($config['enabled'] ?? false) !== true || (($config['mode'] ?? 'text') === 'text' && trim((string) ($config['content'] ?? '')) === ''))) {
            $ext = ImageRecoder::MIME_TO_EXT[$mime] ?? null;
            return $ext === null ? null : ['bytes' => $bytes, 'ext' => $ext, 'mime' => $mime];
        }

        if (($config['enabled'] ?? false) === true && ($config['mode'] ?? 'text') === 'image') {
            $config['image_bytes'] = $this->assetService->load((int) $config['image_annex_id']);
        }

        return $this->imageRecoder->recodeWithWatermark($bytes, $mime, $quality, $config);
    }
}
