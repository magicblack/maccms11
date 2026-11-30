<?php

declare(strict_types=1);

// web 应用路由。约定见  第十章。

use think\facade\Route;

// `:lang` 只认九种内容语言（= `config/lang.php` 的 `allow_lang_list`，后台 `lang.enabled` 只能取它的子集）。
// ：原先写成 `[a-zA-Z-]+`，v10 伪静态旧链接 `vod/type/id/1.html` 被 `:lang/type/:en` 当成 lang=vod、en=id，
// 进了 `Type::show` 返回 404，到不了下面 `Route::miss()` 的旧链接兜底。
$contentLang = 'zh-Hans|zh-Hant|en|ja|ko|de|es|fr|pt';

// 首页：`config/route.php` 的 `url_route_must` 为 true（安全硬性要求，见该
// 文件注释），未显式声明的路径一律 404。
Route::get('/', 'Index/index')->append(['lang' => ''])->completeMatch();

Route::get('rss', 'Rss/index')->completeMatch();
Route::get('rss/:variant', 'Rss/index')->pattern(['variant' => '(?:index|baidu|google|so|sogou|bing|sm)(?:\.xml)?'])->completeMatch();
Route::get('rss/:map/:variant', 'Rss/index')->pattern(['map' => '[A-Za-z0-9_-]{1,190}', 'variant' => '(?:index|baidu|google|so|sogou|bing|sm)(?:\.xml)?'])->completeMatch();

// 存活探针（阶段 19A 返工）：`GET /healthz`。原先部署侧健康检查探的是 `/`
// （2026-09-17 发布 <部署服务器> 时那时 `/` 还只回骨架 JSON），但 `/` 现在是
// 真实首页且维护模式必须覆盖它（`app\common\middleware\MaintenanceMode` 的
// 豁免清单不再包含 `/`），健康检查因此改探这个专用端点，与业务路由完全
// 解耦。不查库、不走 `ThemeRenderer`，见 `app\web\controller\Healthz`。
Route::get('healthz', 'Healthz/index')->completeMatch();

// 主题设计预览：草稿 PB 组件等包根静态文件（令牌与 ThemePreviewResolve 同口径）
Route::get('td-pkg-asset/:dir/<relpath>', 'ThemePackAsset/serve')
    ->pattern(['dir' => '[A-Za-z0-9_-]{1,60}', 'relpath' => '.+'])
    ->completeMatch();

// PWA 三件套：manifest、Service Worker 脚本、离线壳页。
// 与语言前缀无关，不带 `:lang` 变体，不走页面缓存；维护模式对这三条精确路径豁免（见 `MaintenanceMode`）。
Route::get('pwa/manifest.json', 'Pwa/manifest')->completeMatch();
Route::get('pwa/sw.js', 'Pwa/sw')->completeMatch();
Route::get('pwa/offline', 'Pwa/offline')->completeMatch();

// v10 图形验证码图片：旧入口 login/register 的 `verify` 按同一会话 Cookie 校验。
Route::get('verify/index', 'Verify/index')->completeMatch();

// 分类页（docs/contracts/theme-data.md「分类页」，2026-09-11 计划「分类切片」）。
// 两条规则段数不同（2 段 vs 3 段），不会相互匹配冲突。
Route::get('type/:en', 'Type/show')->pattern(['en' => '[\w-]+']);
Route::get(':lang/type/:en', 'Type/show')->pattern(['lang' => $contentLang, 'en' => '[\w-]+']);

// 播放器 JS 输出（docs/contracts/theme-data.md「播放器 JS 地址」一节，
// 2026-09-11 计划「阶段 2A」）：`:file` 携带 `.js` 后缀整体匹配（pattern 要求
// 以 `.js` 结尾），控制器再剥离后缀按 code 规则校验，`/player/a.b.js` 这类
// code 内含 `.` 的请求会在控制器里因 code 不合规而 404。
Route::get('player/:file', 'Player/js')->pattern(['file' => '.+\.js']);
Route::get('static/player/doudou.js', 'Player/js')->append(['file' => 'doudou.js'])->completeMatch();

// 视频频道首页（`/vod`，对齐 `/art`、`/manga` 的「频道首页」页型，，
// 契约见 docs/contracts/theme-data.md「视频频道首页」）。字面量单段路径，须在
// `vod/:id` 之前注册并 completeMatch，避免被详情规则吞掉（同 art/manga 处的
// 既有说明）。`/vod/last`（最近更新）是另一个页型，两段规则段数不同，不受影响。
Route::get('vod', 'Vod/index')->completeMatch();
Route::get(':lang/vod', 'Vod/index')->pattern(['lang' => $contentLang])->completeMatch();
// v10 模块筛选列表（须在 `vod/:id` 之前；`show` 非数字，不会被详情规则命中）。
Route::get('vod/show', 'ModuleShow/vod')->completeMatch();
Route::get(':lang/vod/show', 'ModuleShow/vod')->pattern(['lang' => $contentLang])->completeMatch();

