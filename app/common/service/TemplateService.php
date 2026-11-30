<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\service\template\TemplateDeleteService;
use app\common\service\template\TemplatePackageService;

/**
 * `GET /admin/templates`（阶段 12「后台管理全集」计划任务包 12G）：把
 * `TemplateListService` 的清单与 `ConfigService::get('template')` 当前生效
 * 的 `active` 值拼成一份"带高亮"的列表，供后台下拉框直接渲染，不需要前端
 * 自己再发一次配置读请求做 diff。
 *
 * 依赖方向：本类依赖 `TemplateListService` 与 `ConfigService`；
 * `ConfigService` 反过来依赖 `TemplateListService`（校验 `active` 是否在
 * 清单内）——不依赖本类，因此不构成循环依赖。
 */
final class TemplateService
{
    public function __construct(
        private readonly TemplateListService $templateListService,
        private readonly ConfigService $configService,
        private readonly TemplateDeleteService $templateDeleteService,
        private readonly TemplatePackageService $templatePackageService,
    ) {
    }

    /**
     * ：`builtin`（`theme/` 内建包，不能删）、`in_use`（默认站点或站群站点正在用，不能删），供后台置灰删除按钮。
     * ：`site_changes`——内建包上站点改过哪些文件、是覆盖层还是旧的整包副本（见 `TemplatePackageService::siteChanges()`）。
     *
     * @return array<int, array{name: string, is_active: bool, builtin: bool, in_use: bool, site_changes: array{mode: string, files: list<array{path: string, change: string}>}|null}>
     */
    public function list(): array
    {
        $active  = (string) $this->configService->get('template')['active'];
        $builtin = $this->templateListService->builtinList();
        $inUse   = $this->templateDeleteService->inUseDirs();

        return array_map(
            fn (string $name): array => [
                'name'         => $name,
                'is_active'    => $name === $active,
                'builtin'      => in_array($name, $builtin, true),
                'in_use'       => in_array($name, $inUse, true),
                'site_changes' => in_array($name, $builtin, true) ? $this->templatePackageService->siteChanges($name) : null,
            ],
            $this->templateListService->list(),
        );
    }
}
