<?php

declare(strict_types=1);

namespace app\common\service\content;

use Exception;
use think\facade\Config;
use think\facade\Filesystem;

/**
 * 本站默认磁盘图片的物理删除，与"该 URL 是否属于本站磁盘"判定。远程 URL
 * 不删；删除失败只记 warning 日志，不抛异常、不回滚调用方的删除事务。
 *
 * 抽取自 `VodService::deleteOwnDiskImages()`/`ownDiskPath()`/
 * `ownDiskPublicUrlPrefix()`（阶段 3A「文章核心」计划做法第 0 节）；行为
 * 逐字保持不变，`ownDiskPublicUrlPrefix()` 同时供列表筛选 `pic=external`
 * 复用同一处配置读取。
 */
final class DiskImageCleaner
{
    /**
     * @param array<int, string> $urls
     */
    public function deleteOwnDiskImages(array $urls): void
    {
        foreach (array_unique($urls) as $url) {
            if ($url === '') {
                continue;
            }

            $path = $this->ownDiskPath($url);
            if ($path === null) {
                continue;
            }

            try {
                Filesystem::disk()->delete($path);
            } catch (Exception $e) {
                trace('内容物理删除清理图片失败: ' . $e->getMessage(), 'warning');
            }
        }
    }

    /**
     * 判断 `$url` 是否属于本站默认磁盘（按配置的公开 URL 前缀），是则返回
     * 磁盘内相对路径，否则（外链）返回 `null`——不调用删除。
     */
    public function ownDiskPath(string $url): ?string
    {
        $publicUrl = $this->ownDiskPublicUrlPrefix();

        if ($publicUrl === '' || !str_starts_with($url, $publicUrl)) {
            return null;
        }

        return ltrim(substr($url, strlen($publicUrl)), '/');
    }

    /**
     * 本站默认磁盘的公开 URL 前缀（`ownDiskPath()` 判断物理删除清理范围、
     * 列表筛选 `pic=external` 共用同一处配置读取）。
     */
    public function ownDiskPublicUrlPrefix(): string
    {
        $disk = (string) Config::get('filesystem.default');

        return (string) Config::get('filesystem.disks.' . $disk . '.url');
    }
}