// 影片详情页（docs/contracts/theme-data.md「影片详情页」，2026-09-11 计划
// 「阶段 2D」2D2 节）。`:id` 限数字。
Route::get('vod/:id', 'Vod/show')->pattern(['id' => '\d+']);
Route::get(':lang/vod/:id', 'Vod/show')->pattern(['lang' => $contentLang, 'id' => '\d+']);

// 全站「最近更新」页（`/vod/last`，页头导航与全部影片入口指向这里）。原版是
// `application/index/controller/Vod.php::last_vod()`（地址 `/vod/last_vod`）配
// `template/default/html/vod/last_vod.html`，条目由模板里的 `{maccms:type}` +
// `{maccms:vod}` 标签现查；v11 的 Twig 不查库，改由控制器取数后服务端渲染
// （同 `Label::rank()` 口径）。上面两条详情规则的 `:id` 限定数字，`vod/last`
// 不会被它们吃掉，因此注册顺序无所谓，仍与全仓库既有写法一致加
// `completeMatch()`。
// 前台补页：网站地图、分集剧情频道、影片角色页。`vod/role/:id` 是三段，与 `vod/:id`（两段）、`vod/last` 不冲突。
Route::get('map', 'Map/index')->completeMatch();
Route::get(':lang/map', 'Map/index')->pattern(['lang' => $contentLang])->completeMatch();
Route::get('plot', 'Plot/index')->completeMatch();
Route::get(':lang/plot', 'Plot/index')->pattern(['lang' => $contentLang])->completeMatch();
Route::get('plot/search', 'Plot/search')->completeMatch();
Route::get(':lang/plot/search', 'Plot/search')->pattern(['lang' => $contentLang])->completeMatch();
Route::get('plot/:id', 'Plot/show')->pattern(['id' => '\d+'])->completeMatch();
Route::get(':lang/plot/:id', 'Plot/show')->pattern(['lang' => $contentLang, 'id' => '\d+'])->completeMatch();
Route::get('vod/role/:id', 'VodRole/show')->pattern(['id' => '\d+'])->completeMatch();
Route::get(':lang/vod/role/:id', 'VodRole/show')->pattern(['lang' => $contentLang, 'id' => '\d+'])->completeMatch();
// 版权提示页。`vod/:id` 的 `:id` 限定数字，两段/三段规则互不吞。
Route::get('vod/copyright/:id', 'Vod/copyright')->pattern(['id' => '\d+'])->completeMatch();
Route::get(':lang/vod/copyright/:id', 'Vod/copyright')->pattern(['lang' => $contentLang, 'id' => '\d+'])->completeMatch();
// 独立播放器页 / 下载器页：只含播放器 / 下载列表，供站内 iframe 嵌入。
Route::get('vod/player/:id/:sid/:nid', 'Play/player')->pattern(['id' => '\d+', 'sid' => '\d+', 'nid' => '\d+'])->completeMatch();
Route::get(':lang/vod/player/:id/:sid/:nid', 'Play/player')->pattern(['lang' => $contentLang, 'id' => '\d+', 'sid' => '\d+', 'nid' => '\d+'])->completeMatch();
Route::get('vod/downer/:id/:sid/:nid', 'Down/downer')->pattern(['id' => '\d+', 'sid' => '\d+', 'nid' => '\d+'])->completeMatch();
Route::get(':lang/vod/downer/:id/:sid/:nid', 'Down/downer')->pattern(['lang' => $contentLang, 'id' => '\d+', 'sid' => '\d+', 'nid' => '\d+'])->completeMatch();
// 单条内容 RSS。三段、中间是字面量 `rss`，与 `<module>/:id`（两段）、
// `art/:id/:page`（`:id` 限数字）、`:lang/<module>/:id`（第二段是模块名）都不冲突。
foreach (['vod', 'art', 'actor', 'role', 'topic', 'website', 'plot'] as $rssModule) {
    Route::get($rssModule . '/rss/:id', 'ContentRss/show')->pattern(['id' => '\d+'])->append(['module' => $rssModule])->completeMatch();
    Route::get(':lang/' . $rssModule . '/rss/:id', 'ContentRss/show')->pattern(['lang' => $contentLang, 'id' => '\d+'])->append(['module' => $rssModule])->completeMatch();
}
Route::get('vod/last', 'Vod/last')->completeMatch();
Route::get(':lang/vod/last', 'Vod/last')->pattern(['lang' => $contentLang])->completeMatch();

