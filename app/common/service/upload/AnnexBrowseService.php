<?php

declare(strict_types=1);

namespace app\common\service\upload;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use think\facade\Config;
use think\facade\Db;
use think\facade\Filesystem;

/**
 * 按目录浏览附件存储。
 *
 * v11 文件在默认磁盘（对象存储），两棵树：`upload/`（v10 本地目录迁来，对象键 = 原相对路径，见 `UploadFilesStep`）与
 * `uploads/`（v11 上传，见 `UploadService::buildStorageKey()`）。根列出二者中存在的；其余按前缀列一层（不递归）。
 *
 * - 统计同 v10：本层目录数、文件数、文件字节数之和。照 v10 不列 `.htm`/`.html`（v10 的 `index.htm` 占位页）。
 * - 单层最多 {@see MAX_ENTRIES} 项（构造参数可调，供测试用），超过截断并标记 `truncated`（v10 `glob` 无上限，对象存储一层可能很大）。
 * - 文件附带同路径台账行 ID，后台据此按路径删除。
 */
final class AnnexBrowseService
{
    public const ROOTS = ['upload/', 'uploads/'];

    public const MAX_ENTRIES = 2000;

    private const PATH_MAX_BYTES = 512;

    public function __construct(private readonly int $maxEntries = self::MAX_ENTRIES)
    {
    }

    /**
     * @return array{path: string, parent: string|null, dirs: list<array{name: string, path: string}>, files: list<array{name: string, path: string, size: int, modified_at: string|null, annex_id: int|null}>, stats: array{dir_count: int, file_count: int, total_size: int}, truncated: bool}
     */
    public function list(string $path): array
    {
        $disk = Filesystem::disk((string) Config::get('filesystem.default'));

        if ($path === '') {
            $dirs = [];
            foreach (self::ROOTS as $root) {
                if ($disk->directoryExists(rtrim($root, '/'))) {
                    $dirs[] = ['name' => rtrim($root, '/'), 'path' => $root];
                }
            }

            return ['path' => '', 'parent' => null, 'dirs' => $dirs, 'files' => [], 'stats' => ['dir_count' => count($dirs), 'file_count' => 0, 'total_size' => 0], 'truncated' => false];
        }

        self::assertValidPath($path);

        $dirs      = [];
        $files     = [];
        $total     = 0;
        $truncated = false;
        foreach ($disk->listContents(rtrim($path, '/'), false) as $item) {
            if (count($dirs) + count($files) >= $this->maxEntries) {
                $truncated = true;

                break;
            }
            $itemPath = ltrim($item->path(), '/');
            $name     = basename($itemPath);
            if ($item instanceof DirectoryAttributes) {
                $dirs[] = ['name' => $name, 'path' => $itemPath . '/'];
            } elseif ($item instanceof FileAttributes) {
                if (preg_match('/\.html?$/i', $name) === 1) {
                    continue;
                }
                $size     = (int) ($item->fileSize() ?? 0);
                $modified = $item->lastModified();
                $files[]  = ['name' => $name, 'path' => $itemPath, 'size' => $size, 'modified_at' => $modified === null ? null : date(DATE_ATOM, $modified), 'annex_id' => null];
                $total += $size;
            }
        }

        if ($files !== []) {
            $ids = Db::name('annex')->whereIn('path', array_column($files, 'path'))->column('id', 'path');
            foreach ($files as $i => $file) {
                $files[$i]['annex_id'] = isset($ids[$file['path']]) ? (int) $ids[$file['path']] : null;
            }
        }
        usort($dirs, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        usort($files, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $trimmed = rtrim($path, '/');
        $parent  = str_contains($trimmed, '/') ? substr($trimmed, 0, (int) strrpos($trimmed, '/') + 1) : '';

        return [
            'path'      => $path,
            'parent'    => $parent,
            'dirs'      => $dirs,
            'files'     => $files,
            'stats'     => ['dir_count' => count($dirs), 'file_count' => count($files), 'total_size' => $total],
            'truncated' => $truncated,
        ];
    }

    /**
     * 只允许浏览两棵上传树：以 `upload/` 或 `uploads/` 开头、以 `/` 结尾，不含 `..`/`.` 段、空段、反斜杠、控制字符，≤512 字节。
     * 同 v10 `file()` 拒 `..@` 的口径，防止越出上传目录列出对象存储里的其它对象（数据库备份、主题文件等）。
     */
    public static function assertValidPath(string $path): void
    {
        $ok = strlen($path) <= self::PATH_MAX_BYTES
            && str_ends_with($path, '/')
            && (str_starts_with($path, 'upload/') || str_starts_with($path, 'uploads/'))
            && preg_match('/[\x00-\x1f\x7f\\\\]/', $path) !== 1;
        if ($ok) {
            foreach (explode('/', rtrim($path, '/')) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..') {
                    $ok = false;

                    break;
                }
            }
        }
        if (!$ok) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }
}
