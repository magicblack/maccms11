<?php

declare(strict_types=1);

// admin 应用路由。约定见  第十章。

use app\admin\middleware\AdminAuth;
use app\admin\middleware\AdminPermission;
use app\admin\middleware\PluginInstalled;
use think\facade\Route;

Route::get('plugin-market', 'PluginMarket/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin_market.read');
Route::post('plugin-market/install', 'PluginMarket/install')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin_market.install');
Route::get('plugin-market/:slug/versions', 'PluginMarket/versions')->pattern(['slug' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin_market.read');
Route::post('plugin-market/:slug/rollback', 'PluginMarket/rollback')->pattern(['slug' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin_market.install');
Route::post('plugin-market/refresh', 'PluginMarket/refresh')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin_market.read');

// 应用根路径（存活探针）：`config/route.php` 的 `url_route_must` 为 true（安全硬性
// 要求，见该文件注释），未显式声明的路径一律 404——原先 `/` 命中的是 ThinkPHP 的
// 控制器自动解析（`Index::index()`），强制路由后必须显式声明，否则首页 404
// （2026-09-17 发布 <部署服务器> 时实测：release.sh 的健康检查探 `/` 得 404）。
// 只回骨架 JSON，无鉴权需求。
Route::get('/', 'Index/index')->completeMatch();

// 鉴权三端点（docs/contracts/openapi.yaml admin-auth 标签、计划决策 6）
Route::post('auth/login', 'Auth/login');
Route::post('auth/logout', 'Auth/logout')->middleware(AdminAuth::class);
Route::get('auth/me', 'Auth/me')->middleware(AdminAuth::class);
// 钩子点"后台登录页数据"的落点（阶段 18「插件体系」计划任务包 18A）：
// 免鉴权，只回插件贡献的数据，见 Auth::loginPage() 类文档。
Route::get('auth/login-page', 'Auth/loginPage')->completeMatch();
// 管理员自助改密码（阶段 7「用户与账号」计划任务包 7C，协调者裁定并入
// 本包）：只要求登录，不挂权限点中间件——任何管理员都能改自己的密码。
Route::put('auth/password', 'Auth/updatePassword')->completeMatch()->middleware(AdminAuth::class);
// 锁屏解锁：校验当前管理员密码，登录即可用（锁屏就是为已登录会话准备的）。
Route::post('auth/unlock', 'Auth/unlock')->completeMatch()->middleware(AdminAuth::class);

// 后台管理员账号管理（docs/contracts/admin-admins.md，阶段 12「后台管理
// 全集」计划任务包 12A）。权限点二选一：只读 `admin.read`，创建/改基本
// 信息与权限点/改口令/改状态共用 `admin.update`，删除单独 `admin.delete`。
// 全部显式 completeMatch()，理由同上文 `types`/`users` 等既有路由注释
// （route_complete_match=false）。
Route::get('admins', 'Admin/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'admin.read');
Route::post('admins', 'Admin/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'admin.update');
Route::get('admins/:id', 'Admin/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'admin.read');
Route::put('admins/:id', 'Admin/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'admin.update');
Route::delete('admins/:id', 'Admin/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'admin.delete');
Route::put('admins/:id/password', 'Admin/updatePassword')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'admin.update');
Route::put('admins/:id/status', 'Admin/updateStatus')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'admin.update');
// 权限点目录，能查看管理员的就能看目录。
Route::get('permissions', 'Permission/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'admin.read');

// 分类管理（docs/contracts/openapi.yaml admin-type 标签，2026-09-11 计划「分类切片」）
// 全局 route_complete_match=false（config/route.php），短路由会前缀匹配更长的
// 路径（'types' 匹配 'types/1'，'types/:id' 匹配 'types/:id/i18n/:lang'）——
// 独立审核第一轮 P3.14：全部 types 相关路由统一显式 completeMatch()，
// 收紧到精确路径，多余路径段一律 404，不会被短路由前缀命中。
// ：内容编辑页（影片/文章/漫画/网址的列表与编辑页）打开时要读的查找数据
// ——分类树、扩展字段选项、标签、上传限制——只凭对应内容模块的读/新增/修改权限即可
// 读取，同 v10 `Vod::info()` 在内容控制器里直接取好分类与各下拉（只授予 `vod/info`
// 的管理员分类下拉照样完整可用）。只放宽列表类 GET，这些资源的写权限不变。
// 内容模块权限点集合 = `vod`/`art`/`manga`/`website` 的 `.read`/`.create`/`.update`；播放器、服务器组、下载器只有
// 影片编辑页的播放源/下载源用到，只放给 `vod.*`。权限串写成字面量（不用变量拼接），
// `AdminPermissionIssue833Test` 按字面量扫描路由上的全部权限点。
Route::get('types', 'Type/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.read|vod.read|vod.create|vod.update|art.read|art.create|art.update|manga.read|manga.create|manga.update|website.read|website.create|website.update');
Route::get('types/duplicates', 'Type/duplicates')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.read');
Route::post('types/duplicates/clean', 'Type/cleanDuplicates')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.delete');
Route::get('types/:id', 'Type/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.read');
Route::post('types', 'Type/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.create');
Route::put('types/:id', 'Type/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.update');
Route::delete('types', 'Type/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.delete');
Route::patch('types/batch', 'Type/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.update');
Route::patch('types/status', 'Type/status')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.update');
// ：转移内容（v10 `admin/Type::move()`）。
Route::post('types/move', 'Type/move')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.update');
Route::put('types/:id/i18n/:lang', 'Type/i18n')->pattern(['id' => '\d+', 'lang' => '[a-zA-Z-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.update');
Route::get('types/:id/extend', 'Type/extend')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'type.read');

// 配置入库（docs/contracts/openapi.yaml admin-config/admin-options/admin-tag/
// admin-class 标签，2026-09-11 计划「阶段 1」）。全部显式 completeMatch()，
// 理由同上（route_complete_match=false，短路由会前缀命中长路径）。
Route::get('config/:scope', 'Config/show')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.read|config_scope.{scope}');
Route::post('plugin-market/upload', 'Plugin/uploadUnsigned')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin_market.install_unsigned');
Route::put('config/:scope', 'Config/update')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.{scope}');

// 主题呈现层配置（阶段 19 任务包 P1-8，对齐总表 P1-8，v10 mctheme.php
// 对应，`docs/contracts/openapi.yaml` admin-config-display 标签）：不走
// 上面的通用 `config/:scope`（`ThemeDisplayConfigService` 存的是嵌套/
// 数组结构，与 `ConfigService::SCOPES` 扁平标量类型系统不兼容，见该
// Service 类文档），单独一组端点、单独一套权限点。
Route::get('config-display/theme', 'ConfigDisplay/theme')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_display.read');
Route::put('config-display/theme', 'ConfigDisplay/updateTheme')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_display.update');
Route::get('config-display/theme-companions', 'ConfigDisplay/themeCompanions')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_display.read');

// 站点图片资产（阶段 19「运维支撑与合规收尾」计划任务包 19Q，v10 功能
// 对齐总表 P1-7）：`site.site_logo`/`site_waplogo`/`site_app_launch_image`
// /`site_banner` 接入 13A `annex` 附件台账，`app\admin\controller\
// SiteImage` 只做 annex 引用登记/解除的编排，权限点沿用上面的
// `config.read`/`config.update`（这几个字段本来就属于 `site` scope）。
// `config/site/images/:field`/`config/site/banner` 都是三段路径，
// `completeMatch()` 下不会与上面的两段通用路由 `config/:scope` 冲突，
// 写法同 `config/mail/test`。
Route::put('config/site/images/:field', 'SiteImage/setImage')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.site');
Route::delete('config/site/images/:field', 'SiteImage/clearImage')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.site');
Route::post('config/site/banner', 'SiteImage/addBanner')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.site');
Route::delete('config/site/banner', 'SiteImage/removeBanner')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.site');

Route::get('options/:key', 'Options/show')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'options.read|vod.read|vod.create|vod.update|art.read|art.create|art.update|manga.read|manga.create|manga.update|website.read|website.create|website.update');
Route::put('options/:key', 'Options/update')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'options.update');

Route::get('tags', 'Tag/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'tag.read|vod.read|vod.create|vod.update|art.read|art.create|art.update|manga.read|manga.create|manga.update|website.read|website.create|website.update');
Route::post('tags', 'Tag/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'tag.create');
Route::put('tags/:id', 'Tag/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'tag.update');
Route::delete('tags', 'Tag/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'tag.delete');

Route::get('classes', 'Klass/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'class.read');
Route::post('classes', 'Klass/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'class.create');
Route::put('classes/:id', 'Klass/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'class.update');
Route::delete('classes', 'Klass/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'class.delete');

// 播放器／播放服务器／下载器字典（docs/contracts/openapi.yaml admin-player/
// admin-play-server/admin-downloader 标签，2026-09-11 计划「阶段 2A」）。
// 全部显式 completeMatch()，理由同上；每个资源内部各 HTTP 方法 + 路径段数
// 的组合互不重叠（index/store/destroy 1 段，show/update 2 段，batch/import
// 2 段但方法不同，export 3 段），注册顺序不影响匹配结果。
Route::get('players', 'Player/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'player.read|vod.read|vod.create|vod.update');
Route::post('players', 'Player/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'player.create');
Route::delete('players', 'Player/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'player.delete');
Route::get('players/:code', 'Player/show')->pattern(['code' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'player.read');
Route::put('players/:code', 'Player/update')->pattern(['code' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'player.update');
Route::patch('players/batch', 'Player/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'player.update');
Route::post('players/import', 'Player/import')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'player.create');
Route::get('players/:code/export', 'Player/export')->pattern(['code' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'player.read');
Route::patch('players/sorts', 'Player/sorts')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'player.update');
Route::post('players/batch-delete', 'Player/batchDelete')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'player.delete');

Route::get('play-servers', 'PlayServer/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'play_server.read|vod.read|vod.create|vod.update');
Route::post('play-servers', 'PlayServer/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'play_server.create');
Route::delete('play-servers', 'PlayServer/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'play_server.delete');
Route::get('play-servers/:code', 'PlayServer/show')->pattern(['code' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'play_server.read');
Route::put('play-servers/:code', 'PlayServer/update')->pattern(['code' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'play_server.update');
Route::patch('play-servers/batch', 'PlayServer/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'play_server.update');
Route::post('play-servers/import', 'PlayServer/import')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'play_server.create');
Route::get('play-servers/:code/export', 'PlayServer/export')->pattern(['code' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'play_server.read');
Route::patch('play-servers/sorts', 'PlayServer/sorts')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'play_server.update');
Route::post('play-servers/batch-delete', 'PlayServer/batchDelete')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'play_server.delete');

Route::get('downloaders', 'Downloader/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'downloader.read|vod.read|vod.create|vod.update');
Route::post('downloaders', 'Downloader/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'downloader.create');
Route::delete('downloaders', 'Downloader/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'downloader.delete');
Route::get('downloaders/:code', 'Downloader/show')->pattern(['code' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'downloader.read');
Route::put('downloaders/:code', 'Downloader/update')->pattern(['code' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'downloader.update');
Route::patch('downloaders/batch', 'Downloader/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'downloader.update');
Route::post('downloaders/import', 'Downloader/import')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'downloader.create');
Route::get('downloaders/:code/export', 'Downloader/export')->pattern(['code' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'downloader.read');
Route::patch('downloaders/sorts', 'Downloader/sorts')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'downloader.update');
Route::post('downloaders/batch-delete', 'Downloader/batchDelete')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'downloader.delete');

// 影片核心（docs/contracts/openapi.yaml admin-vod/admin-vod-audit-rule 标签，
// 2026-09-11 计划「阶段 2B」）。全部显式 completeMatch()，理由同上；
// `vods/recycle`、`vods/restore` 与 `vods/:id` 是不同段数/方法组合，
// 注册顺序不影响匹配结果。
Route::get('vods', 'Vod/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.read');
Route::post('vods', 'Vod/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.create');
Route::get('vods/:id', 'Vod/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.read');
Route::put('vods/:id', 'Vod/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.update');
Route::delete('vods', 'Vod/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.delete');
Route::post('vods/recycle', 'Vod/recycle')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.update');
Route::post('vods/restore', 'Vod/restore')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.update');
// 阶段 2C「影片后台列表筛选与批量操作」计划：批量操作路由只挂 vod.update，
// 含 delete 的请求由 Vod::batch() 按请求体额外判定 vod.delete（见该方法文档）。
// 重复数据一键按重名删除，物理删除，权限 `vod.delete`。
Route::post('vods/dedupe', 'Vod/dedupe')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.delete');
Route::post('vods/batch', 'Vod/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.update');
// ：按筛选批量的后台任务进度；批量生成标签（照 v10 `Manga::batchGenerateTag()`）。
Route::get('vods/batch-tasks/:id', 'Vod/batchTask')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.update');
Route::post('vods/generate-tags', 'Vod/generateTags')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.update');
// 批量导出 / 导入：独立权限点 `vod.export` / `vod.import`，默认不授予任何现有角色
// （v10 这两个动作实际只有超管能用，见 docs/contracts/admin-bulk-io.md）。
// 视频海报管理：已审核有图的影片按推荐等级、点击排序，附已推荐数量。
Route::get('vods/posters', 'Vod/posters')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.read');
Route::get('vods/export', 'Vod/export')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.export');
Route::post('vods/import', 'Vod/import')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.import');
Route::post('vods/replace-flag', 'Vod/replaceFlag')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.update');

Route::get('vod-audit-rules', 'VodAuditRule/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod_audit_rule.read');
Route::post('vod-audit-rules', 'VodAuditRule/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod_audit_rule.create');
Route::put('vod-audit-rules/:id', 'VodAuditRule/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod_audit_rule.update');
Route::delete('vod-audit-rules/:id', 'VodAuditRule/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod_audit_rule.delete');

// 阶段 17「监控与安全」计划任务包 17F「审核规则命中可观测性」：只读子资源，
// 权限点复用 vod_audit_rule.read（不新增权限点，同一域内的只读观测能力）。
Route::get('vod-audit-rules/:id/hits', 'VodAuditRule/hits')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod_audit_rule.read');
Route::get('audit-hits', 'AuditHit/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod_audit_rule.read');

// 文章/小说核心（docs/contracts/openapi.yaml admin-art 标签，2026-09-11 计划
// 「阶段 3A」）。全部显式 completeMatch()，理由同上；art 没有审核/定时发布，
// 没有 replace-flag 路由。
Route::get('arts', 'Art/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.read');
Route::post('arts', 'Art/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.create');
Route::get('arts/:id', 'Art/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.read');
Route::put('arts/:id', 'Art/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.update');
Route::delete('arts', 'Art/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.delete');
Route::post('arts/recycle', 'Art/recycle')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.update');
Route::post('arts/restore', 'Art/restore')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.update');
// 批量操作路由只挂 art.update，含 delete 的请求由 Art::batch() 按请求体额外
// 判定 art.delete（同 Vod::batch()）。
// 重复数据一键按重名删除，物理删除，权限 `art.delete`。
Route::post('arts/dedupe', 'Art/dedupe')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.delete');
Route::post('arts/batch', 'Art/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.update');
// ：按筛选批量的后台任务进度；批量生成标签（照 v10 `Manga::batchGenerateTag()`）。
Route::get('arts/batch-tasks/:id', 'Art/batchTask')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.update');
Route::post('arts/generate-tags', 'Art/generateTags')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.update');
// 批量导出 / 导入：独立权限点 `art.export` / `art.import`，默认不授予任何现有角色
// （v10 这两个动作实际只有超管能用，见 docs/contracts/admin-bulk-io.md）。
Route::get('arts/export', 'Art/export')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.export');
Route::post('arts/import', 'Art/import')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'art.import');

// 漫画核心（docs/contracts/openapi.yaml admin-manga 标签，2026-09-12 计划
// 「阶段 3B」）。全部显式 completeMatch()，理由同上；manga 没有审核/定时
// 发布，没有 replace-flag 路由，形态与 admin-art 完全相同。
Route::get('mangas', 'Manga/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.read');
Route::post('mangas', 'Manga/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.create');
Route::get('mangas/:id', 'Manga/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.read');
Route::put('mangas/:id', 'Manga/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.update');
Route::delete('mangas', 'Manga/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.delete');
Route::post('mangas/recycle', 'Manga/recycle')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.update');
Route::post('mangas/restore', 'Manga/restore')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.update');
// 批量操作路由只挂 manga.update，含 delete 的请求由 Manga::batch() 按请求体
// 额外判定 manga.delete（同 Art::batch()）。
// 重复数据一键按重名删除，物理删除，权限 `manga.delete`。
Route::post('mangas/dedupe', 'Manga/dedupe')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.delete');
Route::post('mangas/batch', 'Manga/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.update');
// ：按筛选批量的后台任务进度；批量生成标签（照 v10 `Manga::batchGenerateTag()`）。
Route::get('mangas/batch-tasks/:id', 'Manga/batchTask')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.update');
Route::post('mangas/generate-tags', 'Manga/generateTags')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.update');
// 批量导出 / 导入：独立权限点 `manga.export` / `manga.import`，默认不授予任何现有角色
// （v10 这两个动作实际只有超管能用，见 docs/contracts/admin-bulk-io.md）。
Route::get('mangas/export', 'Manga/export')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.export');
Route::post('mangas/import', 'Manga/import')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'manga.import');

// 演员/角色后台（docs/contracts/openapi.yaml admin-actor/admin-role 标签，
// 2026-09-12 计划「阶段 4A」）。全部显式 completeMatch()，理由同上；两者
// 都没有审核/定时发布，`role` 额外没有 tag/class（v10 本来没有）。批量端点
// 只做字段批改（`set`），没有 filter/replace/recycle/restore/delete 互斥
// 操作，因此不需要像 Art::batch() 那样按请求体动态判定 delete 权限。
Route::get('actors', 'Actor/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'actor.read');
Route::post('actors', 'Actor/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'actor.create');
Route::get('actors/:id', 'Actor/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'actor.read');
Route::put('actors/:id', 'Actor/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'actor.update');
Route::delete('actors', 'Actor/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'actor.delete');
Route::post('actors/recycle', 'Actor/recycle')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'actor.update');
Route::post('actors/restore', 'Actor/restore')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'actor.update');
Route::post('actors/batch', 'Actor/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'actor.update');

Route::get('roles', 'Role/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'role.read');
Route::post('roles', 'Role/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'role.create');
Route::get('roles/:id', 'Role/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'role.read');
Route::put('roles/:id', 'Role/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'role.update');
Route::delete('roles', 'Role/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'role.delete');
Route::post('roles/recycle', 'Role/recycle')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'role.update');
Route::post('roles/restore', 'Role/restore')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'role.update');
Route::post('roles/batch', 'Role/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'role.update');

// 专题/网址导航后台（docs/contracts/openapi.yaml admin-topic/admin-website
// 标签，2026-09-12 计划「阶段 4B」）。全部显式 completeMatch()，理由同上。
// `topic` 没有 type_id/分类，批量端点只做字段批改（`set`），没有
// filter/replace/recycle/restore/delete 互斥操作，同 Actor::batch()。
Route::get('topics', 'Topic/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'topic.read');
Route::post('topics', 'Topic/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'topic.create');
Route::get('topics/:id', 'Topic/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'topic.read');
Route::put('topics/:id', 'Topic/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'topic.update');
Route::delete('topics', 'Topic/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'topic.delete');
Route::post('topics/recycle', 'Topic/recycle')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'topic.update');
Route::post('topics/restore', 'Topic/restore')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'topic.update');
Route::post('topics/batch', 'Topic/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'topic.update');

Route::get('websites', 'Website/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'website.read');
Route::post('websites', 'Website/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'website.create');
Route::get('websites/:id', 'Website/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'website.read');
Route::put('websites/:id', 'Website/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'website.update');
Route::delete('websites', 'Website/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'website.delete');
Route::post('websites/recycle', 'Website/recycle')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'website.update');
Route::post('websites/restore', 'Website/restore')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'website.update');
Route::post('websites/repeat/delete', 'Website/deleteRepeats')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'website.delete');
Route::post('websites/batch', 'Website/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'website.update');
// ：按筛选批量的后台任务进度；批量生成标签（照 v10 `Manga::batchGenerateTag()`）。
Route::get('websites/batch-tasks/:id', 'Website/batchTask')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'website.update');
// 网址回链检测：会发起出站请求（经 SafeHttpClient），权限 `website.update`。
Route::post('websites/check-back-link', 'Website/checkBackLink')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'website.update');

// 友情链接（docs/contracts/openapi.yaml admin-link 标签，
// docs/contracts/admin-links.md，阶段 12「后台管理全集」计划任务包
// 12C）。排序与启用禁用通过 PUT 局部字段更新完成，不单独开端点；权限点
// `link.read`/`link.update`/`link.delete`（create 复用 `link.update`，
// 同 `points.update` 覆盖调账既定口径）。
Route::get('links', 'Link/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'link.read');
Route::get('links/:id', 'Link/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'link.read');
Route::post('links', 'Link/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'link.update');
Route::put('links/:id', 'Link/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'link.update');
Route::delete('links/:id', 'Link/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'link.delete');
// 阶段 18R「列表筛选参数与批量操作」计划 #20：批量删除，body 带 ids，段数
// 与 `links/:id`（2 段）不同，注册顺序不影响匹配结果；权限点复用既有
// `link.delete`。
Route::delete('links', 'Link/destroyBatch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'link.delete');
// 阶段 19W「后台运营补齐（二）」计划：批量整行编辑（v10 `Link::batch()`
// 表格式整行提交），段数与 `links/:id`（`\d+` 模式）不同，'batch' 不会
// 命中该模式，注册顺序不影响匹配结果；权限点复用既有 `link.update`。
// 检测回链：会发起出站请求（经 SafeHttpClient），权限 `link.update`。
Route::post('links/check-back-link', 'Link/checkBackLink')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'link.update');
Route::put('links/batch', 'Link/updateBatch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'link.update');

// 播放失败反馈（docs/contracts/openapi.yaml admin-play-fail 标签，
// docs/contracts/admin-links.md「播放失败反馈」一节，阶段 12「后台管理
// 全集」计划任务包 12C）。权限点 `playfail.read`/`playfail.update`
// （批量清理复用 `playfail.update`，同「更新即含破坏性收尾操作」既定
// 口径，如 `website.update` 覆盖 recycle/restore/batch）。
Route::get('play-fails', 'PlayFail/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'playfail.read');
Route::put('play-fails/:id/status', 'PlayFail/updateStatus')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'playfail.update');
Route::post('play-fails/cleanup', 'PlayFail/cleanup')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'playfail.update');
// ：按 ids 删除与清空全表（v10 `Vodplayfail::del()`），同属破坏性收尾操作，复用 `playfail.update`。
Route::delete('play-fails', 'PlayFail/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'playfail.update');
Route::post('play-fails/clear', 'PlayFail/clear')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'playfail.update');
// ：按筛选批量处置（preview 只读、batch 异步任务、batch-tasks 进度）。
// 路由只挂 playfail 权，处置影片的 vod.update 在 PlayFail 控制器内二次判定（仅 playfail 权限拒绝）。
Route::post('play-fails/batch/preview', 'PlayFail/preview')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'playfail.read');
Route::post('play-fails/batch', 'PlayFail/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'playfail.update');
// ：次要路径（当页勾选补刀，≤1000 ids 同步执行）；与上面的 batch/preview 不同段数，不冲突。
Route::post('play-fails/batch/selected', 'PlayFail/batchSelected')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'playfail.update');
Route::get('play-fails/batch-tasks/:id', 'PlayFail/batchTask')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'playfail.update');

// 资源检测日志与启停（docs/contracts/openapi.yaml admin-resource-check，）
Route::get('resource-check/logs', 'ResourceCheck/logs')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'resource_check.read');
Route::get('resource-check/meta', 'ResourceCheck/meta')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'resource_check.read');
Route::get('resource-check/record', 'ResourceCheck/record')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'resource_check.read');
Route::post('resource-check/enable', 'ResourceCheck/enable')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'resource_check.update');
Route::post('resource-check/disable', 'ResourceCheck/disable')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'resource_check.update');

// 多域名绑定（docs/contracts/openapi.yaml admin-domain 标签，阶段 14
// 「SEO、静态化、多域名」计划任务包 14A，v11 取舍 3）。权限点
// `domain.read`/`domain.update`/`domain.delete`（create 复用
// `domain.update`，同 `link.update`/`points.update` 既定口径：计划原文
// 本身也只列了这三个权限点，没有单独的 create 点）。`DELETE` 按路径单个
// 删除，无回收站、无批量端点（domain 是站长手工维护的极小字典表，同
// `link` 既定风格）。
Route::get('domains', 'Domain/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'domain.read');
Route::get('domains/:id', 'Domain/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'domain.read');
Route::post('domains', 'Domain/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'domain.update');
Route::put('domains/:id', 'Domain/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'domain.update');
Route::delete('domains/:id', 'Domain/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'domain.delete');
Route::put('domains/:id/status', 'Domain/updateStatus')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'domain.update');

// 站点属性（docs/contracts/openapi.yaml admin-site 标签，阶段 18W「多站
// （站群）能力」计划任务包 18W-1「数据模型与基础 CRUD」）。权限点
// `site.read`/`site.update`/`site.delete`（create 复用 `site.update`，
// 同 `domain.update`/`link.update` 既定口径）。`DELETE` 按路径单个删除，
// 无回收站；绑定该站点的 `domain` 行（site/mobile）一并删除。
// 请求识别、模板落地、门闸、SEO 集成留给后续批次。
Route::get('sites', 'Site/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'site.read');
Route::get('sites/:id', 'Site/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'site.read');
Route::post('sites', 'Site/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'site.update');
Route::put('sites/:id', 'Site/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'site.update');
Route::delete('sites/:id', 'Site/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'site.delete');
Route::put('sites/:id/status', 'Site/updateStatus')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'site.update');

// 站点批量导入导出（阶段 18W「多站（站群）能力」计划任务包 18W-2「站点
// 导入导出」）。10 段文本格式、字段校验、事务批量写入全在
// `SiteImportExportService`；预览/应用权限同建站点（`site.update`），
// 导出同看站点（`site.read`）。
Route::post('sites/import/preview', 'Site/importPreview')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'site.update');
Route::post('sites/import', 'Site/import')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'site.update');
Route::get('sites/export', 'Site/export')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'site.read');

// 页面缓存清除（docs/contracts/openapi.yaml admin-page-cache 标签，阶段 14
// 「SEO、静态化、多域名」计划任务包 14B，v11 取舍 2）。只有这一个端点，
// 权限点复用 `page_cache.update`（同 `link`/`domain` 既定口径：POST 类
// 动作端点不单独开 create 权限点）。业务逻辑全在
// `app\common\service\PageCacheInvalidator`，本路由/控制器只做入参编排。
Route::post('page-cache/purge', 'PageCache/purge')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'page_cache.update');
// 后台一键清缓存：config / 缓存形状域版本号 +1、页面缓存全量清除、过期搜索缓存清理。
Route::post('cache/clear', 'CacheClear/clear')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cache.clear');
// 顶栏未读提醒（docs/contracts/openapi.yaml admin-unread 标签，，v10 `Index::unread`）：所有登录管理员可调、
// 不设权限点（v10 `index/unread` 人人可用），返回值按 comment.read / gbook.read / playfail.read 过滤。
Route::get('unread', 'Unread/index')->completeMatch()->middleware(AdminAuth::class);
Route::post('unread/read', 'Unread/read')->completeMatch()->middleware(AdminAuth::class);

// 静态生成（docs/contracts/openapi.yaml admin-page-cache 标签，阶段 18
// 「部署编排」计划任务包 18U「静态生成」，前端缺口 #11 #12）："生成"改为
// 按页型预热 `PageCacheService`（方案 B，），与 `purge` 是同一个 `page-cache` 资源上方向相反的
// 两个动作，收在同一个控制器/路由分组下，不新开顶层资源。**没有注册在
// `static/...` 前缀下**——那是后台界面构建产物的保留名
// （`tests/Feature/AdminUiEntryHttpTest.php`「后台界面构建产物保留名」
// dataset，阶段 18O），任何以 `static` 开头的路径都会被那条防线判定为
// 违规。生成选项本身走既有的通用 `GET/PUT /admin/config/static`（配置
// scope 名叫 `static` 不受这条限制——限制的是路由路径，不是配置 scope
// 名），这里不重复声明。
// 权限点：登记预热复用 `page_cache.update`（同 `purge` 一样是写动作，
// 同一个资源不为每个写动作各开一个点）；列表/详情新增 `page_cache.read`
// （该资源此前只有写端点，没有只读端点）。
Route::post('page-cache/warm', 'PageCache/warm')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'page_cache.update');
Route::get('page-cache/warms', 'PageCache/warmIndex')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'page_cache.read');
Route::get('page-cache/warms/:id', 'PageCache/warmShow')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'page_cache.read');

// 直播分类后台（docs/contracts/openapi.yaml admin-live-category 标签，
// 2026-09-12 计划「阶段 4C」）。无回收站、无批量端点，`destroy` 按路径单个
// 删除（不同于 actor/topic/website 的 body ids 批量，理由见 LiveCategory
// 控制器注释）。
Route::get('live-categories', 'LiveCategory/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'live_category.read');
Route::post('live-categories', 'LiveCategory/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'live_category.create');
Route::get('live-categories/:id', 'LiveCategory/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'live_category.read');
Route::put('live-categories/:id', 'LiveCategory/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'live_category.update');
Route::delete('live-categories/:id', 'LiveCategory/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'live_category.delete');

// 直播频道后台（docs/contracts/openapi.yaml admin-live 标签，2026-09-12
// 计划「阶段 4C」）。无回收站，`destroy` 走 body ids 批量（与
// actor/role/topic/website 四个既有模块一致，4C 计划裁定）。
Route::get('lives', 'Live/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'live.read');
Route::post('lives', 'Live/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'live.create');
Route::get('lives/:id', 'Live/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'live.read');
Route::put('lives/:id', 'Live/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'live.update');
Route::delete('lives', 'Live/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'live.delete');
Route::post('lives/batch', 'Live/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'live.update');

// 搜索关键词日志只读查询（docs/contracts/openapi.yaml admin-search-log
// 标签，阶段 5C「关键词日志与热搜」计划）。只读——不新增写端点，`search`
// 配置沿用既有 `GET/PUT /admin/config/search`。
Route::get('search-logs', 'SearchLog/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'search_log.read');
// 刷新热词：同步把 search_query_log 缓冲刷进库，独立权限点，不与 read 共用。
Route::post('search-logs/refresh-hot', 'SearchLog/refreshHot')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'search_log.refresh');

// Meilisearch 索引运维（docs/contracts/openapi.yaml admin-meili 标签，阶段
// 5D-3「后台管理与自检」计划）。`GET/PUT /admin/config/meili`（运维开关
// 参数）不在这里——那两个端点复用既有 `config/:scope` 路由与
// `config.read`/`config.update` 权限点（见该路由注释）；这里是「对 Meili
// 实例真正发起操作」这一层，独立权限点 `meili.read`/`meili.manage`。
Route::get('meili/status', 'Meili/status')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'meili.read');
Route::post('meili/reindex', 'Meili/reindex')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'meili.manage|meili.sync');
// ：一键自检（只读）与初始化索引（建索引 + 下发 settings，不清空）。
Route::get('meili/selfcheck', 'Meili/selfcheck')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'meili.read');
Route::post('meili/setup', 'Meili/setup')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'meili.manage|meili.setup');
Route::post('meili/clear', 'Meili/clear')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'meili.manage');
Route::get('meili/orphan-indexes', 'Meili/orphanIndexes')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'meili.read');
Route::delete('meili/orphan-indexes', 'Meili/destroyOrphanIndexes')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'meili.manage');

// 会员组管理（docs/contracts/openapi.yaml admin-user-group 标签，阶段 7
// 「用户与账号」计划任务包 7A）。简单 CRUD，权限点二选一：只读 `.read`，
// 全部写操作（增/改/删）共用 `.manage`（与既有 `meili.read`/`meili.manage`
// 同一「读/管理」二分粒度，计划正文原话）。
Route::get('user-groups', 'UserGroup/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user_group.read');
Route::post('user-groups', 'UserGroup/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user_group.manage|user_group.edit');
Route::get('user-groups/:id', 'UserGroup/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user_group.read');
Route::put('user-groups/:id', 'UserGroup/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user_group.manage|user_group.edit');
Route::delete('user-groups/:id', 'UserGroup/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user_group.manage|user_group.delete');

// 后台会员管理（docs/contracts/openapi.yaml admin-user 标签，阶段 7「用户
// 与账号」计划任务包 7C）。权限点二选一：只读 `user.read`，改状态/分配组/
// 重置密码共用 `user.manage`。全部显式 completeMatch()，理由同上文
// `types`/`user-groups` 等既有路由注释（route_complete_match=false）。
Route::get('users', 'User/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.read');
// 阶段 19「运维支撑与合规收尾」计划任务包 19S：后台新增会员，业务规则
// 全部在 `AdminUserService::create()`。
Route::post('users', 'User/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.manage|user.edit');
Route::get('users/:id', 'User/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.read');
Route::put('users/:id/status', 'User/updateStatus')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.manage|user.status');
Route::put('users/:id/groups', 'User/updateGroups')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.manage|user.edit');
Route::put('users/:id/password', 'User/resetPassword')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.manage|user.edit');
// 阶段 19S：编辑基础资料（昵称/QQ/邮箱/手机/头像 URL/密保问答/账号名），
// 不含状态/分组/密码/积分（各自专职端点），见 `AdminUserService`
// 类文档「新增/编辑基础资料」一节。
Route::put('users/:id', 'User/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.manage|user.edit');
// ：后台邀请统计（v10 `User::invite`）与某会员的三级分销统计（v10 `User::reward`），只读，
// 沿用会员管理的 `user.read` 权限点。`users/invites` 不会被 `users/:id`（`\d+`）截走。
Route::get('users/invites', 'UserInvite/invites')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.read');
Route::get('users/:id/reward', 'UserInvite/reward')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.read');
// 阶段 18R「列表筛选参数与批量操作」计划 #19：批量改状态，复用单条操作
// 同一个 `user.manage` 权限点与业务规则（封禁必须同步失效会话）。段数与
// `users/:id/status`（3 段）不同，注册顺序不影响匹配结果。
Route::put('users/batch-status', 'User/batchStatus')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.manage|user.status');
// ：v10 后台「一键生成邀请码」，给全部空邀请码会员生成，见 `UserInviteService::generateMissingCodes()`。
Route::post('users/invite-codes', 'User/generateInviteCodes')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.manage');
// 阶段 19S：批量删除，照 v10 直接删（作者 2026-09-25 裁定，撤销此前的
// 财务足迹护栏），见 `AdminUserService` 类文档「批量删除」一节。与
// 阶段 18R 「不提供批量删除」那条旧结论的关系同样写在该节。
Route::delete('users', 'User/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user.manage|user.delete');

// 后台会员行为记录只读列表 + 批量删除（docs/contracts/admin-user-records.md，
// 阶段 18「部署编排」计划任务包 18S，前端缺口 #3）：对应 v10 会员日志
// `ulog`（v11 表名 `user_record`），不是 17E 访问风控日志
// （`GET /admin/access-logs`）。路径跟表名走，不用前端建议的 `ulogs`。
// 权限点 `user_record.read`/`user_record.delete`。删除只接受 `{ids}`，
// 不提供 `{all: true}`。
Route::get('user-records', 'UserRecord/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user_record.read');
Route::delete('user-records', 'UserRecord/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'user_record.delete');

// 后台积分（docs/contracts/admin-points.md，阶段 11「会员变现」计划任务包
// 11A「积分体系与流水台账」）。权限点二选一：只读 `points.read`（单个会员
// 流水、全站流水），人工调账 `points.update`。
Route::get('users/:id/points/ledger', 'Points/userLedger')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'points.read');
Route::post('users/:id/points/adjust', 'Points/adjust')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'points.update');
Route::get('points/ledger', 'Points/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'points.read');

// 后台任务 CRUD（docs/contracts/admin-points.md「任务」一节，阶段 11
// 「会员变现」计划任务包 11B），权限点 `task.read`/`task.create`/
// `task.update`/`task.delete`。
Route::get('tasks', 'Task/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'task.read');
Route::post('tasks', 'Task/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'task.create');
Route::get('tasks/:id', 'Task/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'task.read');
Route::put('tasks/:id', 'Task/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'task.update');
Route::delete('tasks/:id', 'Task/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'task.delete');

// 后台任务记录只读列表 + 批量删除（docs/contracts/admin-points.md「任务
// 记录」一节，阶段 18「部署编排」计划任务包 18S，前端缺口 #2）：
// `task_log` 此前一直没有后台查询/删除入口。权限点 `task_log.read`/
// `task_log.delete`。删除只接受 `{ids}`，不提供 `{all: true}`。
Route::get('task-logs', 'TaskLog/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'task_log.read');
Route::delete('task-logs', 'TaskLog/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'task_log.delete');

// 后台签到里程碑 CRUD（docs/contracts/admin-points.md「签到里程碑」一节，
// 阶段 11「会员变现」计划任务包 11B），权限点 `sign.read`/`sign.create`/
// `sign.update`/`sign.delete`。
Route::get('sign/milestones', 'SignMilestone/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'sign.read');
Route::post('sign/milestones', 'SignMilestone/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'sign.create');
Route::get('sign/milestones/:id', 'SignMilestone/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'sign.read');
Route::put('sign/milestones/:id', 'SignMilestone/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'sign.update');
Route::delete('sign/milestones/:id', 'SignMilestone/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'sign.delete');

// 后台优惠券 CRUD（docs/contracts/admin-coupon.md，阶段 11「会员变现」
// 计划任务包 11D「优惠券 + 秒杀」），权限点
// `coupon.read`/`coupon.create`/`coupon.update`/`coupon.delete`。
Route::get('coupons', 'Coupon/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'coupon.read');
Route::post('coupons', 'Coupon/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'coupon.create');
Route::put('coupons/:id', 'Coupon/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'coupon.update');
Route::delete('coupons/:id', 'Coupon/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'coupon.delete');
// 阶段 19W「后台运营补齐（二）」计划：批量删除，段数与 `coupons/:id` 不同
// （无路径参数），注册顺序不影响匹配结果；权限点复用既有 `coupon.delete`。
Route::delete('coupons', 'Coupon/destroyBatch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'coupon.delete');

// 后台秒杀活动 CRUD（docs/contracts/admin-seckill.md，阶段 11「会员变现」
// 计划任务包 11D「优惠券 + 秒杀」），权限点
// `seckill.read`/`seckill.create`/`seckill.update`/`seckill.delete`。
Route::get('seckills', 'Seckill/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'seckill.read');
Route::post('seckills', 'Seckill/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'seckill.create');
Route::put('seckills/:id', 'Seckill/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'seckill.update');
Route::delete('seckills/:id', 'Seckill/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'seckill.delete');
// 阶段 19W「后台运营补齐（二）」计划：批量删除，段数与 `seckills/:id`
// 不同（无路径参数），注册顺序不影响匹配结果；权限点复用既有
// `seckill.delete`。
Route::delete('seckills', 'Seckill/destroyBatch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'seckill.delete');
// ：批量上架/下架（v10 `Seckill::field()`），`seckills/status` 不是 `\d+`，不会被 `seckills/:id` 截走。
Route::patch('seckills/status', 'Seckill/status')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'seckill.update');

// 资源站采集（docs/contracts/openapi.yaml admin-collect 标签，阶段 8
// 「采集与数据交换」计划 8B）。权限点 `collect.read`/`collect.create`/
// `collect.update`/`collect.delete`/`collect.run`（运行状态机独立于普通
// CRUD 的读写权限，见计划正文）。`collect-runs/:runId` 用独立前缀而不是嵌套在
// `collects/:id/...` 下，避免跟 `collects/:id`（数字 id）产生路径歧义。
Route::get('collects', 'Collect/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.read');
Route::post('collects', 'Collect/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.create');
Route::get('collects/:id', 'Collect/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.read');
Route::put('collects/:id', 'Collect/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.update');
Route::delete('collects/:id', 'Collect/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.delete');
// ：测试未保存的资源站并探测接口格式（v10 `Collect::test()`），不落库。
Route::post('collects/test', 'Collect/test')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.read');
Route::post('collects/:id/test-connection', 'Collect/testConnection')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.read');
// ：浏览远端条目（分页/分类/关键词，v10 `Collect::vod()` 等的 `ac=list`）。
Route::get('collects/:id/remote-items', 'Collect/remoteItems')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.read');
Route::get('collects/:id/categories', 'Collect/categories')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.read');
// 一键同步分类 / 自动绑定（照 v10 ResourceHub::syncTypes/autoBind）：沿用 collect 既有的写权限点。
Route::post('collects/:id/categories/sync', 'Collect/syncCategories')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.update');
Route::post('collects/:id/binding/auto', 'Collect/autoBind')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.update');
Route::put('collects/:id/binding', 'Collect/bind')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.update');
Route::delete('collects/:id/binding', 'Collect/unbind')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.update');

Route::get('collects/:collectId/runs', 'CollectRun/index')->pattern(['collectId' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.read');
Route::post('collects/:collectId/runs', 'CollectRun/store')->pattern(['collectId' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.run');
// ：可续采的运行（每个资源站最近一个中断的运行），资源站列表页的续采入口。
Route::get('collect-runs/resumable', 'CollectRun/resumable')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.read');
Route::get('collect-runs/:runId', 'CollectRun/show')->pattern(['runId' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.read');
Route::post('collect-runs/:runId/cancel', 'CollectRun/cancel')->pattern(['runId' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.run');
Route::post('collect-runs/:runId/resume', 'CollectRun/resume')->pattern(['runId' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'collect.run');

// 自定义规则采集（docs/contracts/openapi.yaml admin-cj 标签，阶段 8「采集
// 与数据交换」计划 8D）。权限点 `cj.read`/`cj.create`/`cj.update`/
// `cj.delete`/`cj.run`（三阶段启动独立于普通 CRUD 的读写权限，同
// `collect.run` 的设计）。暂存内容用独立前缀 `cj-contents`，理由同
// `collect-runs` 那条注释——避免跟 `cj-nodes/:id`（数字 id）产生路径歧义。
Route::get('cj-nodes', 'Cj/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.read');
Route::post('cj-nodes', 'Cj/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.create');
Route::get('cj-nodes/:id', 'Cj/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.read');
// 节点规则导出 / 导入：不落本地文件，规则以 JSON 响应体 / 请求体交换。
Route::get('cj-nodes/:id/export', 'Cj/export')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.read');
Route::post('cj-nodes/import', 'Cj/import')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.create');
Route::post('cj-nodes/preview-url-list', 'Cj/previewUrlList')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.read');
Route::put('cj-nodes/:id', 'Cj/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.update');
Route::delete('cj-nodes/:id', 'Cj/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.delete');
Route::post('cj-nodes/:id/test-url-list', 'Cj/testUrlList')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.read');
Route::post('cj-nodes/:id/test-detail', 'Cj/testDetail')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.read');
Route::post('cj-nodes/:id/fetch-urls', 'Cj/fetchUrls')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.run');
Route::post('cj-nodes/:id/fetch-content', 'Cj/fetchContent')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.run');
Route::post('cj-nodes/:id/publish', 'Cj/publish')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.run');

Route::get('cj-nodes/:nodeId/contents', 'CjContent/index')->pattern(['nodeId' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.read');
Route::get('cj-contents/:id', 'CjContent/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.read');
Route::delete('cj-contents', 'CjContent/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cj.delete');

// 外部数据源与资源中心 + 定时调度（docs/contracts/openapi.yaml admin-ext
// 标签，阶段 8「采集与数据交换」计划任务包 8E）。权限点
// `ext.read`/`ext.create`/`ext.update`/`ext.delete`；资源中心两个端点复用
// `ext.read`（列表）/`ext.create`（加入采集本质是创建一条 collect 记录）。
Route::get('ext-providers', 'ExtProvider/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.read');
Route::post('ext-providers', 'ExtProvider/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.create');
Route::get('ext-providers/:id', 'ExtProvider/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.read');
Route::put('ext-providers/:id', 'ExtProvider/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.update');
Route::delete('ext-providers/:id', 'ExtProvider/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.delete');

Route::get('ext-sync-jobs', 'ExtSyncJob/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.read');
Route::post('ext-sync-jobs', 'ExtSyncJob/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.create');
Route::get('ext-sync-jobs/:id', 'ExtSyncJob/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.read');
Route::put('ext-sync-jobs/:id', 'ExtSyncJob/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.update');
Route::delete('ext-sync-jobs/:id', 'ExtSyncJob/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.delete');

Route::get('resource-center/providers', 'ResourceCenter/providers')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.read');
Route::post('resource-center/providers/:id/add-to-collect', 'ResourceCenter/addToCollect')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.create');
// 阶段 18N-A「资源站中心对齐 v10」：云端目录 + 按 URL 检测 + 从目录一键
// 加入采集，权限点复用同上（见 app\admin\controller\ResourceCenter 类文档）。
Route::get('resource-center/catalog', 'ResourceCenter/catalog')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.read');
Route::post('resource-center/check', 'ResourceCenter/check')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.read');
Route::post('resource-center/catalog/add-to-collect', 'ResourceCenter/catalogAddToCollect')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.create');
Route::post('resource-center/auto-player', 'ResourceCenter/autoPlayer')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'player.create');
// ：卡片按 URL 一键操作，需要时自动建采集行（ext.create），再要求各动作自身的写权限点（链式，全部满足）。
Route::post('resource-center/sync-types', 'ResourceCenter/syncTypes')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.create')->middleware(AdminPermission::class, 'collect.update');
Route::post('resource-center/auto-config', 'ResourceCenter/autoConfig')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.create')->middleware(AdminPermission::class, 'collect.update')
    ->middleware(AdminPermission::class, 'player.create');
Route::post('resource-center/add-timing', 'ResourceCenter/addTiming')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.create')->middleware(AdminPermission::class, 'custom_schedule_task.create');
Route::post('resource-center/quick-collect', 'ResourceCenter/quickCollect')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ext.create')->middleware(AdminPermission::class, 'collect.update')
    ->middleware(AdminPermission::class, 'player.create');

// 评论管理（docs/contracts/openapi.yaml admin-comment 标签，阶段 9「互动与
// 社交」计划任务包 9B）。权限点 `comment.read`/`comment.update`/
// `comment.delete`。
Route::get('comments', 'Comment/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'comment.read');
// 单条评论查看 / 编辑。
Route::get('comments/:id', 'Comment/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'comment.read');
Route::put('comments/:id', 'Comment/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'comment.update');
Route::post('comments/audit', 'Comment/audit')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'comment.update');
Route::post('comments/block', 'Comment/block')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'comment.update');
Route::delete('comments', 'Comment/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'comment.delete');

// 后台来路访问记录。新增权限点
// `visit.read`/`visit.delete`。
Route::get('visits', 'Visit/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'visit.read');
Route::delete('visits', 'Visit/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'visit.delete');

// 关注 + 私信 + 动态流只读查看（docs/contracts/openapi.yaml
// admin-follow/admin-pm/admin-feed 标签，阶段 9「互动与社交」计划任务包
// 9E）。权限点统一 `social.read`（派单原文：三域共用一个后台只读权限点）。
Route::get('follows', 'Follow/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'social.read');
Route::get('pm', 'Pm/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'social.read');
// 私信批量删除 / 批量设置状态。
Route::delete('pm', 'Pm/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'social.delete');
Route::patch('pm/status', 'Pm/status')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'social.update');
Route::get('feed', 'Feed/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'social.read');
// 关注/动态流批量删除（阶段 19「运维支撑与合规收尾」计划任务包 19S，
// 对应 v10 `Follow::del()`/`Dynamics::del()`）。新增权限点
// `social.delete`——同域名下「读/删」二分，不复用 `social.read`（见
// `FollowService` 类文档「批量删除」一节）。`Pm` 域本批次未涉及，不新增
// `social.delete` 之外的其它权限点。
Route::delete('follows', 'Follow/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'social.delete');
Route::delete('feed', 'Feed/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'social.delete');
// 关注批量设置状态 / 强制取关。权限点 `social.update`
// （新增，同域名下读/改/删三分，同 19S 引入 `social.delete` 的做法）。
Route::patch('follows/status', 'Follow/status')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'social.update');
// 留言板管理（docs/contracts/openapi.yaml admin-gbook 标签，阶段 9「互动与
// 社交」计划任务包 9C）。权限点 `gbook.read`/`gbook.update`/`gbook.delete`。
Route::get('gbook', 'Gbook/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'gbook.read');
Route::get('gbook/:id', 'Gbook/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'gbook.read');
Route::put('gbook/:id', 'Gbook/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'gbook.update');
Route::post('gbook/:id/reply', 'Gbook/reply')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'gbook.update');
Route::post('gbook/approve', 'Gbook/approve')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'gbook.update');
Route::post('gbook/reject', 'Gbook/reject')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'gbook.update');
Route::delete('gbook', 'Gbook/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'gbook.delete');

// 分享日志只读列表（docs/contracts/openapi.yaml admin-share 标签，阶段 9
// 「互动与社交」计划任务包 9C）。权限点 `share.read`。
Route::get('share-logs', 'ShareLog/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'share.read');
Route::delete('share-logs', 'ShareLog/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'share.delete');
// 弹幕管理（docs/contracts/openapi.yaml admin-danmaku 标签，阶段 9「互动与
// 社交」计划任务包 9D）。权限点 `danmaku.read`/`danmaku.update`/
// `danmaku.delete`。
Route::get('danmaku', 'Danmaku/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'danmaku.read');
Route::post('danmaku/audit', 'Danmaku/audit')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'danmaku.update');
Route::post('danmaku/block', 'Danmaku/block')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'danmaku.update');
Route::delete('danmaku', 'Danmaku/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'danmaku.delete');

// 聊天室管理（docs/contracts/openapi.yaml admin-chatroom 标签，阶段 9「互动
// 与社交」计划任务包 9D）。权限点 `chatroom.read`/`chatroom.update`/
// `chatroom.delete`。禁言（`mute`）复用 `chatroom.update`——同「审核/屏蔽」
// 一样属于对聊天室内容/参与者的管理动作，不单独开权限点。
Route::get('chatroom/messages', 'Chatroom/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'chatroom.read');
Route::post('chatroom/audit', 'Chatroom/audit')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'chatroom.update');
Route::post('chatroom/block', 'Chatroom/block')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'chatroom.update');
Route::delete('chatroom/messages', 'Chatroom/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'chatroom.delete');
Route::post('chatroom/mute', 'Chatroom/mute')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'chatroom.update');
// 9D 独立审核 P2-1 返工：手动解禁，同样复用 `chatroom.update`（同「禁言」
// 一样属于对参与者的管理动作）。`:userId` 收紧到纯数字，同仓库内其它
// `:id` 路由参数口径（如 `vod-audit-rules/:id`）。
Route::delete('chatroom/mutes/:userId', 'Chatroom/unmute')->pattern(['userId' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'chatroom.update');

// 通知管理（docs/contracts/openapi.yaml admin-notify 标签，阶段 10「通知
// 体系」计划任务包 10A）。权限点 `notify.read`/`notify.create`/
// `notify.delete`。发广播（`user_id=0`）在 Service 内部限频（`SocialRateLimiter`
// 域 `notify_broadcast`），路由层不额外处理。
Route::get('notifications', 'Notification/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'notify.read');
Route::post('notifications', 'Notification/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'notify.create');
Route::delete('notifications/:id', 'Notification/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'notify.delete');
// /#811：批量删除 / 删除全部广播、设为已读（v10 `Notify::del()`/`field()`）。
Route::delete('notifications', 'Notification/batchDestroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'notify.delete');
Route::patch('notifications/:id', 'Notification/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'notify.update');

// 邮件通道（docs/contracts/openapi.yaml admin-mail 标签、docs/contracts/
// admin-mail.md，阶段 10「通知体系」计划任务包 10B）。`GET/PUT
// /admin/config/mail` 复用既有通用 `config/:scope` 路由（本文件顶部，权限
// 点 `config.read`/`config.update`），本包只新增连通性测试与流水只读列表。
// `config/mail/test` 是三段路径，`completeMatch()` 下不会被通用两段路由
// `config/:scope` 命中，注册顺序不影响匹配结果。
Route::post('config/mail/test', 'Config/testMail')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.mail');
Route::get('mail-logs', 'MailLog/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'mail.read');
// 短信通道（docs/contracts/openapi.yaml admin-sms 标签、docs/contracts/
// admin-sms.md，阶段 10「通知体系」计划任务包 10C + 阶段 13 任务包 13C）。
// `GET/PUT /admin/config/sms` 复用既有通用 `config/:scope` 路由（本文件
// 顶部），本条是 `admin-sms.md` 原先记录的"范围取舍：不做连通性测试端点"
// 由 13C 补齐的新增端点，写法同上面 `config/mail/test`。
Route::post('config/sms/test', 'Config/testSms')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.sms');
// ：v10 `configpush` 的「生成 VAPID 密钥」与 `test_cache`。三段路径不会被通用 `config/:scope` 命中。
Route::post('config/webpush/vapid-keys', 'WebpushVapid/generate')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.webpush');
Route::post('system/cache-ping', 'SystemCache/ping')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.site');
// Web Push 批次管理（docs/contracts/openapi.yaml admin-push 标签，阶段 10
// 「通知体系」计划任务包 10D）。权限点 `push.read`/`push.create`。创建只
// 落 `status=0` 一行，实际投递由 `php think push:dispatch-due` 定时触发。
Route::get('push-queues', 'PushQueue/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'push.read');
Route::post('push-queues', 'PushQueue/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'push.create');
Route::get('push-queues/:id', 'PushQueue/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'push.read');
// 卡密管理（docs/contracts/admin-trade.md，阶段 11「会员变现」计划任务包
// 11C）。权限点 `card.manage`（批量生成）/`card.read`（列表）。支付方式
// 密钥配置复用既有 `config/:scope` 路由（`scope=pay`），不单独开端点。
Route::post('cards/batch', 'Card/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'card.manage');
Route::get('cards', 'Card/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'card.read');
// 阶段 19W「后台运营补齐（二）」计划：CSV 导出（筛选参数与 `Card/index`
// 同一套）、批量删除（v10 `Card::del()` 的多 id 语义，不做 v10 的 `all`
// 全量删除分支——见计划文档「范围外」）。`export` 段不是数字，与
// `cards/:id`（本文件未声明该路由）无冲突。
Route::get('cards/export', 'Card/export')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'card.read');
Route::delete('cards', 'Card/destroyBatch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'card.delete');

// 积分商城商品字典（docs/contracts/admin-points.md「积分商城」一节，
// 阶段 11「会员变现」计划任务包 11E「积分商城 + 提现」）。权限点
// `mall.read`/`mall.create`/`mall.update`/`mall.delete`。
Route::get('mall/goods', 'MallGoods/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'mall.read');
Route::post('mall/goods', 'MallGoods/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'mall.create');
Route::put('mall/goods/:id', 'MallGoods/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'mall.update');
// ：按 ids 批量删（v10 `MallGoods::del()`）。
Route::delete('mall/goods', 'MallGoods/batchDestroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'mall.delete');
Route::delete('mall/goods/:id', 'MallGoods/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'mall.delete');

// 积分商城订单查询与实物发货登记（11E）。权限点
// `mall.order.read`/`mall.order.manage`。
Route::get('mall/orders', 'MallOrder/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'mall.order.read');
Route::post('mall/orders/:id/complete', 'MallOrder/complete')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'mall.order.manage');

// 提现审核（docs/contracts/admin-points.md「提现」一节，11E）。权限点
// `cash.read`/`cash.manage`。审核链路的状态机（条件更新防止同一笔被审
// 两次）与积分冻结/解冻/结算全部在 `CashService`，见该类文档。
Route::get('cash', 'Cash/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cash.read');
// ：批量审核通过（v10 `Cash::audit()` 按 ids）
Route::post('cash/approve', 'Cash/approveBatch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cash.manage');
Route::post('cash/:id/approve', 'Cash/approve')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cash.manage');
Route::post('cash/:id/reject', 'Cash/reject')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cash.manage');

// 定时任务管理（docs/contracts/openapi.yaml admin-schedule 标签、
// docs/contracts/admin-schedules.md，阶段 12「后台管理全集」计划任务包
// 12F，取舍 7）。`key` 只匹配注册表 key 的命名形状（小写字母+下划线），
// 未登记的 key 由 ScheduleService 判定后统一 404 not_found，不在路由层
// 拦截。手动触发独立权限点 `schedule.run`，不与 `schedule.read` 共用。
Route::get('schedules', 'Schedule/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'schedule.read');
Route::post('schedules/:key/run', 'Schedule/run')->pattern(['key' => '[a-z_]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'schedule.run');
Route::get('schedules/:key/runs', 'Schedule/runs')->pattern(['key' => '[a-z_]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'schedule.read');
// 单任务启停：独立权限点 `schedule.toggle`，只对登记时声明可停用的任务生效。
Route::put('schedules/:key/enabled', 'Schedule/setEnabled')->pattern(['key' => '[a-z_]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'schedule.toggle');
// 数据库管理（docs/contracts/admin-database.md，阶段 12「后台管理全集」
// 计划任务包 12D）。权限点：只读 `database.read`；表级维护
// `database.maintain`（v11 取舍 1，白名单 optimize/repair/analyze +
// 表名校验，不提供任意 SQL 执行入口）；备份的创建/列表/详情/删除
// `database.backup`；还原是独立且危险度最高的权限点 `database.restore`
// （v11 取舍 4，不与备份共用）。
Route::get('database/tables', 'Database/tables')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'database.read');
Route::get('database/columns', 'Database/columns')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'database.read');
Route::post('database/maintain', 'Database/maintain')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'database.maintain|database.optimize|database.repair');
Route::post('database/backups', 'Database/createBackup')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'database.backup|database.export');
Route::get('database/backups', 'Database/listBackups')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'database.read');
Route::get('database/backups/:id', 'Database/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'database.read');
Route::delete('database/backups/:id', 'Database/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'database.backup|database.backup_delete');
Route::post('database/backups/:id/restore', 'Database/restore')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'database.restore');
// 「执行 SQL 语句」：不挂 AdminPermission 权限点——控制器内判定超级管理员
// （`hasPermission('*')`）并要求二次密码，见 `Database` 控制器类文档。
Route::post('database/sql', 'Database/sql')->completeMatch()
    ->middleware(AdminAuth::class);
Route::get('database/sql-logs', 'Database/sqlLogs')->completeMatch()
    ->middleware(AdminAuth::class);

// 模板与页面配置（docs/contracts/openapi.yaml admin-template 标签、
// docs/contracts/admin-template.md，阶段 12「后台管理全集」计划任务包
// 12G，只出契约 + 最小后端支撑）。可用模板清单权限点 `template.read`；
// 当前生效模板的读写复用既有通用 `config/:scope` 路由（本文件顶部，
// scope=template，权限点 config.read/config.update），不单独开端点。
// 模板市场：目录、刷新、安装、启用已安装的模板包版本。
Route::get('template-market', 'TemplateMarket/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template_market.read');
Route::post('template-market/refresh', 'TemplateMarket/refresh')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template_market.read');
Route::post('template-market/install', 'TemplateMarket/install')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template_market.install');
Route::post('template-market/activate', 'TemplateMarket/activate')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template_market.activate');
Route::get('templates', 'Template/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.read');
// ：删除整个模板包（对象存储 `templates/{dir}/` 前缀），内建 / 正在使用的拒绝。
Route::delete('templates/:dir', 'Template/destroy')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.delete');
//  / #1964：内建包恢复为内建版本（清空对象存储 `templates/{dir}/` 站点数据，回落磁盘内建）。
Route::post('templates/:dir/restore-builtin', 'Template/restoreBuiltin')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.file.write');

// 模板包目录浏览 + 在线编辑 + 广告位管理（docs/contracts/openapi.yaml
// admin-template 标签，阶段 19「模板/主题管理」计划任务包 TPL-1，设计
// 文档  第 3.1/3.2/
// 3.5/4 节）。`relpath` 用 `.+` 贪婪匹配（同 `app/web/route/route.php`
// `player/:file` 的既有先例），允许含 `/`；历史/回滚两个端点改走独立
// 资源名 `file-history`（`path` 走查询参数/请求体），不与
// `files/<relpath>` 共用前缀，避免贪婪正则产生歧义（见
// `app\admin\controller\TemplateFile` 类文档）。
Route::get('templates/:dir/files', 'TemplateFile/tree')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.file.read');
Route::get('templates/:dir/file-history', 'TemplateFile/history')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.file.read');
Route::post('templates/:dir/file-history/rollback', 'TemplateFile/rollback')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.file.write');
Route::get('templates/:dir/files/<relpath>', 'TemplateFile/show')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}', 'relpath' => '.+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.file.read');
Route::put('templates/:dir/files/<relpath>', 'TemplateFile/save')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}', 'relpath' => '.+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.file.write');
Route::delete('templates/:dir/files/<relpath>', 'TemplateFile/destroy')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}', 'relpath' => '.+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.file.write');

Route::get('templates/:dir/ads', 'TemplateAds/index')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.ads.read');
Route::put('templates/:dir/ads/:name', 'TemplateAds/save')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}', 'name' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.ads.write');
Route::delete('templates/:dir/ads/:name', 'TemplateAds/destroy')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}', 'name' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'template.ads.write');

// 可视化主题设计器 A 段（docs/contracts/openapi.yaml admin-theme-design 标签、
// docs/contracts/admin-theme-design.md， TPL-3）。草稿/发布/历史/预览
// 令牌的存储与口径见 `app\common\service\themedesign\ThemeDesignService`。
Route::get('theme-design/:dir/draft', 'ThemeDesign/draft')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_design.read');
Route::put('theme-design/:dir/draft', 'ThemeDesign/saveDraft')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_design.write');
Route::post('theme-design/create-from-preset', 'ThemeDesign/createFromPreset')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_design.publish');
Route::post('theme-design/:dir/publish', 'ThemeDesign/publish')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_design.publish');
Route::get('theme-design/:dir/history', 'ThemeDesign/history')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_design.read');
Route::post('theme-design/:dir/rollback', 'ThemeDesign/rollback')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_design.write');
Route::post('theme-design/:dir/activate', 'ThemeDesign/activate')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_design.publish');
Route::get('theme-design/:dir/preview', 'ThemeDesign/preview')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_design.read');
Route::get('theme-design/:dir/page-builder/catalog', 'ThemeDesign/pageBuilderCatalog')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_design.read');
Route::post('theme-design/:dir/page-builder/init-page', 'ThemeDesign/pageBuilderInitPage')->pattern(['dir' => '[A-Za-z0-9_-]{1,60}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_design.write');

// 仪表板（docs/contracts/openapi.yaml admin-dashboard 标签、
// docs/contracts/admin-dashboard.md，阶段 12「后台管理全集」计划任务包
// 12B，取舍 6）。只读 Valkey 缓存，聚合数据由 `dashboard:refresh` 命令
// （已登记进 ScheduleRegistry，key `dashboard_refresh`）定期刷写。
Route::get('dashboard/summary', 'Dashboard/summary')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'dashboard.read');
// 主题 AI（，TPL-5 PR B1，路径 A：generate-design / detect /
// generate-apply + 任务轮询；generate-image 见 #27）。权限点：detect 与任务轮询只要
// theme_ai.generate；会**创建或原地发布主题**的 generate-design（任务内落库）与
// generate-apply（同步）额外叠加设计器的 theme_design.write + theme_design.publish——
// 否则仅持有 theme_ai.generate 的管理员能绕过设计器权限发布主题（审核 P1-2）。
Route::post('theme-ai/generate-design', 'ThemeAi/generateDesign')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_ai.generate')
    ->middleware(AdminPermission::class, 'theme_design.write')->middleware(AdminPermission::class, 'theme_design.publish');
Route::post('theme-ai/detect', 'ThemeAi/detect')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_ai.generate');
Route::post('theme-ai/generate-apply', 'ThemeAi/generateApply')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_ai.generate')
    ->middleware(AdminPermission::class, 'theme_design.write')->middleware(AdminPermission::class, 'theme_design.publish');
Route::post('theme-ai/generate-image', 'ThemeAi/generateImage')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_ai.generate');
Route::get('theme-ai/tasks/:id', 'ThemeAi/task')->pattern(['id' => '\\d{1,20}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'theme_ai.generate');
// 欢迎页趋势聚合：同样只读 Valkey 快照，原复用
// dashboard.read；快照由 dashboard:refresh 命令同一次执行内写（不新增定时任务）。
// ：欢迎页是每个管理员登录后的落点，v10 `Base.php:111` 对所有管理员隐式放行 `index/welcome`、
// `Index::welcome()` 对所有人展示这些统计；欢迎页卡片的这三个只读端点照 v10 只要登录。站点概览、升级检查等 v11 新增的仍按权限点。
Route::get('dashboard/trends', 'Dashboard/trends')->completeMatch()
    ->middleware(AdminAuth::class);
Route::get('dashboard/welcome', 'Dashboard/welcome')->completeMatch()
    ->middleware(AdminAuth::class);
Route::get('system/about', 'SystemAbout/show')->completeMatch()
    ->middleware(AdminAuth::class);
// 在线升级检查。
Route::get('system/update-check', 'SystemUpdateCheck/show')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'dashboard.read');
// 官方安全更新：
// 查看只复用 dashboard.read；检查/暂存/安装/策略各自独立权限点，安装权限不因能看首页而获得。
Route::get('system/update-status', 'SystemUpdate/status')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'dashboard.read');
Route::post('system/update-check/refresh', 'SystemUpdate/refresh')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'update.check');
Route::post('system/update/stage', 'SystemUpdate/stage')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'update.stage');
Route::post('system/update/install', 'SystemUpdate/install')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'update.install');
Route::post('system/update/cancel', 'SystemUpdate/cancel')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'update.install');
Route::post('system/update/policy', 'SystemUpdate/policy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'update.policy');
// 待执行的数据库迁移与执行入口：仅超级管理员，控制器内判定（同 `database/sql`），不新增权限点。
Route::get('system/migrations', 'SystemMigration/show')->completeMatch()
    ->middleware(AdminAuth::class);
Route::post('system/migrations/run', 'SystemMigration/run')->completeMatch()
    ->middleware(AdminAuth::class);
// 后台「API 文档」。
Route::get('api-doc/openapi', 'ApiDoc/openapi')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'api_doc.read');
// 批量数据操作（docs/contracts/admin-data-replace.md，阶段 12「后台管理
// 全集」计划任务包 12E，v11 取舍 5）。通用字段文字替换与批量播放源
// player/server 标识替换共用同一张任务状态机表（`data_replace_task`，
// `kind` 区分），进度/结果统一走 `GET /admin/data-replace/:id`。权限点：
// 通用替换（预览/提交/查看）`data.replace`；播放源标识替换独立权限点
// `data.batch_player`（不与 `data.replace` 共用——影响全站播放线路可用性，
// 风险面不同，与 12D 备份/还原分权限点是同一取舍）。
Route::get('data-replace/fields', 'DataReplace/fields')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'data.replace');
Route::post('data-replace/preview', 'DataReplace/preview')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'data.replace');
Route::post('data-replace', 'DataReplace/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'data.replace');
Route::get('data-replace/:id', 'DataReplace/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'data.replace');
Route::post('batch-player/preview', 'BatchPlayer/preview')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'data.batch_player');
Route::post('batch-player', 'BatchPlayer/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'data.batch_player');

// 通用上传与附件台账（docs/contracts/openapi.yaml admin-upload 标签，
// 阶段 13「系统设置与外部整合」计划任务包 13A，v11 取舍 1-5）。上传/
// 预签名共用权限点 `upload.create`；附件台账读取 `annex.read`，手动删除
// 单独的 `annex.manage`（同 `database.backup`/`database.restore` 分级
// 思路：删除是比读取更危险的动作）。`config/upload` 扩展名白名单/大小
// 上限/预签名开关/保留天数/重编码质量参数复用既有通用 `config/:scope`
// 路由（本文件顶部，权限点 config.read/config.update），不单独开端点。
// ：上传限制（扩展名白名单/大小上限/预签名开关/重编码质量），内容编辑页的
// 上传控件要用。`config/upload` 整个 scope 还含上传驱动（FTP 主机/账号、对象存储密钥
// 等），不能为此放宽，所以单开只读端点、只回这几项，见 `ConfigService::uploadLimits()`。
Route::get('uploads/limits', 'Upload/limits')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'upload.create|config.read|config_scope.upload|vod.read|vod.create|vod.update|art.read|art.create|art.update|manga.read|manga.create|manga.update|website.read|website.create|website.update');
Route::post('uploads', 'Upload/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'upload.create');
Route::post('uploads/presign', 'Upload/presign')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'upload.create');
// 编辑器远程图片抓取（阶段 13「系统设置与外部整合」计划任务包 13B
// 「编辑器集成」）：与 `uploads`/`uploads/presign` 共用权限点
// `upload.create`——同样是"产生一条新附件台账记录"的动作，不单独开权限点。
Route::post('uploads/fetch-remote', 'Upload/fetchRemote')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'upload.create');
Route::get('annexes', 'Annex/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.read');
Route::get('annexes/:id', 'Annex/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.read');
Route::delete('annexes/:id', 'Annex/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.delete');
// ：照 v10 `Annex::del()` 按 ID 或路径批量删除、`Annex::file()` 按目录浏览
Route::post('annexes/delete', 'Annex/batchDelete')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.delete');
Route::get('annexes/files', 'Annex/files')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.read');
// SEO 推送（docs/contracts/admin-seo-push.md、docs/contracts/openapi.yaml
// admin-seo-push 标签，阶段 13「系统设置与外部整合」计划任务包 13E，
// v11 取舍 9）：登记推送任务走队列 `seo.push` 异步执行，目标端点白名单
// 是代码常量（`SeoEndpointRegistry`），每日配额耗尽 429。权限点：登记
// `seo_push.create`；详情/历史（含配额用量）`seo_push.read`。
Route::post('seo-push', 'SeoPush/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'seo_push.create');
Route::get('seo-push', 'SeoPush/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'seo_push.read');
Route::get('seo-push/:id', 'SeoPush/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'seo_push.read');

// 批量推送（docs/contracts/admin-seo-push.md、docs/contracts/openapi.yaml
// admin-seo-push 标签，阶段 18「部署编排」计划任务包 18S，前端缺口
// #15）：按模块枚举已发布、未回收的内容批量登记，按当日剩余配额截断，
// 不报 429。权限点复用 `seo_push.create`（同一动作族，不新增权限点）。
Route::post('seo-push/batch', 'SeoPush/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'seo_push.create');

// sitemap 管理（docs/contracts/openapi.yaml admin-sitemap 标签，阶段 14
// 「SEO、静态化、多域名」计划任务包 14C）。`build` 复用 `sitemap.update`
// （POST 类复用 `.update`，同 `domain`/`link` 既定口径，不新发明
// `.create`/`.build`），入队走既有 `ScheduleService::trigger()`，见
// `app\admin\controller\Sitemap` 类文档。
Route::get('sitemaps', 'Sitemap/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'sitemap.read');
Route::post('sitemaps/build', 'Sitemap/build')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'sitemap.update');

// 第三方应用凭据（docs/contracts/openapi.yaml admin-open-app 标签，阶段 15
// 「API 平台」计划任务包 15A「应用凭据」）。创建/更新/重置密钥/改状态共用
// `open_app.update`（同 `admin`/`domain` 既定口径：POST/PUT 类复用同一个
// 权限点，不为每个写动作各发一个），删除单独 `open_app.delete`，列表/
// 详情 `open_app.read`。列表未知查询键一律 422（`OpenAppService::list()`）。
Route::get('open-apps', 'OpenApp/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'open_app.read');
Route::post('open-apps', 'OpenApp/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'open_app.update');
Route::get('open-apps/:id', 'OpenApp/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'open_app.read');
Route::put('open-apps/:id', 'OpenApp/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'open_app.update');
Route::delete('open-apps/:id', 'OpenApp/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'open_app.delete');
Route::post('open-apps/:id/reset-secret', 'OpenApp/resetSecret')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'open_app.update');
Route::put('open-apps/:id/status', 'OpenApp/updateStatus')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'open_app.update');
// 阶段 15「API 平台」计划任务包 15C「配额与限流」：近 N 天用量与被拒
// 次数，权限点复用只读的 `open_app.read`（同列表/详情，本端点不产生任何
// 写操作）。
Route::get('open-apps/:id/usage', 'OpenApp/usage')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'open_app.read');

// 支付订单与回调的后台可见性（docs/contracts/admin-payment-callbacks.md，
// 阶段 15「API 平台」计划任务包 15E，补 P0 缺口：站长此前完全看不到
// 储值订单与支付回调）。订单/回调流水只读统一用 `order.read`；重放单独
// 开 `order.replay`（比只读更严——见 `app\admin\controller\PaymentCallback`
// 类文档），全部只读端点不提供任何写操作。
Route::get('orders', 'Order/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'order.read');
Route::get('orders/:id', 'Order/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'order.read');
// 订单 / 积分流水 / 提现记录的物理删除，
// 各开独立的 `*.delete` 权限点，不复用只读/审核权限。
Route::delete('orders', 'Order/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'order.delete');
Route::delete('points/ledger', 'Points/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'points.delete');
Route::delete('cash', 'Cash/destroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'cash.delete');
Route::get('payment-callbacks', 'PaymentCallback/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'order.read');
Route::get('payment-callbacks/:id', 'PaymentCallback/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'order.read');
Route::post('payment-callbacks/:id/replay', 'PaymentCallback/replay')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'order.replay');

// 内容质量分（docs/contracts/admin-content-quality.md，阶段 16
// 「AI 与数据分析」计划任务包 16E）：只读，分数由
// `php think quality:rebuild` 预计算写入，权限点统一
// `content_quality.read`。
Route::get('content-quality', 'ContentQuality/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'content_quality.read');
Route::get('content-quality/:mid/:rid', 'ContentQuality/show')->pattern(['mid' => '\d+', 'rid' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'content_quality.read');
// ：照 v10 `ContentQuality::markRecommend()`，只确认有质量分行，不写库。
Route::post('content-quality/:mid/:rid/recommend', 'ContentQuality/recommend')->pattern(['mid' => '\d+', 'rid' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'content_quality.read');

// 数据分析聚合只读端点（docs/contracts/admin-analytics.md，阶段 16
// 「AI 与数据分析」计划任务包 16B）：只读 stat_hour/stat_day/
// stat_retention，由 `php think stat:rollup`/`stat:retention` 预计算
// 写入，权限点统一 `analytics.read`。
Route::get('analytics/overview', 'Analytics/overview')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'analytics.read');
Route::get('analytics/timeseries', 'Analytics/timeseries')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'analytics.read');
Route::get('analytics/events', 'Analytics/events')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'analytics.read');
Route::get('analytics/retention', 'Analytics/retention')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'analytics.read');
Route::get('analytics/dimensions', 'Analytics/dimensions')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'analytics.read');
Route::get('analytics/report', 'Analytics/report')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'analytics.read');
Route::get('analytics/export', 'Analytics/export')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'analytics.read');

// PV 埋点明细只读列表（docs/contracts/admin-analytics.md「PV 明细只读
// 列表」一节，）：相对 admin-analytics「不扫明细」的明确只读
// 例外，直接扫 stat_pv 原始明细表，因此强制带时间窗（都缺省时默认今日，
// 跨度上限 31 天，越界拒绝式 422），绝不全表扫描。权限点 `analytics.read`。
Route::get('stat-pv', 'StatPv/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'analytics.read');

// 指标与监控只读端点（docs/contracts/admin-metrics.md，阶段 17
// 「监控与安全」计划任务包 17B）：只读 metric_hour/metric_day，由
// `php think metric:rollup` 预计算写入；snapshot 是实时读取（队列
// 积压、SSE 连接数）。权限点统一 `metric.read`。
Route::get('metrics/timeseries', 'Metric/timeseries')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'metric.read');
// ：v10 监控曲线（`Monitor::series`），v10 指标键、六档区间、列式返回。
Route::get('metrics/series', 'Metric/series')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'metric.read');
Route::get('metrics/snapshot', 'Metric/snapshot')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'metric.read');
Route::get('system/resources', 'SystemResources/resources')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'metric.read');

// 监控心跳只读端点（docs/contracts/admin-monitor.md，阶段 18「部署编排」
// 计划任务包 18S，前端缺口 #13）：`schedule:tick` 每次运行都写心跳，
// 本端点只读，Valkey 不可用时返回 `alive=null`，不报 5xx。监控参数
// 读写复用既有通用配置通道 `GET/PUT /admin/config/monitor`（本文件顶部
// `config/:scope` 路由），不在这里另开端点。权限点 `monitor.read`。
Route::get('monitor/heartbeat', 'Monitor/heartbeat')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'monitor.read');
// ：异常访问 IP×分钟聚合按 IP 汇总（v10 `Monitor::access()`）。
Route::get('monitor/access', 'Monitor/access')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'monitor.read');

// ：取不到的监控指标与原因（v10 监控首页能力表）。
Route::get('monitor/capabilities', 'Monitor/capabilities')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'monitor.read');
// ：v10 实时面板聚合（`Monitor::live`，权限同 v10 `monitor/live` 的映射）、cron 地址与心跳、重置 cron 令牌
// （令牌在 `legacy` 配置域，与 `PUT /admin/config/legacy` 同权限）。
Route::get('monitor/live', 'Monitor/live')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'metric.read');
Route::get('monitor/cron-status', 'Monitor/cronStatus')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'monitor.read');
Route::post('monitor/cron-token/reset', 'Monitor/cronTokenReset')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.legacy');

// AI 找片反馈：前台对回答的评价与报错，只读列表。
Route::get('ai-feedback', 'AiFeedback/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_feedback.read');

// AI 标注与 SEO 建议（docs/contracts/admin-ai-suggestions.md，阶段 16
// 「AI 与数据分析」计划任务包 16D，v11 取舍 1）。权限点：列表只读
// `ai_suggestion.read`；批量入队单独 `ai_suggestion.create`（会消耗 AI
// 调用配额，比只读更需要单独授权）；采纳/驳回/撤销/批量采纳统一
// `ai_suggestion.review`（同一个"处理建议"动作族）。`revoke` 是取舍 1
// "可撤销窗口"的必要组成部分，计划原文的端点清单未单列，见
// `app\admin\controller\AiSuggestion::revoke()` 类文档。
Route::post('ai/suggestions', 'AiSuggestion/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.create');
Route::get('ai/content/:mid/:id/seo', 'ContentAi/seo')->pattern(['mid' => '\\d+', 'id' => '\\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.read');
Route::post('ai/content/:mid/:id/seo', 'ContentAi/generateSeo')->pattern(['mid' => '\\d+', 'id' => '\\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.create');
Route::post('ai/vods/:id/cover', 'ContentAi/generateCover')->pattern(['id' => '\\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.update');
Route::delete('ai/vods/:id/cover', 'ContentAi/revertCover')->pattern(['id' => '\\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'vod.update');
// AI 内容服务商辅助：同 AI 内容配置读写的权限点。
Route::get('ai/content/models', 'AiContentProvider/models')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.read|config_scope.ai_content');
Route::post('ai/content/test', 'AiContentProvider/test')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.ai_content');
// AI 内容同步生成与批量生成：消耗 AI 调用配额，同建议入队归 `ai_suggestion.create`。
Route::post('ai/content/generate', 'AiContentGenerate/generate')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.create');
Route::post('ai/content/batch', 'AiContentGenerate/batch')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.create');
Route::get('ai/content/tasks/:id', 'ContentAi/task')->pattern(['id' => '\\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.read');
// AI 内容任务看板：只读用 `ai_suggestion.read`，删除用 `ai_suggestion.review`。
Route::get('ai/tasks', 'AiTask/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.read');
Route::delete('ai/tasks', 'AiTask/batchDestroy')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.review');
Route::get('ai/tasks/:id', 'AiTask/show')->pattern(['id' => '\\d{1,20}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.read');
Route::delete('ai/tasks/:id', 'AiTask/destroy')->pattern(['id' => '\\d{1,20}'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.review');
Route::get('ai/suggestions', 'AiSuggestion/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.read');
// ：批量生成（不传 rids 时按 v10 pickPending 自动挑选）与重新生成失败的建议，同样消耗 AI 调用配额，归 `ai_suggestion.create`。
Route::post('ai/suggestions/generate', 'AiSuggestion/generate')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.create');
Route::post('ai/suggestions/:id/regenerate', 'AiSuggestion/regenerate')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.create');
Route::post('ai/suggestions/batch-accept', 'AiSuggestion/batchAccept')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.review');
Route::post('ai/suggestions/:id/accept', 'AiSuggestion/accept')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.review');
Route::post('ai/suggestions/:id/reject', 'AiSuggestion/reject')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.review');
Route::post('ai/suggestions/:id/revoke', 'AiSuggestion/revoke')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'ai_suggestion.review');

// 内容多语言翻译代理（docs/contracts/admin-content-i18n.md，，阶段 19J-2）：
// 编辑页「翻译」按钮同步调用，译文不入库。权限点 `content_i18n.translate`（会消耗翻译
// 预算，不复用内容编辑权限）；翻译配置读写复用上面的通用 `config/:scope`（`scope=translate`）。
Route::post('content-i18n/translate', 'ContentI18n/translate')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'content_i18n.translate');
// ：翻译服务是否可用（编辑页「翻译」按钮的启用条件），权限点同上。
Route::get('content-i18n/status', 'ContentI18n/status')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'content_i18n.translate');

// AI 后台助手与编辑器 AI 代理（docs/contracts/admin-assistant.md，，
// 对应 v10 `Assistant.php`/`Upload::ueditorAi()`）：两个助手端点只挂
// `AdminAuth`，不挂 `AdminPermission`——v10 对应接口不走菜单权限点，避免
// 升级后子管理员被默认拒绝；`config.admin_assistant.access_scope=super` 时的
// 更细粒度判断在 `AdminAssistantService` 内部按 `Admin::hasPermission('*')`
// 完成。编辑器 AI 代理同样只要求登录（同 v10）。
Route::get('ai/assistant/status', 'Assistant/status')->completeMatch()
    ->middleware(AdminAuth::class);
Route::post('ai/assistant/chat', 'Assistant/chat')->completeMatch()
    ->middleware(AdminAuth::class);
Route::post('ai/editor-assist', 'EditorAssist/generate')->completeMatch()
    ->middleware(AdminAuth::class);
// 编辑页字段 AI 润色：同编辑器 AI 代理只要求登录（v10 插件 Api 只校验后台会话）。
Route::get('ai/content/enhance', 'AiContentEnhance/status')->completeMatch()
    ->middleware(AdminAuth::class);
Route::post('ai/content/enhance', 'AiContentEnhance/enhance')->completeMatch()
    ->middleware(AdminAuth::class);

// 管理员操作审计只读列表/详情（docs/contracts/openapi.yaml admin-audits
// 标签，阶段 17「监控与安全」计划任务包 17A，取舍 1）。权限点
// `audit.read`；不提供 update/delete 路由——审计只追加，唯一的清理入口
// 是 `php think audit:prune`（不经过 HTTP）。
Route::get('audits', 'Audit/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'audit.read');
Route::get('audits/:id', 'Audit/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'audit.read');
// 抽样后的访问日志只读列表（docs/contracts/openapi.yaml admin-access-log
// 标签，阶段 17「监控与安全」计划任务包 17E，取舍 7）：只读，由
// `app\common\middleware\AccessLogSampler` 异步缓冲写入，权限点
// `access_log.read`。不提供 update/delete 端点（同审计日志"只追加"口径）。
Route::get('access-logs', 'AccessLog/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'access_log.read');

// IP 封禁与异常访问检测事件（docs/contracts/openapi.yaml admin-security
// 标签，阶段 17「监控与安全」计划任务包 17D，取舍 5/6）。权限点：只读
// `security.read`，创建/解封 `security.update`。
Route::get('ip-blocks', 'IpBlock/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.read|security.access');
Route::get('user-access-logs', 'UserAccessLog/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.read');
Route::delete('user-access-logs', 'UserAccessLog/delete')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.update');
Route::post('ip-blocks', 'IpBlock/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.update|security.ban');
Route::delete('ip-blocks/:id', 'IpBlock/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.update|security.unban');
// ：按目标解封（幂等，照 v10 风控日志 unban）。
Route::post('ip-blocks/unban', 'IpBlock/unban')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.update|security.unban');
Route::get('access-anomalies', 'AccessAnomaly/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.read|security.access');
// 会员访问风控日志关联研判（阶段 19「运维支撑与合规收尾」计划任务包
// 19S，对应 v10 `UserAccessLog::info()`）。只读，复用 `security.read`，
// 数据源是 `user_access_log`（与上面 `access-anomalies` 消费的
// `access_anomaly` 是完全不同的两张表，见 `AccessRelationService` 类
// 文档）。
Route::get('users/:id/access-relations', 'AccessRelation/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.read');
// 告警规则与事件（docs/contracts/openapi.yaml admin-alert 标签，阶段 17
// 「监控与安全」计划任务包 17C，取舍 4）。权限点 `alert.read`/
// `alert.update`/`alert.delete`；渠道 `test` 只走通知链路、不改规则，复用
// `alert.update`（同一动作族："对这条规则做一次会产生外部副作用的操作"，
// 不新增单独权限点）。事件确认及批量启用同样复用 `alert.update`。
Route::get('alert-rules', 'AlertRule/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'alert.read');
Route::post('alert-rules', 'AlertRule/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'alert.update|alert.save');
Route::post('alert-rules/enable-recommended', 'AlertRule/enableRecommended')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'alert.update|alert.recommend');
Route::get('alert-rules/:id', 'AlertRule/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'alert.read');
Route::put('alert-rules/:id', 'AlertRule/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'alert.update|alert.save');
Route::delete('alert-rules/:id', 'AlertRule/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'alert.delete');
Route::put('alert-rules/:id/status', 'AlertRule/updateStatus')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'alert.update|alert.status');
// ：按渠道名测试全局渠道配置（v10 `Monitor::rule_test()`），替代 v11 原来的按规则测试。
Route::post('alert-channels/:channel/test', 'AlertChannel/test')->pattern(['channel' => '[a-z]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'alert.update|alert.test');
Route::get('alert-events', 'AlertEvent/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'alert.read');
Route::post('alert-events/:id/ack', 'AlertEvent/acknowledge')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'alert.update|alert.ack');

// 插件生命周期管理（docs/contracts/openapi.yaml admin-plugin 标签，阶段
// 18「插件体系」计划任务包 18A「插件运行时」，取舍 1/2/3/5）。权限点
// `plugin.read`/`plugin.update`。
Route::get('plugins', 'Plugin/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.read');
Route::post('plugins/:slug/install', 'Plugin/install')->pattern(['slug' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.update|plugin.install');
Route::post('plugins/:slug/uninstall', 'Plugin/uninstall')->pattern(['slug' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.update|plugin.uninstall');
Route::post('plugins/:slug/enable', 'Plugin/enable')->pattern(['slug' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.update|plugin.state');
Route::post('plugins/:slug/disable', 'Plugin/disable')->pattern(['slug' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.update|plugin.state');
Route::get('plugins/:slug/config', 'Plugin/config')->pattern(['slug' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.read');
Route::put('plugins/:slug/config', 'Plugin/updateConfig')->pattern(['slug' => '[\w-]+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.update|plugin.config');

// ：下面 adminloginbg / aivideo / mpt 三个插件的专属端点都挂 `PluginInstalled:<slug>`——插件未安装
// （含卸载后）一律 422 `plugin_not_installed`，不碰插件自带的表。
// adminloginbg 插件：后台登录背景图集合管理（docs/contracts/openapi.yaml
// admin-adminloginbg 标签，阶段 18「插件体系」计划任务包 18B）。排序
// （sort）与启用/禁用（status）通过 PUT 局部字段更新完成，不单独开端点，
// 同 `links` 既定口径。权限点沿用 18A 的 plugin.read/plugin.update。
Route::get('admin-login-bg-images', 'AdminLoginBgImage/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.read')->middleware(PluginInstalled::class, 'adminloginbg');
Route::post('admin-login-bg-images', 'AdminLoginBgImage/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.update')->middleware(PluginInstalled::class, 'adminloginbg');
Route::put('admin-login-bg-images/:id', 'AdminLoginBgImage/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.update')->middleware(PluginInstalled::class, 'adminloginbg');
Route::delete('admin-login-bg-images/:id', 'AdminLoginBgImage/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.update')->middleware(PluginInstalled::class, 'adminloginbg');

// AI 短视频插件 aivideo 后台任务台（docs/contracts/openapi.yaml admin-plugin-aivideo 标签，，v10 addons/mpt Api）。
// 权限点 aivideo.read（列表、选影片、影片编辑页入口状态）/ aivideo.create（预览、提交、重试、推进、取计划任务地址）/ aivideo.delete（删除、清理）/ aivideo.test（测试连接）。
Route::get('plugins/aivideo/vods', 'PluginAivideo/vods')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'aivideo.read')->middleware(PluginInstalled::class, 'aivideo');
Route::post('plugins/aivideo/preview', 'PluginAivideo/preview')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'aivideo.create')->middleware(PluginInstalled::class, 'aivideo');
Route::get('plugins/aivideo/tasks', 'PluginAivideo/tasks')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'aivideo.read')->middleware(PluginInstalled::class, 'aivideo');
Route::post('plugins/aivideo/tasks', 'PluginAivideo/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'aivideo.create')->middleware(PluginInstalled::class, 'aivideo');
Route::post('plugins/aivideo/tasks/:id/retry', 'PluginAivideo/retry')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'aivideo.create')->middleware(PluginInstalled::class, 'aivideo');
Route::delete('plugins/aivideo/tasks/:id', 'PluginAivideo/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'aivideo.delete')->middleware(PluginInstalled::class, 'aivideo');
Route::post('plugins/aivideo/cleanup', 'PluginAivideo/cleanup')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'aivideo.delete')->middleware(PluginInstalled::class, 'aivideo');
Route::post('plugins/aivideo/advance', 'PluginAivideo/advance')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'aivideo.create')->middleware(PluginInstalled::class, 'aivideo');
Route::post('plugins/aivideo/ping', 'PluginAivideo/ping')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'aivideo.test')->middleware(PluginInstalled::class, 'aivideo');
Route::get('plugins/aivideo/status', 'PluginAivideo/status')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'aivideo.read')->middleware(PluginInstalled::class, 'aivideo');
Route::get('plugins/aivideo/cron-url', 'PluginAivideo/cronUrl')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'aivideo.create')->middleware(PluginInstalled::class, 'aivideo');

// `mpt`（会员付费点播）插件后台管理（docs/contracts/openapi.yaml
// admin-plugin-mpt 标签，阶段 18「插件体系」计划任务包 18D）：批量定价
// 规则增删改查、解锁记录查询。权限点沿用 18A 的 `plugin.read`/
// `plugin.update`。
Route::get('plugins/mpt/rules', 'PluginMpt/rules')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.read')->middleware(PluginInstalled::class, 'mpt');
Route::post('plugins/mpt/rules', 'PluginMpt/storeRule')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.update')->middleware(PluginInstalled::class, 'mpt');
Route::get('plugins/mpt/rules/:id', 'PluginMpt/showRule')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.read')->middleware(PluginInstalled::class, 'mpt');
Route::put('plugins/mpt/rules/:id', 'PluginMpt/updateRule')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.update')->middleware(PluginInstalled::class, 'mpt');
Route::delete('plugins/mpt/rules/:id', 'PluginMpt/destroyRule')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.update')->middleware(PluginInstalled::class, 'mpt');
Route::get('plugins/mpt/unlocks', 'PluginMpt/unlocks')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'plugin.read')->middleware(PluginInstalled::class, 'mpt');

// 安全巡检三页（docs/contracts/openapi.yaml admin-safety 标签，阶段 18
// 「安全巡检」计划任务包 18K-A，对应 v10 `safety` 三页；v10 DB 挂马扫描
// 与清洗是独立破坏性的 18K-B，不在本包）。权限点复用阶段 17D 已建立的
// `security.read`/`security.update`（见 `Safety` 控制器类文档"权限点
// 复用"一节）：只读体检报告/完整性结果用 `security.read`；一键修复与
// 发起完整性扫描（触发类动作，即便扫描本身只读）用 `security.update`。
Route::get('safety/checkup', 'Safety/checkup')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.read|security.checkup');
Route::post('safety/checkup/fix', 'Safety/fix')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.update|security.checkup');
Route::post('safety/integrity/scan', 'Safety/integrityScan')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.update|security.file');
Route::get('safety/integrity', 'Safety/integrity')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.read|security.file');

// DB 挂马扫描与清洗（docs/contracts/openapi.yaml admin-safety 标签，
// 阶段 18「安全巡检」计划任务包 18K-B，对应 v10 `safety` 页的 `data()`
// 动作）。独立控制器 `Malware`，不并入 `Safety`——铁律 2 的破坏性清洗
// 与 18K-A 三个只读/半自动动作不是同一个风险等级。权限点同样复用
// `security.read`/`security.update`（见 `Malware` 控制器类文档）。
Route::post('safety/malware/scan', 'Malware/scan')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.update|security.data');
Route::get('safety/malware/scans', 'Malware/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.read|security.data');
Route::get('safety/malware/scans/:id', 'Malware/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.read|security.data');
Route::post('safety/malware/clean', 'Malware/clean')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.update|security.data');
Route::get('safety/malware/cleans/:id', 'Malware/cleanShow')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'security.read|security.data');

// 图片本地化（docs/contracts/openapi.yaml admin-images 标签，阶段 18T
// 「图片本地化与附件台账工具」计划 §1，对应 v10 `Images::sync`）。
// 权限点新开 `image.localize`（计划文档 §3）。
Route::post('images/localize', 'Images/localize')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'image.localize');
Route::get('images/localize', 'Images/localizeIndex')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'image.localize');
Route::get('images/localize/:id', 'Images/localizeShow')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'image.localize');

// 附件台账三个工具：verify 核对台账 / init 台账重建 / scan 扫存储
// （docs/contracts/openapi.yaml admin-upload 标签，阶段 18T「图片本地化
// 与附件台账工具」计划 §2，对应 v10 `Annex::check`/`Annex::init`/
// `Annex::file`）。权限点复用既有 `annex.manage`（计划文档 §3）。
Route::post('annexes/verify', 'AnnexTool/verify')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.check');
Route::get('annexes/verify/executions/:id', 'AnnexTool/verifyExecutionShow')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.check');
Route::post('annexes/verify/execute', 'AnnexTool/verifyExecute')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.check');
Route::get('annexes/verify/:id', 'AnnexTool/verifyShow')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.check');

Route::post('annexes/init', 'AnnexTool/init')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.init');
Route::get('annexes/init/executions/:id', 'AnnexTool/initExecutionShow')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.init');
Route::post('annexes/init/execute', 'AnnexTool/initExecute')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.init');
Route::get('annexes/init/:id', 'AnnexTool/initShow')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.init');

Route::post('annexes/scan', 'AnnexTool/scan')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.init');
Route::get('annexes/scan/executions/:id', 'AnnexTool/scanExecutionShow')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.init');
Route::post('annexes/scan/execute', 'AnnexTool/scanExecute')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.init');
Route::get('annexes/scan/:id', 'AnnexTool/scanShow')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'annex.manage|annex.init');

// 站长自定义定时任务（docs/contracts/openapi.yaml admin-custom-schedule-task
// 标签、docs/contracts/admin-custom-schedule-tasks.md，阶段 19「自定义
// 定时任务」设计文档第 9 节）：标准 CRUD + 立即执行（独立权限点
// `custom_schedule_task.run`，不与 `.read`/`.update` 共用，同
// `schedule.run` 既有先例）+ 只读的白名单动作类型目录。
Route::get('custom-schedule-tasks', 'CustomScheduleTask/index')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'custom_schedule_task.read');
Route::post('custom-schedule-tasks', 'CustomScheduleTask/store')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'custom_schedule_task.create');
Route::get('custom-schedule-tasks/:id', 'CustomScheduleTask/show')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'custom_schedule_task.read');
Route::put('custom-schedule-tasks/batch-status', 'CustomScheduleTask/batchStatus')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'custom_schedule_task.update');
Route::put('custom-schedule-tasks/:id', 'CustomScheduleTask/update')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'custom_schedule_task.update');
Route::delete('custom-schedule-tasks/:id', 'CustomScheduleTask/destroy')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'custom_schedule_task.delete');
Route::post('custom-schedule-tasks/:id/run', 'CustomScheduleTask/run')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'custom_schedule_task.run');
Route::get('custom-schedule-action-types', 'CustomScheduleTask/actionTypes')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'custom_schedule_task.read');

// 站外目录同步。
Route::post('ai-search/sync', 'AiSearchSync/sync')->completeMatch()
    ->middleware(AdminAuth::class)->middleware(AdminPermission::class, 'config.update|config_scope.ai_search');