// 播放页（docs/contracts/theme-data.md「播放页」，同上）。
Route::get('play/:id/:sid/:nid', 'Play/show')->pattern(['id' => '\d+', 'sid' => '\d+', 'nid' => '\d+']);
Route::get(':lang/play/:id/:sid/:nid', 'Play/show')->pattern(['lang' => $contentLang, 'id' => '\d+', 'sid' => '\d+', 'nid' => '\d+']);

// 下载页（docs/contracts/theme-data.md「下载页」，阶段 6A「播放/阅读/下载
// 流程」计划）。
Route::get('down/:id/:sid/:nid', 'Down/show')->pattern(['id' => '\d+', 'sid' => '\d+', 'nid' => '\d+']);
Route::get(':lang/down/:id/:sid/:nid', 'Down/show')->pattern(['lang' => $contentLang, 'id' => '\d+', 'sid' => '\d+', 'nid' => '\d+']);

// 小说/漫画频道首页（docs/contracts/theme-data.md「小说频道首页」「漫画
// 频道首页」，openspec art-manga-channel-homes）。字面量单段路径，须在
// `art/:id` / `manga/:id` 之前注册并 completeMatch，避免被详情规则吞掉。
Route::get('art', 'Art/index')->completeMatch();
Route::get(':lang/art', 'Art/index')->pattern(['lang' => $contentLang])->completeMatch();
Route::get('art/show', 'ModuleShow/art')->completeMatch();
Route::get(':lang/art/show', 'ModuleShow/art')->pattern(['lang' => $contentLang])->completeMatch();
Route::get('manga', 'Manga/index')->completeMatch();
Route::get(':lang/manga', 'Manga/index')->pattern(['lang' => $contentLang])->completeMatch();
Route::get('manga/show', 'ModuleShow/manga')->completeMatch();
Route::get(':lang/manga/show', 'ModuleShow/manga')->pattern(['lang' => $contentLang])->completeMatch();

// 文章详情页/阅读页（docs/contracts/theme-data.md「文章详情页」「文章阅读
// 页」，阶段 3C「文章漫画前台」计划）。`art/:id` 与 `art/:id/:page` 共享
// 字面前缀 `art`——与 `vod`/`play`（字面前缀本就不同）不是同一种情况：
// ThinkPHP 路由在不加 completeMatch() 时，短规则会把多出的尾段直接丢弃
// 也算匹配成功（曾实测 `/art/1/2` 被 `art/:id` 命中，`page` 段被吞掉，
// `Art::page` 永远拿不到请求），因此这四条都显式 completeMatch()（已在计划
// 「实施修订（3C）」小节记录这处偏差）。
Route::get('art/:id', 'Art/show')->pattern(['id' => '\d+'])->completeMatch();
Route::get(':lang/art/:id', 'Art/show')->pattern(['lang' => $contentLang, 'id' => '\d+'])->completeMatch();
// ：`page` 段限 9 位（≤ Pagination::PAGE_MAX），超出 int 范围的页码无法绑定 `int $page`，改为不匹配 → 404。
Route::get('art/:id/:page', 'Art/page')->pattern(['id' => '\d+', 'page' => '[1-9]\d{0,8}'])->completeMatch();
Route::get(':lang/art/:id/:page', 'Art/page')->pattern(['lang' => $contentLang, 'id' => '\d+', 'page' => '[1-9]\d{0,8}'])->completeMatch();

// 漫画详情页/阅读页（docs/contracts/theme-data.md「漫画详情页」「漫画阅读
// 页」，阶段 3C「文章漫画前台」计划）。同上，四条都显式 completeMatch()。
Route::get('manga/:id', 'Manga/show')->pattern(['id' => '\d+'])->completeMatch();
Route::get(':lang/manga/:id', 'Manga/show')->pattern(['lang' => $contentLang, 'id' => '\d+'])->completeMatch();
Route::get('manga/:id/:sid/:nid', 'Manga/chapter')->pattern(['id' => '\d+', 'sid' => '\d+', 'nid' => '\d+'])->completeMatch();
Route::get(':lang/manga/:id/:sid/:nid', 'Manga/chapter')->pattern(['lang' => $contentLang, 'id' => '\d+', 'sid' => '\d+', 'nid' => '\d+'])->completeMatch();

// 演员/角色/专题/网址/直播列表页（docs/contracts/theme-data.md 对应各节，
// 阶段 19「前台内容列表页」计划任务包 19T，对齐总表 P1-2）。字面量路径
// 段（不带 `:id`），与下方各自的详情页路由段数不同（1 段 vs 2 段），不会
// 相互匹配冲突，因此不需要 `completeMatch()`——但仍然显式加上，与全仓库
// 既定约定一致（同下方详情页路由的既有写法）。地址仍是显式路由，不接入
// `UrlRuleService`（该引擎当前 12 个页型模板未覆盖列表页，见
//  第 12 节「范围外」
// 对应条目的 2026-09-25 更新）。
Route::get('actor', 'Actor/index')->completeMatch();
Route::get(':lang/actor', 'Actor/index')->pattern(['lang' => $contentLang])->completeMatch();

