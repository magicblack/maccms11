<?php
// +----------------------------------------------------------------------
// | 后台界面（admin-ui）构建产物入口目录（阶段 18O「首个管理员与后台
// | 界面入口」计划）
// +----------------------------------------------------------------------
// 不可变默认值（规范第四章：配置文件只放不可变默认值）。空串表示使用
// 应用根目录下的 `public/admin/`（`admin-ui/vite.config.ts` 的
// `outDir`，构建产物，随镜像构建产出，不进仓库——见 .gitignore 的
// `/public/admin/`）。单元/集成测试用
// `$app->config->set(['path' => $tmpDir], 'adminui')` 注入夹具目录，
// 与 `config/theme.php`（`TemplateListService::basePath()`）同一口径，
// 不需要真的往 `public/` 下落文件。
return [
    'path' => env('ADMIN_UI_PATH', ''),
];
