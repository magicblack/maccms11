<?php

declare(strict_types=1);

namespace app\common\service\upload;

use app\common\filesystem\driver\Aws;
use RuntimeException;
use think\facade\Filesystem;
use Throwable;

/**
 * `AnnexStorageProbeInterface` 的默认实现（阶段 18T「图片本地化与附件
 * 台账工具」计划 §2）：`exists()`/`size()` 走既有 `Filesystem::disk()`
 * 接口（同 `IntegrityManifestService::exists()` 的 try/catch 收窄写法）；
 * `list()` 需要按前缀分页、带 `ContinuationToken`，Flysystem 的通用
 * `listContents()` 不暴露这层控制，改走 `Aws::s3Client()` 直接发
 * `ListObjectsV2`——与 `ObjectStorageUsageProbe` 完全同一处理方式（
 * 该类文档「HTTP 超时」一节详细记录了为什么不能经过共享 adapter 的
 * `listContents()`）。
 */
final class AnnexStorageProbe implements AnnexStorageProbeInterface
{
    public function exists(string $disk, string $path): bool
    {
        try {
            return Filesystem::disk($disk)->fileExists($path);
        } catch (Throwable $e) {
            throw new AnnexStorageUnreachableException($e);
        }
    }

    public function size(string $disk, string $path): ?int
    {
        try {
            if (!Filesystem::disk($disk)->fileExists($path)) {
                return null;
            }

            return (int) Filesystem::disk($disk)->fileSize($path);
        } catch (Throwable $e) {
            throw new AnnexStorageUnreachableException($e);
        }
    }

    public function list(string $disk, string $prefix, ?string $continuationToken, int $maxKeys): array
    {
        $adapter = Filesystem::disk($disk);
        if (!$adapter instanceof Aws) {
            // 同 ObjectStorageUsageProbe 的既定处理：非 Aws 驱动没有
            // ListObjectsV2 语义，真走到这里说明磁盘配置被改成了别的
            // 驱动，属于配置错误，不是"存储不可达"，直接抛出交给上层
            // 处理，不静默返回空列表。
            throw new RuntimeException("{$disk} 磁盘驱动不是预期的 Aws 类型，无法分页列举对象，实际类型：" . $adapter::class);
        }

        try {
            $options = [
                'Bucket'  => $adapter->bucketName(),
                'Prefix'  => $prefix,
                'MaxKeys' => $maxKeys,
            ];
            if ($continuationToken !== null) {
                $options['ContinuationToken'] = $continuationToken;
            }

            $result = $adapter->s3Client()->listObjectsV2($options);

            $keys = [];
            /** @var mixed $contentsRaw */
            $contentsRaw = $result->get('Contents');
            $contents    = is_array($contentsRaw) ? $contentsRaw : [];
            foreach ($contents as $item) {
                if (!is_array($item) || !isset($item['Key'])) {
                    continue;
                }

                $keys[] = ['path' => (string) $item['Key'], 'size' => (int) ($item['Size'] ?? 0)];
            }

            $nextToken = (bool) $result->get('IsTruncated') ? (string) $result->get('NextContinuationToken') : null;

            return ['keys' => $keys, 'next_token' => $nextToken];
        } catch (Throwable $e) {
            throw new AnnexStorageUnreachableException($e);
        }
    }
}