Route::get('role', 'Role/index')->completeMatch();
Route::get(':lang/role', 'Role/index')->pattern(['lang' => $contentLang])->completeMatch();

Route::get('topic', 'Topic/index')->completeMatch();
Route::get(':lang/topic', 'Topic/index')->pattern(['lang' => $contentLang])->completeMatch();

Route::get('website', 'Website/index')->completeMatch();
Route::get(':lang/website', 'Website/index')->pattern(['lang' => $contentLang])->completeMatch();

Route::get('live', 'Live/index')->completeMatch();
Route::get(':lang/live', 'Live/index')->pattern(['lang' => $contentLang])->completeMatch();

// 排行榜页（`/label/rank`）。原版是 `application/index/controller/Label.php::rank()`
// 配 `template/default/html/label/rank.html`：控制器只给模板两段 JSON（分类列表 +
// 每类取几条/标题后缀），榜单条目由 `asset/js/label-rank.js` 打
// `api.php/vod/get_rank` 现场渲染。v11 没有 `api.php`，且这一页是 SEO 关心的榜单
// 内容，所以改成服务端渲染（控制器 → `TypeService::contentList` → Twig），
// 模板仍用原版那一套类名（`.rankpage` / `.rank_waterfall` / `.rank_info` /
// `ul.part_rows` / `li.ranklist_item`），样式照旧复用。
//
// 字面量两段路径，与上面 `live` 那批（1 段）和 `label` 下其它将来可能的页面
// （`label/:file`）都不冲突；显式 `completeMatch()` 与全仓库约定一致。
Route::get('label/rank', 'Label/rank')->completeMatch();
Route::get(':lang/label/rank', 'Label/rank')->pattern(['lang' => $contentLang])->completeMatch();
Route::get('label/:file', 'Label/show')->completeMatch();
Route::get(':lang/label/:file', 'Label/show')->pattern(['lang' => $contentLang])->completeMatch();

// 演员/角色/专题/网址/直播详情页（docs/contracts/theme-data.md 对应各节，
// 阶段 4D「前台与计数」计划任务 4D-4）。同上，字面前缀与 `:id` 共享同一个
// 控制器方法（不像 art/manga 还有阅读页/章节页那一段更长的规则），但仍然
// 显式 completeMatch()，与全仓库既定约定一致（
// 第十章、3C 计划踩过的坑）。
Route::get('actor/:id', 'Actor/show')->pattern(['id' => '\d+'])->completeMatch();
Route::get(':lang/actor/:id', 'Actor/show')->pattern(['lang' => $contentLang, 'id' => '\d+'])->completeMatch();

Route::get('role/:id', 'Role/show')->pattern(['id' => '\d+'])->completeMatch();
Route::get(':lang/role/:id', 'Role/show')->pattern(['lang' => $contentLang, 'id' => '\d+'])->completeMatch();

Route::get('topic/:id', 'Topic/show')->pattern(['id' => '\d+'])->completeMatch();
Route::get(':lang/topic/:id', 'Topic/show')->pattern(['lang' => $contentLang, 'id' => '\d+'])->completeMatch();

Route::get('website/:id', 'Website/show')->pattern(['id' => '\d+'])->completeMatch();
Route::get(':lang/website/:id', 'Website/show')->pattern(['lang' => $contentLang, 'id' => '\d+'])->completeMatch();

Route::get('live/:id', 'Live/show')->pattern(['id' => '\d+'])->completeMatch();
Route::get(':lang/live/:id', 'Live/show')->pattern(['lang' => $contentLang, 'id' => '\d+'])->completeMatch();

// 搜索页（docs/contracts/theme-data.md「搜索页」，阶段 5A「搜索服务与前台
// 接口」计划）。不是按 id 定位的内容页，路由本身不带任何路径参数。
Route::get('search/hub', 'Search/hub')->completeMatch();
Route::get(':lang/search/hub', 'Search/hub')->pattern(['lang' => $contentLang])->completeMatch();
Route::get('search', 'Search/show')->completeMatch();
Route::get(':lang/search', 'Search/show')->pattern(['lang' => $contentLang])->completeMatch();

// 邀请人访问链接埋点（阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-1，
// 对应 v10 `/user/visit`）：公开、无需登录，只做积分记账 + 302 跳转，
// 不渲染任何页面，因此不提供 `:lang` 前缀变体。
Route::get('user/invite-visit', 'User/inviteVisit')->completeMatch();
// ：v10 旧邀请访问链接 `user/visit?uid=`（站外已散落），同一个 Service 记账，跳转照 v10 `url` 参数。
Route::get('user/visit', 'User/visit')->completeMatch();

