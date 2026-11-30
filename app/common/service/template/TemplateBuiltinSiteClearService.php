<?php

declare(strict_types=1);

namespace app\common\service\template;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\TemplateListService;

/**
 * 内建模板清空对象存储站点数据：
 * 删掉 `templates/{dir}/` 全部对象，
 * 失效动态包索引并丢弃本节点物化缓存。
 */
final class TemplateBuiltinSiteClearService
{
    public function __construct(
        private readonly TemplateListService $templateListService,
        private readonly TemplatePackageStorage $packageStorage,
        private readonly DynamicTemplatePackRegistry $registry,
        private readonly DynamicTemplatePackCache $packCache,
        private readonly TemplateCacheInvalidationService $cacheInvalidation,
    ) {
    }

    /**
     * @return array{dir: string, deleted_objects: int}
     */
    public function clear(string $dir): array
    {
        if (!TemplateListService::isValidName($dir) || str_starts_with($dir, '_')) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!in_array($dir, $this->templateListService->builtinList(), true)) {
            if (!$this->templateListService->exists($dir)) {
                throw new ApiException(ErrorCode::TemplateInvalid);
            }

            throw new ApiException(ErrorCode::TemplateClearBuiltinOnly);
        }
        try {
            $result = $this->packageStorage->deleteDirPrefix($dir, ErrorCode::TemplateSiteDataEmpty);
        } catch (\Throwable $e) {
            // 删除是破坏性的：失败也可能已经删掉一部分对象，索引与本地物化副本不能继续指向旧版本。
            $this->invalidateAfterDeletion($dir);

            throw $e;
        }
        $this->invalidateAfterDeletion($dir);

        return ['dir' => $dir, 'deleted_objects' => $result['deleted_objects']];
    }

    private function invalidateAfterDeletion(string $dir): void
    {
        $this->registry->invalidate();
        $this->packCache->discardLocalPack($dir);
        //  审核 P1：恢复前可能已缓存了覆盖层渲染的整页 HTML；
        // 删除 S3 后必须像旧的 commitVersion() 一样按包失效在用站点的页面缓存，
        // 否则下一次请求仍命中旧页面（且其中 URL 指向已删除的资产）。
        $this->cacheInvalidation->invalidateForPack($dir);
    }
}
