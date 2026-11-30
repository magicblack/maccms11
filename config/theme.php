<?php
// +----------------------------------------------------------------------
// | 模板目录（阶段 12「后台管理全集」计划任务包 12G「模板与页面配置」）
// +----------------------------------------------------------------------
// 不可变默认值（规范第四章：配置文件只放不可变默认值）。`app\common\service\
// TemplateListService` 用它定位扫描哪个目录下的一级子目录作为"可用模板"；
// 空串表示使用应用根目录下的 `theme/`（生产环境恒为此路径，`theme/` 内容
// 随镜像构建产出，多节点间必然一致）。`.env` 里写 `THEME_PATH=...`
// 即可覆盖；进程级环境变量（不改 `.env`）需要按 `think\Env::getEnv()`
// 的既定口径设 `PHP_THEME_PATH`（见 `vendor/topthink/framework/src/
// think/Env.php`），单元测试用 `$app->config->set(['path' => ...],
// 'theme')` 直接改运行时值——三条路径都不需要碰这份文件，也不会碰
// theme/ 本身（前端范围）。
// `compiled_path`：内建主题包 Twig 预编译目录，`php think theme:compile` 构建期写入、运行期只读；
// 空串表示 `app/common/resource/twig-cache/`（随发布包分发，不进库）。
return [
    'path'          => env('THEME_PATH', ''),
    'compiled_path' => env('THEME_COMPILED_PATH', ''),
];