// 前台会员中心（阶段 19「运维支撑与合规收尾」计划任务包 19U「前台会员
// 中心」，对齐总表 P1-1，）：
// 地址形状照 v10（`user/index`、`user/info` 等平铺路径），不接入
// `url_rule`（会员页不参与伪静态，是逐用户个性化内容），也不提供
// `:lang` 前缀变体——v10 会员中心本身没有语言前缀路由这回事，见该
// 设计文档「地址形状」一节。全部 `completeMatch()`，与本文件既有约定
// 一致。登录门闸见 `app\common\util\MemberPageGuard`：未登录访问需要
// 登录的页面一律跳转 `/user/login`（下面逐条列出的路由里，只有
// `login`/`ajax_login`/`reg`/`logout`/`findpass`/`findpass-msg`/`mall` 允许游客 GET 访问，同 v10
// `guestAllowedActions`/`guestAllowedGetActions`；`bind`/`unbind` 需要
// 登录，实际发码/绑定/解绑是 POST 到 `/api/user/bind/*`，见
// `app/api/route/route.php`，不在本文件）。
Route::get('user/login', 'UserAuthPage/login')->completeMatch();
Route::get('user/ajax_login', 'UserAuthPage/ajaxLogin')->completeMatch();
Route::get('user/reg', 'UserAuthPage/reg')->completeMatch();
Route::get('user/logout', 'UserAuthPage/logout')->completeMatch();
Route::get('user/findpass', 'UserAuthPage/findpass')->completeMatch();
Route::get('user/findpass-msg', 'UserAuthPage/findpassMsg')->completeMatch();

// 裸 `/user`：lulu 顶栏「我的」链到这里。未登记时走 Route::miss → LegacyIndexLinkResolver
// 把 `user` 当成 `user/index` 后经 UrlRuleDispatch::redirectToPath 301 到 site.url 绝对地址；
// 预览栈 site.url 常指向另一主机（如 cmsai:8443），会把 theme-lulu:8459 的请求带走。
// 与 `/user/index` 同控制器，同址 200，不 301。
Route::get('user', 'UserInfo/index')->removeSlash()->completeMatch();
Route::get('user/index', 'UserInfo/index')->completeMatch();
Route::get('user/info', 'UserInfo/info')->completeMatch();

Route::get('user/favs', 'UserRecords/favs')->completeMatch();
Route::get('user/plays', 'UserRecords/plays')->completeMatch();
Route::get('user/downs', 'UserRecords/downs')->completeMatch();

// ：积分日志、访问日志、头像页（v10 `User::plog()`/`ulog()`/`portrait()`）。
Route::get('user/plog', 'UserCenterPages/plog')->completeMatch();
Route::get('user/ulog', 'UserCenterPages/ulog')->completeMatch();
// ：v10 `index.php/user/ulog_del`（v10 主题经 `url('user/ulog_del')` 生成，GET/POST 都调过）。FrankenPHP 按 `.php` 切掉
// `index.php`、nginx 与测试把整条 `index.php/...` 交给应用（见 `LegacyIndexPaymentNotify` 类文档），两种 pathinfo 各登记一条。
Route::any('user/ulog_del', 'UserCenterPages/ulogDel')->completeMatch();
Route::any('index.php/user/ulog_del', 'UserCenterPages/ulogDel')->completeMatch();
Route::get('user/portrait', 'UserCenterPages/portrait')->completeMatch();

Route::get('user/checkin', 'UserCheckin/checkin')->completeMatch();
Route::get('user/notify', 'UserNotify/notify')->completeMatch();
Route::get('user/dynamics', 'UserDynamics/dynamics')->completeMatch();

Route::get('user/popedom', 'UserGroupPage/popedom')->completeMatch();
Route::get('user/benefits', 'UserGroupPage/benefits')->completeMatch();
Route::get('user/upgrade', 'UserGroupPage/upgrade')->completeMatch();

