<?php
// +----------------------------------------------------------------------
// | v10 迁移 CLI 配置（阶段 2E1 计划）
// +----------------------------------------------------------------------

return [
    // v10 站点根目录：用于读取 application/extra/{vodplayer,vodserver,voddowner}.php
    // 与 static/player/<from>.js。`php think v10:migrate/precheck` 的
    // `--v10-root=<path>` 命令行参数优先于这里的配置；两者都未提供，或目录不
    // 存在，player/play_server/downloader 三个迁移步骤各自报
    // `v10_site_root_missing` 并跳过，不影响其它步骤（阶段 2E1 计划「做法」第 1 条）。
    'v10_site_root' => env('V10_SITE_ROOT', ''),
];
