<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\cache\RawRedis;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\PageCacheInvalidator;
use app\common\service\search\MeiliSyncService;
use app\common\service\upload\RemoteUploadService;
use app\common\service\upload\UploadService;
use app\common\util\Clock;
use think\cache\Driver;
use think\facade\Cache;
use think\facade\Db;
use Throwable;

/** Movie-only AI cover workflow. */
final class VodAiCoverService
{
    private const MINUTE_LIMIT = 5;
    private const HOUR_LIMIT   = 50;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly Clock $clock,
        private readonly AiImageClient $imageClient,
        private readonly ?UploadService $uploadService = null,
        private readonly ?RemoteUploadService $remoteUploadService = null,
        private readonly ?PageCacheInvalidator $pageCache = null,
        private readonly ?MeiliSyncService $meili = null,
    ) {
    }

    /** @return array{vod_id:int,prompt:string,pic:string,pic_thumb:string,pic_original:string} */
    public function prepare(int $id, string $extraPrompt = ''): array
    {
        $config = (array) $this->configService->get('ai_cover');
        if (!(bool) ($config['enabled'] ?? false)) {
            throw new ApiException(ErrorCode::AiCoverDisabled);
        }
        if (trim((string) ($config['api_key'] ?? '')) === '') {
            throw new ApiException(ErrorCode::AiCoverKeyMissing);
        }
        $vod = Db::name('vod')->where('id', $id)->find();
        if (!is_array($vod)) {
            throw new ApiException(ErrorCode::NotFound);
        }
        return [
            'vod_id'       => $id,
            'prompt'       => self::buildPrompt($vod, (string) ($config['prompt_suffix'] ?? ''), $extraPrompt),
            'pic'          => (string) ($vod['pic'] ?? ''),
            'pic_thumb'    => (string) ($vod['pic_thumb'] ?? ''),
            'pic_original' => (string) ($vod['pic_original'] ?? ''),
        ];
    }

    public function consumeRateLimit(int $adminId): void
    {
        if ($adminId <= 0) {
            throw new ApiException(ErrorCode::AiCoverRateLimited);
        }
        $minute = (int) floor($this->clock->now() / 60);
        $hour   = (int) floor($this->clock->now() / 3600);
        $store  = Cache::store('redis');
        $this->increment($store, "ai_cover:rate:minute:{$adminId}:{$minute}", self::MINUTE_LIMIT, 70);
        try {
            $this->increment($store, "ai_cover:rate:hour:{$adminId}:{$hour}", self::HOUR_LIMIT, 3700);
        } catch (Throwable $e) {
            RawRedis::run($store, static function (\Redis $handler) use ($store, $adminId, $minute): void {
                $handler->decr($store->getCacheKey("ai_cover:rate:minute:{$adminId}:{$minute}"));
            });
            throw $e;
        }
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{result:array{pic:string,pic_thumb:string,pic_original:string},output_tokens:int}
     */
    public function generate(array $payload): array
    {
        $config    = (array) $this->configService->get('ai_cover');
        $generated = $this->imageClient->generate($config, (string) ($payload['prompt'] ?? ''));
        $pic       = (string) $generated['result']['pic'];
        $stored    = $this->storeImage($pic, (int) $payload['vod_id']);
        $id        = (int) $payload['vod_id'];
        $current   = Db::name('vod')->where('id', $id)->find();
        if (!is_array($current)) {
            return $generated;
        }
        // v10 VodAiCover.php:231：只有生成了新缩略图才写 pic_thumb，否则保留原值。
        $update = ['pic' => $stored['pic']];
        if ($stored['pic_thumb'] !== '') {
            $update['pic_thumb'] = $stored['pic_thumb'];
        }
        if (trim((string) ($current['pic_original'] ?? '')) === '' && trim((string) ($current['pic'] ?? '')) !== '') {
            $update['pic_original'] = (string) $current['pic'];
        }
        Db::name('vod')->where('id', $id)->update($update);
        $this->invalidate($id, (int) ($current['type_id'] ?? 0));
        $generated['result'] = ['pic' => $stored['pic'], 'pic_thumb' => (string) ($update['pic_thumb'] ?? ($current['pic_thumb'] ?? '')), 'pic_original' => (string) ($update['pic_original'] ?? ($current['pic_original'] ?? ''))];
        return $generated;
    }

    /** @return array{pic:string,pic_thumb:string,pic_original:string} */
    public function revert(int $id): array
    {
        $vod = Db::name('vod')->where('id', $id)->find();
        if (!is_array($vod)) {
            throw new ApiException(ErrorCode::NotFound);
        }
        $original = trim((string) ($vod['pic_original'] ?? ''));
        if ($original === '') {
            throw new ApiException(ErrorCode::AiCoverOriginalMissing);
        }
        Db::name('vod')->where('id', $id)->where('pic_original', $original)->update(['pic' => $original, 'pic_original' => '']);
        $this->invalidate($id, (int) ($vod['type_id'] ?? 0));
        return ['pic' => $original, 'pic_thumb' => (string) ($vod['pic_thumb'] ?? ''), 'pic_original' => ''];
    }

    /** @param array<string,mixed> $vod */
    public static function buildPrompt(array $vod, string $suffix = '', string $extra = ''): string
    {
        $parts = ['Title: ' . self::clip((string) ($vod['name'] ?? $vod['vod_name'] ?? ''), 200)];
        foreach ([['sub', 'vod_sub', 'Subtitle', 120], ['vod_class', 'vod_class', 'Genre', 120], ['area', 'vod_area', 'Region', 40], ['year', 'vod_year', 'Year', 10]] as [$key, $legacyKey, $label, $max]) {
            $value = (string) ($vod[$key] ?? $vod[$legacyKey] ?? '');
            if (trim($value) !== '') {
                $parts[] = $label . ': ' . self::clip($value, (int) $max);
            }
        }
        $summary = (string) ($vod['blurb'] ?? $vod['vod_blurb'] ?? $vod['content'] ?? $vod['vod_content'] ?? '');
        if ($summary !== '') {
            $parts[] = 'Summary: ' . self::clip(strip_tags($summary), 400);
        }
        $prompt = "Create a vertical cinematic poster illustration. No text or watermark.\n" . implode("\n", $parts);
        foreach ([$suffix, $extra] as $addition) {
            if (trim($addition) !== '') {
                $prompt .= "\n\n" . self::clip($addition, 700);
            }
        }
        return self::clip($prompt, 3900);
    }

    private function increment(Driver $store, string $key, int $limit, int $ttl): void
    {
        $count = RawRedis::run($store, static function (\Redis $handler) use ($store, $key, $ttl): int {
            return (int) $handler->eval("local n=redis.call('INCR',KEYS[1]); if n==1 then redis.call('EXPIRE',KEYS[1],ARGV[1]) end; return n", [$store->getCacheKey($key), (string) $ttl], 1);
        });
        if ($count > $limit) {
            throw new ApiException(ErrorCode::AiCoverRateLimited);
        }
    }

    /** @return array{pic:string,pic_thumb:string} */
    private function storeImage(string $pic, int $id): array
    {
        if (str_starts_with($pic, 'data:')) {
            $comma = strpos($pic, ',');
            $bytes = $comma === false ? '' : base64_decode(substr($pic, $comma + 1), true);
            if (!is_string($bytes) || $bytes === '') {
                throw new ApiException(ErrorCode::AiCoverResponseInvalid);
            }
            if ($this->uploadService === null) {
                throw new ApiException(ErrorCode::AiCoverResponseInvalid);
            }
            // ：同 v10 `VodAiCover.php:217-219`，主图与缩略图都过上传驱动；存库取 `file`（驱动地址的 mac: 形态，没有驱动时即 path）。
            $row = $this->uploadService->publish($this->uploadService->storeGeneratedImage($bytes, 1, $id, true));
            return ['pic' => (string) ($row['file'] ?? $row['path'] ?? ''), 'pic_thumb' => self::firstThumb($row)];
        }
        if (str_starts_with($pic, 'https://')) {
            if ($this->remoteUploadService !== null) {
                $row = $this->remoteUploadService->fetch($pic, 1, $id, true);
                return ['pic' => (string) ($row['file'] ?? $row['path'] ?? $pic), 'pic_thumb' => self::firstThumb($row)];
            }

            throw new ApiException(ErrorCode::AiCoverResponseInvalid);
        }
        throw new ApiException(ErrorCode::AiCoverResponseInvalid);
    }

    /**
     * v10 取 `makethumb()` 的第一张（VodAiCover.php:207）；`upload.thumb` 关闭或生成失败时 `thumbs` 为空 → 空串。
     *
     * @param array<string,mixed> $row
     */
    private static function firstThumb(array $row): string
    {
        $thumbs = $row['thumbs'] ?? [];

        return is_array($thumbs) && is_array($thumbs[0] ?? null) ? (string) ($thumbs[0]['file'] ?? $thumbs[0]['path'] ?? '') : '';
    }

    private function invalidate(int $id, int $category): void
    {
        if ($this->pageCache !== null) {
            $this->pageCache->invalidateContent('vod', $id, $category > 0 ? $category : null);
        }
        if ($this->meili !== null) {
            $this->meili->syncOne(1, $id);
        }
    }

    private static function clip(string $value, int $max): string
    {
        $value = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value);
        return mb_substr($value, 0, $max);
    }
}
