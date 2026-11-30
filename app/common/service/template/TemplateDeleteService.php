<?php

declare(strict_types=1);

namespace app\common\service\template;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\TemplateListService;
use think\facade\Db;

/**
 * 删除整个模板包：删掉对象存储 `templates/{dir}/` 前缀下的全部对象
 * （`current.json`、`manifest/`、`provenance/`、`files/`、`draft.json`、`published.json`、`history/`），再失效动态包索引
 * （市场「本地已安装」缓存与它同一个 `template_pack` 域，一并失效）。
 *
 * 拒绝顺序（任何一条命中都不触碰对象存储）：
 * 1. `dir` 不合规（{@see TemplateListService::isValidName()}，或 `_` 开头的保留名）→ 422 `validation_failed`；
 * 2. 内建模板（`theme/{dir}` 随代码发布，含被在线编辑「提升」成动态包的内建包——删掉对象存储那份等于悄悄回退成内建版本，
 *    不是「删除」）→ 409 `template_builtin_undeletable`；
 * 3. 正在使用：默认站点 `template.active` / `template.mobile_active`，或任一站群站点（含已停用的，重新启用就会引用它）的
 *    `template_dir` / `mob_template_dir` → 409 `template_in_use`；
 * 4. 对象存储里没有这个包 → 404 `template_not_installed`。
 *
 * 各节点 `runtime/theme_packages/{dir}/` 下物化过的本地副本不在这里清：那是可丢弃的节点缓存（版本号即目录名，同名重装是新版本，
 * 不会读到旧文件），由 {@see DynamicTemplatePackCache} 自己的回收处理。
 *
 * 已知限制：与「同一时刻启用这个包」之间没有锁（启用先预热再写指针与 `template.active`），窗口内同时发生时可能启用一个刚被删的包，
 * 重新安装即恢复；两者都是站长手工操作。
 */
final class TemplateDeleteService
{
    public function __construct(
        private readonly TemplateListService $templateListService,
        private readonly ConfigService $configService,
        private readonly DynamicTemplatePackRegistry $registry,
        private readonly TemplatePackageStorage $packageStorage,
    ) {
    }

    /**
     * @return array{dir: string, deleted_objects: int}
     */
    public function delete(string $dir): array
    {
        if (!TemplateListService::isValidName($dir) || str_starts_with($dir, '_')) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($this->isBuiltin($dir)) {
            throw new ApiException(ErrorCode::TemplateBuiltinUndeletable);
        }
        if ($this->isInUse($dir)) {
            throw new ApiException(ErrorCode::TemplateInUse);
        }

        try {
            $result = $this->packageStorage->deleteDirPrefix($dir, ErrorCode::TemplateNotInstalled);
        } catch (\Throwable $e) {
            //  审核 P2：部分删除失败时同样先失效索引，避免继续指向半删的版本。
            $this->registry->invalidate();

            throw $e;
        }
        $this->registry->invalidate();

        return ['dir' => $dir, 'deleted_objects' => $result['deleted_objects']];
    }

    /** `theme/{dir}` 存在（内建模板）。 */
    public function isBuiltin(string $dir): bool
    {
        return in_array($dir, $this->templateListService->builtinList(), true);
    }

    public function isInUse(string $dir): bool
    {
        return in_array($dir, $this->inUseDirs(), true);
    }

    /**
     * 正在被使用的包名：默认站点 `template.active` / `template.mobile_active`，以及任一站群站点（含已停用的，重新启用就会引用它）的
     * `template_dir` / `mob_template_dir`。
     *
     * @return list<string>
     */
    public function inUseDirs(): array
    {
        $template = $this->configService->get('template');
        $dirs     = [(string) $template['active'], (string) $template['mobile_active']];
        foreach (Db::name('site')->field('template_dir, mob_template_dir')->select()->toArray() as $row) {
            $dirs[] = (string) $row['template_dir'];
            $dirs[] = (string) $row['mob_template_dir'];
        }

        return array_values(array_unique(array_filter($dirs, static fn (string $dir): bool => $dir !== '')));
    }

}
