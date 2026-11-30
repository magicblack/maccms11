<?php

declare(strict_types=1);

namespace app\common\service\update;

/**
 * 已下载并通过大小/摘要校验的制品，落在系统临时目录（协议允许的「临时目录」）。
 * 调用方必须 `delete()`；本对象不持有任何跨请求状态。
 */
final class DownloadedArtifact
{
    public function __construct(
        public readonly string $path,
        public readonly int $size,
        public readonly string $sha256,
    ) {
    }

    public function delete(): void
    {
        if ($this->path !== '' && is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