// 商城商品浏览无需登录，兑换订单列表需要登录。
Route::get('user/mall', 'UserMall/mall')->completeMatch();
Route::get('user/mall-orders', 'UserMall/mallOrders')->completeMatch();
// ：v10 `index.php/user/ajax_mall_goods|ajax_mall_orders`（v10 主题脚本 GET 调用）。两种 pathinfo 各登记一条，同 `user/ulog_del`。
Route::get('user/ajax_mall_goods', 'UserMall/ajaxMallGoods')->completeMatch();
Route::get('index.php/user/ajax_mall_goods', 'UserMall/ajaxMallGoods')->completeMatch();
Route::get('user/ajax_mall_orders', 'UserMall/ajaxMallOrders')->completeMatch();
Route::get('index.php/user/ajax_mall_orders', 'UserMall/ajaxMallOrders')->completeMatch();
// ：v10 `index.php/user/ajax_info|ajax_upgrade|ajax_ulog|ajax_buy_popedom`。任何方法（v10 `MAC.Pop.Show` 用 POST 取片段），
// 两种 pathinfo 各登记一条，同 `user/ulog_del`。
Route::any('user/ajax_info', 'UserInfo/ajaxInfo')->completeMatch();
Route::any('index.php/user/ajax_info', 'UserInfo/ajaxInfo')->completeMatch();
Route::any('user/ajax_upgrade', 'UserGroupPage/ajaxUpgrade')->completeMatch();
Route::any('index.php/user/ajax_upgrade', 'UserGroupPage/ajaxUpgrade')->completeMatch();
Route::any('user/ajax_ulog', 'UserLegacyAjax/ajaxUlog')->completeMatch();
Route::any('index.php/user/ajax_ulog', 'UserLegacyAjax/ajaxUlog')->completeMatch();
Route::any('user/ajax_buy_popedom', 'UserLegacyAjax/ajaxBuyPopedom')->completeMatch();
Route::any('index.php/user/ajax_buy_popedom', 'UserLegacyAjax/ajaxBuyPopedom')->completeMatch();

// 、#719：v10 第三方登录入口 `index.php/user/oauth?type=` 与回调 `index.php/user/logincallback/type/<p>`（授权地址里的
// redirect_uri 就是后者，见 `OAuthRedirectUri`）。两种 pathinfo 各登记一条，同 `user/ulog_del`；回调另收 `?type=` 写法。
Route::get('user/oauth', 'UserOAuthPage/oauth')->completeMatch();
Route::get('index.php/user/oauth', 'UserOAuthPage/oauth')->completeMatch();
Route::get('user/logincallback/type/:type', 'UserOAuthPage/loginCallback')->pattern(['type' => '[a-z]{1,20}'])->completeMatch();
Route::get('index.php/user/logincallback/type/:type', 'UserOAuthPage/loginCallback')->pattern(['type' => '[a-z]{1,20}'])->completeMatch();
Route::get('user/logincallback', 'UserOAuthPage/loginCallback')->completeMatch();
Route::get('index.php/user/logincallback', 'UserOAuthPage/loginCallback')->completeMatch();

Route::get('user/orders', 'UserTrade/orders')->completeMatch();
Route::get('user/order-info', 'UserTrade/orderInfo')->completeMatch();
// ：v10 旧链接 `user/order_info?order_id=`，登录后按本人订单 id 302 到 `/user/order-info?code=`。
Route::get('user/order_info', 'UserTrade/orderInfoById')->completeMatch();
Route::get('user/cash', 'UserTrade/cash')->completeMatch();

// ：充值页、支付页与发起支付（v10 `User::buy()`/`pay()`/`gopay()`）。两个 POST 认页面登录态，过 CSRF。
Route::get('user/buy', 'UserPayPages/buy')->completeMatch();
Route::post('user/buy', 'UserPayPages/buySubmit')->completeMatch();
Route::get('user/pay', 'UserPayPages/pay')->completeMatch();
Route::post('user/gopay', 'UserPayPages/gopay')->completeMatch();

Route::get('user/cards', 'UserCards/cards')->completeMatch();

Route::get('user/comment', 'UserSocialPage/comment')->completeMatch();
Route::get('user/gbook', 'UserSocialPage/gbook')->completeMatch();

Route::get('user/invite', 'UserInvitePage/invite')->completeMatch();
Route::get('user/reward', 'UserInvitePage/reward')->completeMatch();

Route::get('user/bind', 'UserBindPage/bind')->completeMatch();
Route::get('user/unbind', 'UserBindPage/unbind')->completeMatch();

// ：转换后的 v10 模板把会员表单提交到 `user/<动作>`（`V10UrlBuilder::FIXED` 里有的）或 `index.php/user/<动作>.html`
// （没有的），v10 `index/controller/User.php` 的这些 POST 分支。两种 pathinfo 各登记一条，同 `user/ulog_del`；`index.php/user/login`
// 的 POST 已由 `LegacyIndexAjaxPost` 认领，这里只补无前缀的那条。`regcheck`/`cash_del`/`plog_del`/`ajax_mall_exchange` 在 v10
// 不限方法（`ajax_mall_exchange` 非 POST 回 1001）。
Route::post('user/login', 'UserLegacyPost/handle')->append(['action' => 'login'])->completeMatch();
foreach (['reg', 'reg_msg', 'findpass', 'findpass_msg', 'findpass_reset', 'info', 'bind', 'bindmsg', 'unbind', 'portrait', 'upgrade', 'cash'] as $legacyUserPost) {
    Route::post('user/' . $legacyUserPost, 'UserLegacyPost/handle')->append(['action' => $legacyUserPost])->completeMatch();
    Route::post('index.php/user/' . $legacyUserPost, 'UserLegacyPost/handle')->append(['action' => $legacyUserPost])->completeMatch();
}
foreach (['regcheck', 'cash_del', 'plog_del', 'ajax_mall_exchange'] as $legacyUserAny) {
    Route::any('user/' . $legacyUserAny, 'UserLegacyPost/handle')->append(['action' => $legacyUserAny])->completeMatch();
    Route::any('index.php/user/' . $legacyUserAny, 'UserLegacyPost/handle')->append(['action' => $legacyUserAny])->completeMatch();
}

