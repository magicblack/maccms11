<?php

declare(strict_types=1);

namespace app\common\service\template;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use League\Flysystem\StorageAttributes;
use think\facade\Filesystem;

/**
 * 对象存储 `templates/{dir}/` 前缀的列举与删除，供
 * {@see TemplateDeleteService} 与 {@see TemplateBuiltinSiteClearService} 共用。
 */
final class TemplatePackageStorage
{
    /**
     * 一次列举、一次删除、一次复核：前缀为空直接按 `$emptyError` 失败，不再让调用方先列举一遍
     * 。
     *
     * @return array{deleted_objects: int}
     */
    public function deleteDirPrefix(string $dir, ErrorCode $emptyError = ErrorCode::TemplateNotInstalled): array
    {
        $prefix = TemplatePackageKeys::dirPrefix($dir) . '/';
        $keys   = $this->objectKeys($prefix);
        if ($keys === []) {
            throw new ApiException($emptyError);
        }

        Filesystem::disk('s3')->deleteDirectory($prefix);
        if ($this->objectKeys($prefix) !== []) {
            throw new ApiException(ErrorCode::DependencyUnavailable);
        }

        return ['deleted_objects' => count($keys)];
    }

    /** @return list<string> */
    public function objectKeys(string $prefix): array
    {
        $keys = [];
        /** @var StorageAttributes $item */
        foreach (Filesystem::disk('s3')->listContents($prefix, true) as $item) {
            if ($item->isFile()) {
                $keys[] = $item->path();
            }
        }

        return $keys;
    }
}