// 留言板（`/gbook`）。原版是 `application/index/controller/Gbook.php::index()` 配
// `template/default/html/gbook/index.html`：列表由 `{maccms:gbook}` 服务端渲染、
// 提交走同控制器的 POST 分支。v11 的**读写两端早就有了**——`GbookService` +
// `GET/POST /api/gbook`（阶段 9「互动与社交」计划任务包 9C），缺的只是这个前台
// 页面，所以这里只补页面：控制器读同一份 `GbookService::list()` 渲染首屏列表，
// 提交交给既有 `POST /api/gbook`（前端脚本打它，不新写接口）。
//
// **这两条必须放在上面整块 `user/*` 路由之后**：`:lang` 的 pattern 当时是
// `[a-zA-Z-]+`，能匹配字面段 `user`——若本块写在 `Route::get('user/gbook', …)`
// 之前，`/user/gbook`（会员中心「我的留言」）会先被 `:lang/gbook` 以
// `lang=user` 吃掉，落进 `Gbook::index('user')` 后因语言白名单校验 404
// （2026-09-26 实测踩过）。放在之后则 ThinkPHP 按注册顺序先命中更具体的
// 字面路由，`:lang` 变体只兜真正的语言前缀（如 `/en/gbook`）。
//
// 与 `user/gbook` 的区别：那条查"本人发过的全部留言"（跨分区混排），
// 这条是公开留言板（按 `rid` 分区、只出 `status=1`）。
Route::get('gbook', 'Gbook/index')->completeMatch();
Route::get(':lang/gbook', 'Gbook/index')->pattern(['lang' => $contentLang])->completeMatch();

// 独立评论页。同 gbook：必须在 `user/comment`（会员中心「我的评论」）之后注册，
// 否则 `:lang/comment` 会以 `lang=user` 吃掉它。
Route::get('comment', 'CommentPage/index')->completeMatch();
Route::get(':lang/comment', 'CommentPage/index')->pattern(['lang' => $contentLang])->completeMatch();

// AI 对话页。提问打 POST /api/ai/chat。
Route::get('ai-chat', 'AiChat/show')->completeMatch();
Route::get(':lang/ai-chat', 'AiChat/show')->pattern(['lang' => $contentLang])->completeMatch();
// 会话详情。首段 ai-chat 已被上面的核心页占用，插件不能再声明 /ai-chat/:id
// （PluginRouteService 按首段判冲突，否则 kanjutheme 整包路由都启用不了）。
Route::get('ai-chat/:id', 'AiChat/thread')->pattern(['id' => '[\w-]+'])->completeMatch();
Route::get(':lang/ai-chat/:id', 'AiChat/thread')->pattern(['lang' => $contentLang, 'id' => '[\w-]+'])->completeMatch();

// 地址发布页门闸（阶段 18W「多站（站群）能力」计划任务包 18W-4，
//  第 3 节）：「进入本站」
// 写 Cookie 端点与域名组详情页，均不提供 `:lang` 前缀变体（同首页 `/`——
// 这是门闸自身的元信息页面，不是某个语言下的内容译文）。`Index/
// publishGroup` 的 `:id` 校验规则与 `PublishGate` 的组 id 正则一致，
// 格式不合法的请求路由层面直接 404，不进入控制器。
Route::get('site-publish/enter', 'Index/enter')->completeMatch();
Route::get('lang/switch', 'Index/switchLang')->completeMatch();
Route::get('site-publish/group/:id', 'Index/publishGroup')->pattern(['id' => '[a-z0-9_-]{1,32}'])->completeMatch();

// v10 旧入口兼容（阶段 19L 计划批次一+二， 第 7 节）：字面量 `api.php`/`admin.php` 前缀请求
// 不落在本应用（`think\app\MultiApp::parseMultiApp()` 剥离 `.php` 后缀后
// 与本仓库既有的 `api`/`admin` 应用目录同名，请求直接落到那两个应用，
// 见 `tests/Feature/MultiAppRoutingTest.php` 的冒烟用例），本文件不需要、
// 也不会注册任何相关路由。分流逻辑在各自应用最外层的中间件里，按原始
// 请求 URI（`$request->url()`，不受 pathinfo 归一化影响）判断：
// `app\api\middleware\LegacyApiPhpDispatch`（`app/api/middleware.php`，
// 阶段 19L 批次三起泛化为按 `api.php/<controller>` 统一分发，原名
// `LegacyProvideAlias`）与 `app\admin\middleware\LegacyPathRedirect`
// （`app/admin/middleware.php`）。

// 伪静态路由兜底（阶段 19「伪静态路由引擎」设计批次三， 第 5 节；批次四返工，见下方
// 「为什么是 miss() 不是通配 get()」）：命中后交给 `UrlRuleDispatch::
// show()` 按 `UrlRuleService::parseAny()` 反解结果内部转发给对应内容
// 类型既有的控制器方法，不新写业务逻辑；未命中任何页型模板时 404，与
// 既有 404 响应一致。默认配置下（`url_rule` 12 个模板与既有显式路由
// 形状不同，见设计 §5.3）前台任何既有路径的行为零变化。
//
// **为什么是 `Route::miss()` 不是通配 `Route::get('[:path]', ...)`
// （阶段 19 批次四返工，2026-09-24 实拍）**：批次三最初用的是
// `Route::get('[:path]', 'UrlRuleDispatch/show')->pattern(['path' =>
// '.+'])->completeMatch()`，要求"必须是本文件最后一条规则"——但 ThinkPHP
// 按**声明顺序**匹配，这条通配规则一旦注册，会拦下**任何在它之后才注册
// 的路由**，不只是"本文件里排在它后面的规则"。`tests/Feature/Session/
// ValkeySessionDegradeHttpTest.php` 的两条全链路用例在路由加载完成后
// （`dispatchRequest()` 的 `$onRouteLoaded` 回调里）动态注册
// `s19v-probe/plain`/`s19v-probe/write` 两条探测路由，注册时机晚于本文件
// 的通配规则，于是被通配规则当场截胡，测试路由永远匹配不到——这不是
// 会话降级功能本身的缺陷，是路由声明顺序依赖的一个真实副作用，`main`
// 全量套件因此红了两条。
//
// `Route::miss($route, $method)` 注册的是"当前分组内**全部**规则都检查
// 完、依然没有一条匹配"时才触发的处理器，与其它规则的**注册时刻**无关
// （见 `think\route\RuleGroup::check()`：先遍历 `$rules`，全部返回
// `false` 之后才取 `getMissRule()`）——不管 `s19v-probe/plain` 是本文件
// 加载时就存在还是之后动态加进来的，它作为一条"真实存在的规则"始终会
// 被排进 `$rules` 一起检查，miss 处理器只在这些规则都不匹配时才轮到，
// 天然不会抢注册时序更晚的路由。第二个参数 `'get'` 把 miss 处理器限定在
// GET 方法：其它方法访问未匹配路径时 `getMissRule('post')` 等取不到
// （只有 `'get'` 键被注册，不会退回 `'*'`），继续走框架原有的"未定义路由"
// 判定，404/405 语义与本条兜底规则加入前一致。
//
// **`miss()` 目标只能是 Closure/类方法数组，不能是控制器/操作字符串**：
// `RuleItem::parseRule()` 对字符串目标走 `dispatchController()`，那条
// 路径把"规则之外的多余 URL 分段"当成 `k/v` 交替对解析进 `$vars`（见
// `Rule::parseUrlParams()`），miss 路由没有"规则"可言（`$rule` 传空
// 字符串），这套解析对一段不含 `/` 键值对结构的路径（如
// `vod/123.html`）完全取不出东西，且还会先丢弃掉 URL 的第一段
// （`array_slice($url, substr_count('', '/') + 1)`，取值恒为 1）——用
// 控制器字符串目标会导致 `UrlRuleDispatch::show()` 拿到的参数是错的甚至
// 缺失。改用闭包，绕开这整套按 `[:path]` 具名变量才生效的解析机制，直接
// 从 `$request->pathinfo()` 取原始路径（未经 `url_html_suffix` 剥离，
// `.html` 等后缀原样保留，`UrlRuleDispatch::show()` 因此也不再需要
// `$request->ext()` 补后缀那段逻辑，直接拿到的就是完整路径）。
Route::get(':lang', 'Index/index')->pattern(['lang' => $contentLang])->removeSlash()->completeMatch();

// ：已启用插件声明的前台路由与域名（v10 插件 `rewrite`/`domain`）。注册在全部核心规则之后、`miss` 兜底之前：
// 核心规则先声明先匹配；与 `url_rule` 兜底地址的冲突在启用时由 `PluginRouteService::validate()` 拒绝。
app(\app\common\plugin\PluginRouteService::class)->register();

Route::miss(function () {
    return app(\app\web\controller\UrlRuleDispatch::class)->show(request()->pathinfo());
}, 'get');
