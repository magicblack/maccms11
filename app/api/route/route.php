<?php

declare(strict_types=1);

// api 应用路由。约定见  第十章。

use app\api\middleware\EventsGlobalRateLimit;
use app\api\middleware\HotspotGlobalRateLimit;
use app\api\middleware\MemberWriteRateLimit;
use app\api\middleware\UserAuth;
use think\facade\Route;

// 应用根路径（存活探针）：`config/route.php` 的 `url_route_must` 为 true（安全硬性
// 要求，见该文件注释），未显式声明的路径一律 404——原先 `/` 命中的是 ThinkPHP 的
// 控制器自动解析（`Index::index()`），强制路由后必须显式声明，否则首页 404
// （2026-09-17 发布 <部署服务器> 时实测：release.sh 的健康检查探 `/` 得 404）。
// 只回骨架 JSON，无鉴权需求。
Route::get('/', 'Index/index')->completeMatch();
Route::get('qrcode', 'Qrcode/show')->completeMatch();
Route::get('site/shortcut', 'SiteShortcut/show')->completeMatch();

// 前台会员鉴权（docs/contracts/openapi.yaml api-auth 标签，阶段 6 前置批次
// 「前台会员鉴权」计划，作者裁定提前到阶段 6 做，是 6A/6B/6C 三个任务包的
// 共同依赖）。仿 admin/auth/route/route.php 的写法：登录/注册公开，登出/me
// 逐路由挂 UserAuth 中间件（非全局——大量前台接口本就允许游客访问）。
Route::post('auth/register', 'Auth/register')->completeMatch();
Route::post('auth/login', 'Auth/login')->completeMatch();
Route::post('auth/logout', 'Auth/logout')->completeMatch()->middleware(UserAuth::class);
Route::get('auth/me', 'Auth/me')->completeMatch()->middleware(UserAuth::class);

// 注册预检 + 找回密码（docs/contracts/openapi.yaml api-auth 标签，阶段 19
// 「运维支撑与合规收尾」计划任务包 19C「图形验证码与找回密码」）。均免
// 鉴权（找回密码本就是未登录场景）。
Route::post('auth/register/check', 'Auth/registerCheck')->completeMatch();
Route::post('auth/find-password', 'Auth/findPassword')->completeMatch();
Route::post('auth/find-password/code', 'Auth/findPasswordCode')->completeMatch();
Route::post('auth/find-password/reset', 'Auth/findPasswordReset')->completeMatch();

// 注册短信/邮件验证发码（docs/contracts/openapi.yaml api-auth 标签，阶段
// 19「运维支撑与合规收尾」计划任务包 19R）。免鉴权（注册本就是未登录
// 场景）。
Route::post('auth/register/code', 'Auth/registerCode')->completeMatch();

// 官方更新「唤醒检查」触发器（，docs/contracts/openapi.yaml
// api-update 标签，docs/contracts/update-protocol.md §18）。公开、无鉴权、
// **不接受任何参数**的 `curl` 触发器，只把下一次定时检查提前，不携带任何
// 安装授权。这里用 `rule()` 接住所有方法而不是只声明 POST：只声明 POST 时
// 方法不符会落到 404，而契约要求 GET/HEAD/PUT/DELETE 一律 405（控制器里
// 判方法后抛 method_not_allowed，无副作用）。
Route::rule('update/wake', 'Update/wake')->completeMatch();

// 图形验证码 + 验证码墙通行令牌（docs/contracts/openapi.yaml
// api-captcha/api-verify 标签，同批新增）。均免鉴权公开端点。
Route::get('captcha', 'Captcha/show')->completeMatch();
Route::post('verify/check', 'Verify/check')->completeMatch();

// 公开分类树（docs/contracts/openapi.yaml api-type 标签，2026-09-11 计划「分类切片」）
// 独立审核第一轮 P3.14：与 admin 端一致，统一 completeMatch()。
Route::get('types', 'Type/index')->completeMatch();

// 公开站点信息（docs/contracts/openapi.yaml api-site 标签，2026-09-11 计划「阶段 1」）。
Route::get('site', 'Site/show')->completeMatch();

// 主题呈现层配置公开下发（阶段 19 任务包 P1-8，对齐总表 P1-8，v10
// get_mctheme() 对应，docs/contracts/openapi.yaml api-theme-display
// 标签）。独立端点，不并入上面的 site（设计 §3.7：呈现层数据量明显更大，
// 混进 site 会让"站点信息"语义变得臃肿）。
Route::get('theme-display', 'ThemeDisplay/show')->completeMatch();

// adminloginbg 插件：后台登录背景（docs/contracts/openapi.yaml
// api-adminloginbg 标签，阶段 18「插件体系」计划任务包 18B）。免鉴权，
// 限频走 app\common\service\social\SocialRateLimiter（domain
// admin_login_bg），只返回图片地址与版权文案。
Route::get('admin-login-bg', 'AdminLoginBg/show')->completeMatch();

// 个性化推荐（docs/contracts/openapi.yaml api-recommend 标签，阶段 19
// 「运维支撑与合规收尾」计划任务包 19M）。免鉴权（登录态可选解析，登录
// 会员命中画像走个性化候选，游客/无画像降级为热门榜），限频走
// app\common\service\social\SocialRateLimiter（domain recommend）。
Route::get('recommend', 'Recommend/index')->completeMatch();

// 公开友情链接列表（docs/contracts/openapi.yaml api-link 标签，
// docs/contracts/theme-data.md「友情链接」一节，阶段 12「后台管理全集」
// 计划任务包 12C）。无鉴权，只读已启用的行。
Route::get('links', 'Link/index')->completeMatch();

// 播放失败反馈匿名上报（docs/contracts/openapi.yaml api-play-fail 标签，
// 阶段 12「后台管理全集」计划任务包 12C）。无鉴权，带 IP 限流（见
// `app\common\service\playfail\PlayFailReportService` 类文档）；与阶段
// 2D1 的 `POST /api/vods/{id}/play-fail` 是两个并存的独立端点，写入同一份
// `vod_play_fail` 数据。
Route::post('play-fails', 'PlayFail/report')->completeMatch();

// Same-origin HLS/media proxy for theme players when the browser cannot
// fetch CDN playlists (CORS / geo 404 shell). Public GET, allowlisted URLs.
Route::get('media-proxy', 'MediaProxy/show')->completeMatch();


// 公开影片查询（docs/contracts/openapi.yaml api-vod 标签，2026-09-11 计划
// 「阶段 2D」2D2 节）。`:id` 限数字，避免跟 `vods` 之外的静态路径混淆。
// 下面 2D1 的 hit/play-fail 端点用的是 POST，跟这两条 GET 路由方法不同，
// ThinkPHP 按 method+path 一起匹配，不会互相抢先（见
// tests/Feature/VodRoutePrecedenceTest.php 的验证）。
Route::get('vods', 'Vod/index')->completeMatch();
Route::get('vods/:id', 'Vod/show')->pattern(['id' => '\d+'])->completeMatch();

// 前台影片计数接入（docs/contracts/openapi.yaml api-vod 标签，2026-09-11
// 计划「阶段 2D：前台接口与计数」2D1）：点击计数、播放失败/切换上报。
// 均无鉴权、均不限流（阶段 7 风控范围）。
Route::post('vods/:id/hit', 'Vod/hit')->pattern(['id' => '\d+'])->completeMatch();
Route::post('vods/:id/play-fail', 'Vod/playFail')->pattern(['id' => '\d+'])->completeMatch();

// 影片密码校验（docs/contracts/openapi.yaml api-vod 标签，阶段 6A「播放/
// 阅读/下载流程」计划）：三路密码（详情/播放/下载）各自独立端点，均无需
// 登录（游客用 IP 身份），不挂 UserAuth 中间件。
Route::post('vods/:id/password', 'Vod/verifyPassword')->pattern(['id' => '\d+'])->completeMatch();
Route::post('vods/:id/play-password', 'Vod/verifyPlayPassword')->pattern(['id' => '\d+'])->completeMatch();
Route::post('vods/:id/down-password', 'Vod/verifyDownPassword')->pattern(['id' => '\d+'])->completeMatch();

// 影片顶踩/评分（docs/contracts/openapi.yaml api-vod 标签，阶段 6C「顶踩与
// 评分」计划）：均无需登录（游客/登录会员均可，去重口径不同），不挂
// UserAuth 中间件；成功一律 204 无响应体（计数变化走异步缓冲）。
Route::post('vods/:id/digg', 'Vod/digg')->pattern(['id' => '\d+'])->completeMatch();
Route::post('vods/:id/score', 'Vod/score')->pattern(['id' => '\d+'])->completeMatch();

// 公开文章查询与计数（docs/contracts/openapi.yaml api-art 标签，阶段 3C
// 「文章漫画前台」计划）。`:page` 从 1 起，不接受 0 或前导零（路由层直接
// 拦掉，与 `/pages/abc` 一样统一表现为路由未命中的 404）。
Route::get('arts', 'Art/index')->completeMatch();
Route::get('arts/:id', 'Art/show')->pattern(['id' => '\d+'])->completeMatch();
Route::get('arts/:id/pages/:page', 'Art/page')->pattern(['id' => '\d+', 'page' => '[1-9]\d*'])->completeMatch();
Route::post('arts/:id/hit', 'Art/hit')->pattern(['id' => '\d+'])->completeMatch();

// 文章密码校验（docs/contracts/openapi.yaml api-art 标签，阶段 6A「播放/
// 阅读/下载流程」计划）：art 只有一路密码（无 play/down 之分）。
Route::post('arts/:id/password', 'Art/verifyPassword')->pattern(['id' => '\d+'])->completeMatch();

// 文章顶踩/评分（docs/contracts/openapi.yaml api-art 标签，阶段 6C「顶踩与
// 评分」计划），同 vod 口径。
Route::post('arts/:id/digg', 'Art/digg')->pattern(['id' => '\d+'])->completeMatch();
Route::post('arts/:id/score', 'Art/score')->pattern(['id' => '\d+'])->completeMatch();

// 公开漫画查询与计数（docs/contracts/openapi.yaml api-manga 标签，阶段 3C
// 「文章漫画前台」计划）。
Route::get('mangas', 'Manga/index')->completeMatch();
Route::get('mangas/:id', 'Manga/show')->pattern(['id' => '\d+'])->completeMatch();
Route::get('mangas/:id/chapters/:sid/:nid', 'Manga/chapter')->pattern(['id' => '\d+', 'sid' => '\d+', 'nid' => '\d+'])->completeMatch();
Route::post('mangas/:id/hit', 'Manga/hit')->pattern(['id' => '\d+'])->completeMatch();

// 漫画密码校验（docs/contracts/openapi.yaml api-manga 标签，阶段 6A「播放/
// 阅读/下载流程」计划）：同 art，只有一路密码。
Route::post('mangas/:id/password', 'Manga/verifyPassword')->pattern(['id' => '\d+'])->completeMatch();

// 漫画顶踩/评分（docs/contracts/openapi.yaml api-manga 标签，阶段 6C「顶踩与
// 评分」计划），同 vod 口径。
Route::post('mangas/:id/digg', 'Manga/digg')->pattern(['id' => '\d+'])->completeMatch();
Route::post('mangas/:id/score', 'Manga/score')->pattern(['id' => '\d+'])->completeMatch();

// 公开演员查询与计数（docs/contracts/openapi.yaml api-actor 标签，阶段 4D
// 「前台与计数」计划）。
Route::get('actors', 'Actor/index')->completeMatch();
Route::get('actors/:id', 'Actor/show')->pattern(['id' => '\d+'])->completeMatch();
Route::post('actors/:id/hit', 'Actor/hit')->pattern(['id' => '\d+'])->completeMatch();

// 演员顶踩/评分（docs/contracts/openapi.yaml api-actor 标签，阶段 19 任务
// 包 P1-12「跨模块搜索与顶踩评分扩展」），同 vod 口径。
Route::post('actors/:id/digg', 'Actor/digg')->pattern(['id' => '\d+'])->completeMatch();
Route::post('actors/:id/score', 'Actor/score')->pattern(['id' => '\d+'])->completeMatch();

// 公开角色查询与计数（docs/contracts/openapi.yaml api-role 标签，阶段 4D
// 「前台与计数」计划）。
Route::get('roles', 'Role/index')->completeMatch();
Route::get('roles/:id', 'Role/show')->pattern(['id' => '\d+'])->completeMatch();
Route::post('roles/:id/hit', 'Role/hit')->pattern(['id' => '\d+'])->completeMatch();

// 角色顶踩/评分（docs/contracts/openapi.yaml api-role 标签，阶段 19 任务
// 包 P1-12「跨模块搜索与顶踩评分扩展」），同 vod 口径。
Route::post('roles/:id/digg', 'Role/digg')->pattern(['id' => '\d+'])->completeMatch();
Route::post('roles/:id/score', 'Role/score')->pattern(['id' => '\d+'])->completeMatch();

// 公开专题查询与计数（docs/contracts/openapi.yaml api-topic 标签，阶段 4D
// 「前台与计数」计划任务 4D-2「关联内容合并」）。
Route::get('topics', 'Topic/index')->completeMatch();
// 专题推荐位（docs/contracts/openapi.yaml api-topic 标签，阶段 19「运维
// 支撑与合规收尾」计划任务包 19M）：字面量路径，须排在 `topics/:id`
// （`\d+` 数字模式）之前登记——两者不会真的冲突（"recommend" 非数字），
// 但把字面量路由放在动态段前面是仓库既有习惯，便于阅读。
Route::get('topics/recommend', 'Topic/recommend')->completeMatch();
Route::get('topics/:id', 'Topic/show')->pattern(['id' => '\d+'])->completeMatch();
Route::post('topics/:id/hit', 'Topic/hit')->pattern(['id' => '\d+'])->completeMatch();

// 专题顶踩/评分（docs/contracts/openapi.yaml api-topic 标签，阶段 19 任务
// 包 P1-12「跨模块搜索与顶踩评分扩展」），同 vod 口径。
Route::post('topics/:id/digg', 'Topic/digg')->pattern(['id' => '\d+'])->completeMatch();
Route::post('topics/:id/score', 'Topic/score')->pattern(['id' => '\d+'])->completeMatch();

// 公开网址导航查询与计数（docs/contracts/openapi.yaml api-website 标签，
// 阶段 4D「前台与计数」计划）。`visit` 是带回流量上报，服务端不做 302
// 跳转（计划正文明确要求）。
Route::get('websites', 'Website/index')->completeMatch();
Route::get('websites/:id', 'Website/show')->pattern(['id' => '\d+'])->completeMatch();
Route::post('websites/:id/hit', 'Website/hit')->pattern(['id' => '\d+'])->completeMatch();
Route::post('websites/:id/visit', 'Website/visit')->pattern(['id' => '\d+'])->completeMatch();

// 网址导航顶踩/评分（docs/contracts/openapi.yaml api-website 标签，阶段
// 19 任务包 P1-12「跨模块搜索与顶踩评分扩展」），同 vod 口径。
Route::post('websites/:id/digg', 'Website/digg')->pattern(['id' => '\d+'])->completeMatch();
Route::post('websites/:id/score', 'Website/score')->pattern(['id' => '\d+'])->completeMatch();

// 公开直播分类/频道查询与计数（docs/contracts/openapi.yaml api-live 标签，
// 阶段 4D「前台与计数」计划）。`live-categories` 只有列表，没有单条详情、
// 没有点击计数（见 `LiveCategoryPublicService` 类注释）。
Route::get('live-categories', 'LiveCategory/index')->completeMatch();
Route::get('lives', 'Live/index')->completeMatch();
Route::get('lives/:id', 'Live/show')->pattern(['id' => '\d+'])->completeMatch();
Route::post('lives/:id/hit', 'Live/hit')->pattern(['id' => '\d+'])->completeMatch();

// 前台跨模块搜索（docs/contracts/openapi.yaml api-search 标签，阶段 5A
// 「搜索服务与前台接口」计划；`search/hot`/`search/history` 由阶段 5C
// 「关键词日志与热搜」计划新增）。静态路径段数各不相同，不会相互匹配冲突。
// ：全站热点预算（一个桶、四条路由共用），超限 429 带 `Retry-After`。
Route::get('search', 'Search/index')->completeMatch()->middleware(HotspotGlobalRateLimit::class);
Route::get('search/suggest', 'Search/suggest')->completeMatch()->middleware(HotspotGlobalRateLimit::class);
Route::get('search/hot', 'Search/hot')->completeMatch()->middleware(HotspotGlobalRateLimit::class);
Route::get('search/history', 'Search/history')->completeMatch();
Route::delete('search/history', 'Search/clearHistory')->completeMatch();

// AI 对话
Route::post('ai/chat', 'AiChat/chat')->completeMatch();
// AI 找片会话与流式响应：登录态可选，游客会话按 X-Client-Id。
Route::post('ai/responses', 'AiResponses/create')->completeMatch();
Route::post('ai/responses/client-tool-results', 'AiResponses/clientToolResults')->completeMatch();
Route::post('ai/responses/:id/feedback', 'AiResponses/feedback')->pattern(['id' => 'resp_[0-9a-f]{24}'])->completeMatch();
Route::get('ai/suggest', 'AiResponses/suggest')->completeMatch();
Route::get('ai/threads', 'AiThreads/index')->completeMatch();
Route::get('ai/threads/:id', 'AiThreads/show')->pattern(['id' => 'thr_[0-9a-f]{24}'])->completeMatch();
Route::delete('ai/threads/:id', 'AiThreads/delete')->pattern(['id' => 'thr_[0-9a-f]{24}'])->completeMatch();
Route::post('ai/threads/:id/archive', 'AiThreads/archive')->pattern(['id' => 'thr_[0-9a-f]{24}'])->completeMatch();
// ：会员文生图（异步任务）与语音转写，全部要求登录。`statuses` 须在 `images/:id` 之前登记。
// ：三个会员 AI **写**接口（生图/语音转写/AI 片单）在 `UserAuth` 之后挂按会员 + 按 IP 限流，
// 判定顺序固定为「限流 → 参数校验 → 扣额度 → 入队」。只挂写接口，查询/取消不属于写入口。
Route::post('ai/images', 'MemberAi/createImage')->completeMatch()->middleware([UserAuth::class, MemberWriteRateLimit::class]);
Route::get('ai/images/statuses', 'MemberAi/imageStatuses')->completeMatch()->middleware(UserAuth::class);
Route::get('ai/images/:id', 'MemberAi/showImage')->pattern(['id' => '[1-9][0-9]{0,18}'])->completeMatch()->middleware(UserAuth::class);
Route::post('ai/voice/transcriptions', 'MemberAi/transcribe')->completeMatch()->middleware([UserAuth::class, MemberWriteRateLimit::class]);
// ：AI 片单生成（登录）。
Route::post('ai/playlists', 'MemberPlaylist/create')->completeMatch()->middleware([UserAuth::class, MemberWriteRateLimit::class]);
Route::get('ai/playlists/generations/:id', 'MemberPlaylist/show')->pattern(['id' => '[1-9][0-9]{0,18}'])->completeMatch()->middleware(UserAuth::class);
Route::post('ai/playlists/generations/:id/cancel', 'MemberPlaylist/cancel')->pattern(['id' => '[1-9][0-9]{0,18}'])->completeMatch()->middleware(UserAuth::class);

// 前台会员「收藏/想看/播放历史与续播」（docs/contracts/openapi.yaml
// api-user-record 标签，阶段 6 计划任务包 6B「收藏与观看历史」）。观看历史/
// 收藏一律需要登录（计划「v11 取舍」第 4 条），全部端点挂 UserAuth。
// `records/:id` 与 `records`（清空）都是 DELETE 但段数不同，不会互相误命中。
Route::post('user/records', 'UserRecord/create')->completeMatch()->middleware(UserAuth::class);
Route::get('user/records', 'UserRecord/index')->completeMatch()->middleware(UserAuth::class);
Route::get('user/play-history-preview', 'UserRecord/playHistoryPreview')->completeMatch()->middleware(UserAuth::class);
Route::delete('user/records/:id', 'UserRecord/delete')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::delete('user/records', 'UserRecord/clear')->completeMatch()->middleware(UserAuth::class);
// 按作品查已读章节（v10 `get_read_chapters` 的原生对应物）
Route::get('user/read-chapters', 'UserRecord/readChapters')->completeMatch()->middleware(UserAuth::class);

// 会员中心：资料修改 / 改密码（docs/contracts/openapi.yaml api-user 标签，
// 阶段 7「用户与账号」计划任务包 7B）。均需登录。
Route::put('user/profile', 'User/updateProfile')->completeMatch()->middleware(UserAuth::class);
Route::put('user/password', 'User/changePassword')->completeMatch()->middleware(UserAuth::class);

// 会员头像上传/删除（docs/contracts/openapi.yaml api-user 标签，阶段 19
// 「运维支撑与合规收尾」计划任务包 19M）。均需登录。
Route::post('user/portrait', 'User/uploadPortrait')->completeMatch()->middleware(UserAuth::class);
Route::delete('user/portrait', 'User/removePortrait')->completeMatch()->middleware(UserAuth::class);

// 绑定/解绑手机号、邮箱（docs/contracts/openapi.yaml api-user 标签，阶段
// 19「运维支撑与合规收尾」计划任务包 19U「前台会员中心」B 段）。均需登录。
Route::post('user/bind/send-code', 'UserBind/sendCode')->completeMatch()->middleware(UserAuth::class);
Route::post('user/bind', 'UserBind/bind')->completeMatch()->middleware(UserAuth::class);
Route::post('user/unbind', 'UserBind/unbind')->completeMatch()->middleware(UserAuth::class);

// 前台会员「邀请关系」（docs/contracts/openapi.yaml api-user-invite 标签，
// 阶段 7 计划任务包 7D「邀请关系与用户画像」）。三个端点都需要登录。
// `invite/summary` 是阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-2
// 新增的会员端聚合视图，段数与 `invite-code`/`invitees` 均不同，不会
// 相互误命中。
Route::post('user/invite-code', 'UserInvite/generateCode')->completeMatch()->middleware(UserAuth::class);
Route::get('user/invitees', 'UserInvite/invitees')->completeMatch()->middleware(UserAuth::class);
Route::get('user/invite/summary', 'UserInvite/summary')->completeMatch()->middleware(UserAuth::class);

// 前台积分（docs/contracts/api-points.md，阶段 11「会员变现」计划任务包
// 11A「积分体系与流水台账」）。均需登录，业务规则全部在
// `app\common\service\points\PointsLedgerService`。
Route::get('user/points', 'UserPoints/show')->completeMatch()->middleware(UserAuth::class);
Route::get('user/points/ledger', 'UserPoints/ledger')->completeMatch()->middleware(UserAuth::class);
// 会员删除自己的积分流水。
Route::delete('user/points/ledger', 'UserPoints/destroy')->completeMatch()->middleware(UserAuth::class);

// 前台签到 + 任务（docs/contracts/api-points.md，阶段 11「会员变现」计划
// 任务包 11B「签到 + 任务 + 里程碑」）。均需登录。任务**没有**上报进度的
// 接口——进度由 `app\common\service\task\TaskProgressService` 在既有行为
// 点服务端自增（计划「v11 取舍」第 11 条）。
Route::post('sign/checkin', 'Sign/checkin')->completeMatch()->middleware(UserAuth::class);
Route::get('sign/info', 'Sign/info')->completeMatch()->middleware(UserAuth::class);
Route::post('sign/milestones/:id/claim', 'Sign/claimMilestone')->pattern(['id' => '\d+'])->completeMatch()
    ->middleware(UserAuth::class);
Route::get('tasks', 'Task/index')->completeMatch()->middleware(UserAuth::class);
Route::post('tasks/:id/claim', 'Task/claim')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);

// 对外供应 + 外部接收（docs/contracts/openapi.yaml api-provide/api-ingest
// 标签，阶段 8「采集与数据交换」计划任务包 8C）。均不挂 UserAuth——鉴权
// 走各自独立的 `?key=` token（`ProvideService`/`IngestService` 内部按
// `config.provide` 校验），不是本站会员登录态。
Route::get('provide/:type', 'Provide/show')->pattern(['type' => 'vod|art|manga'])->completeMatch();
Route::post('ingest/:type', 'Ingest/create')->pattern(['type' => 'vod|art|manga'])->completeMatch();

// 评论（docs/contracts/openapi.yaml api-comment 标签，阶段 9「互动与社交」
// 计划任务包 9B）。均不挂 UserAuth——是否要求登录由 `config.comment.login`
// 运行时决定（`CommentService::create()` 内部判断），游客/登录会员用同一
// 端点，不是两套路由；`vote()`/`report()` 恒不要求登录（顶踩/举报游客也能
// 做，同 `POST /api/vods/{id}/digg` 既定口径）。
Route::get('comments', 'Comment/index')->completeMatch();
Route::post('comments', 'Comment/store')->completeMatch();
Route::post('comments/:id/vote', 'Comment/vote')->pattern(['id' => '\d+'])->completeMatch();
Route::post('comments/:id/report', 'Comment/report')->pattern(['id' => '\d+'])->completeMatch();

// SSE 实时推送（docs/contracts/openapi.yaml api-sse 标签，docs/contracts/sse.md，
// 阶段 9「互动与社交」任务包 9A）。不挂 UserAuth——公共房间频道允许游客
// 订阅，登录态可选，只用于个人频道鉴权（见 Sse::stream()/SseHub::authorizeChannels()）。
Route::get('sse/stream', 'Sse/stream')->completeMatch();
// ：社交实时推送配置发现（v10 `GET /addons/socialws/index/config`），公开，不挂 `UserAuth`。
Route::get('social/realtime-config', 'SocialRealtime/config')->completeMatch();

// 关注（docs/contracts/openapi.yaml api-follow 标签，阶段 9「互动与社交」
// 计划任务包 9E）。全部端点要求登录（v11 取舍：关注不存在游客身份）。
Route::post('follow/:id', 'Follow/follow')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::delete('follow/:id', 'Follow/unfollow')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::get('follow/following', 'Follow/following')->completeMatch()->middleware(UserAuth::class);
Route::get('follow/followers', 'Follow/followers')->completeMatch()->middleware(UserAuth::class);
Route::get('follow/:id/mutual', 'Follow/mutual')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::get('follow/:id/status', 'Follow/status')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
// 会员 AI 用量：登录态可选，游客返回 login_required，不挂 UserAuth。须在 users/:id 之前登记。
Route::get('users/me/quota', 'UserAiQuota/show')->completeMatch();
Route::get('users/:id', 'UserPublic/profile')->pattern(['id' => '\d+'])->completeMatch();
Route::get('users/:id/following', 'UserPublic/following')->pattern(['id' => '\d+'])->completeMatch();
Route::get('users/:id/followers', 'UserPublic/followers')->pattern(['id' => '\d+'])->completeMatch();
Route::get('users/:id/feed', 'UserPublic/feed')->pattern(['id' => '\d+'])->completeMatch();

// 私信（docs/contracts/openapi.yaml api-pm 标签，阶段 9「互动与社交」计划
// 任务包 9E）。全部端点要求登录。段数固定的静态路径（settings/blocks/
// conversations）与 `:peerId` 动态路径不会互相误命中。
//
// 排错记录：控制器动作名不能与"其它某条路由的完整 URL 文本"撞车——
// `think\route\RuleGroup::addRule()` 会把路由目标字符串（如 `Pm/messages`）
// 原样注册进反向路由的"标识"表（`RuleName::setName()`，未显式调用
// `->name()` 时的默认行为），`RuleGroup::checkUrl()` 用请求 URL 反查这张表，
// 一旦查到同名标识但其真实 `rule` 不等于当前 URL，就整体判定这条 URL
// "已被注册为具名路由、不允许直接访问"而直接判失败——与请求方法、
// 目标控制器完全无关，纯粹是字符串撞名。本例中 `Pm/messages`（会话消息
// 端点的目标）与 `pm/messages`（发送私信端点的 URL）大小写不敏感撞车，
// 曾导致 `POST /api/pm/messages` 被误判、退化成框架默认 URL 自动派发
// （按 URL 段直接解析成 `Pm::messages()`，而不是我们要的 `Pm::send()`），
// 表现为该动作签名要求的 `$peerId` 参数收不到值而 500。修复：把会话消息
// 端点的动作名改成 `conversationMessages`，不再与任何路由的字面 URL 撞名；
// 已补充回归测试固定这条路由行为（见 `tests/Feature/PmHttpTest.php`）。
Route::post('pm/messages', 'Pm/send')->completeMatch()->middleware(UserAuth::class);
Route::get('pm/conversations', 'Pm/conversations')->completeMatch()->middleware(UserAuth::class);
// ：私信未读总数（v10 `user_pm/unread`），前台角标用。
Route::get('pm/unread-count', 'Pm/unreadCount')->completeMatch()->middleware(UserAuth::class);
Route::get('pm/conversations/:peerId/messages', 'Pm/conversationMessages')->pattern(['peerId' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::post('pm/conversations/:peerId/read', 'Pm/markRead')->pattern(['peerId' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::delete('pm/conversations/:peerId', 'Pm/deleteConversation')->pattern(['peerId' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::post('pm/blocks/:id', 'Pm/block')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::delete('pm/blocks/:id', 'Pm/unblock')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::get('pm/blocks', 'Pm/listBlocks')->completeMatch()->middleware(UserAuth::class);
Route::put('pm/settings', 'Pm/updateSettings')->completeMatch()->middleware(UserAuth::class);
Route::get('pm/settings', 'Pm/getSettings')->completeMatch()->middleware(UserAuth::class);

// 动态流（docs/contracts/openapi.yaml api-feed 标签，阶段 9「互动与社交」
// 计划任务包 9E）。两个时间线（自己的／关注的人的）均要求登录（v11 取舍
// 第 13 条：私信与动态一律要求登录，不得用游客/IP 身份做可见性控制）。
Route::get('feed/me', 'Feed/me')->completeMatch()->middleware(UserAuth::class);
Route::get('feed/following', 'Feed/following')->completeMatch()->middleware(UserAuth::class);
// 留言板 + 分享（docs/contracts/api-gbook.md，阶段 9「互动与社交」计划任务
// 包 9C）。留言提交/列表不挂 UserAuth——游客/登录会员同一端点，是否要求
// 登录、是否需要 `name` 由 `config.gbook.login` 运行时决定（同 comment 口径）；
// 分享同样不挂 UserAuth，按天去重与限频在 Service 内部处理。
Route::get('gbook', 'Gbook/index')->completeMatch();
Route::post('gbook', 'Gbook/store')->completeMatch();
Route::post('share', 'Share/store')->completeMatch();
// 弹幕（docs/contracts/openapi.yaml api-danmaku 标签，阶段 9「互动与社交」
// 计划任务包 9D）。均不挂 UserAuth——是否要求登录由 `config.danmaku.login`
// 运行时决定，`report()` 恒不要求登录（同 `comments` 既定口径）。不走 SSE，
// 见 `DanmakuService` 类文档。
Route::get('danmaku', 'Danmaku/index')->completeMatch();
Route::get('danmaku/dplayer', 'Danmaku/dplayer')->completeMatch();
Route::post('danmaku', 'Danmaku/store')->completeMatch();
Route::post('danmaku/:id/report', 'Danmaku/report')->pattern(['id' => '\d+'])->completeMatch();

// 聊天室（docs/contracts/openapi.yaml api-chatroom 标签，阶段 9「互动与
// 社交」计划任务包 9D）。均不挂 UserAuth——是否要求登录由
// `config.chatroom.login` 运行时决定。发送成功后经上面的 `sse/stream`
// 频道 `room:vod:<vod_id>` 实时推送，`GET chatroom/messages` 是断线/不支持
// SSE 时的兜底增量拉取（v11 取舍第 1 条）。
Route::get('chatroom/messages', 'Chatroom/index')->completeMatch();
Route::post('chatroom/messages', 'Chatroom/store')->completeMatch();
Route::post('chatroom/messages/:id/report', 'Chatroom/report')->pattern(['id' => '\d+'])->completeMatch();

// 埋点上报（docs/contracts/openapi.yaml api-analytics 标签，阶段 16
// 「AI 与数据分析」计划任务包 16A）。均不挂 UserAuth——匿名访问，不采集
// 任何用户标识（取舍 8），限频/白名单在 Service 内部处理。
Route::post('pv', 'Analytics/pv')->completeMatch();
Route::post('heartbeat', 'Analytics/heartbeat')->completeMatch();
// ：events 走独立全站桶，不再与搜索三条路由共用 `SCOPE_HOTSPOT`。
Route::post('events', 'Analytics/events')->completeMatch()->middleware(EventsGlobalRateLimit::class);

// 站内通知（docs/contracts/openapi.yaml api-notify 标签，阶段 10「通知
// 体系」计划任务包 10A）。全部端点需要登录，挂 `UserAuth`——通知天然是
// "会员自己的"数据，不存在游客态。`GET notifications` 把定向 + 广播合并
// 成一个时间线返回，见 `NotifyService::list()`。
Route::get('notifications', 'Notification/index')->completeMatch()->middleware(UserAuth::class);
Route::get('notifications/unread-count', 'Notification/unreadCount')->completeMatch()->middleware(UserAuth::class);
Route::post('notifications/:id/read', 'Notification/read')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::post('notifications/read-all', 'Notification/readAll')->completeMatch()->middleware(UserAuth::class);

// 邮件退订落地页（docs/contracts/admin-mail.md，阶段 10「通知体系」计划
// 任务包 10B）。公开端点，不挂 UserAuth——身份完全来自签名令牌本身（HMAC
// + TTL），见 `app\common\service\mail\MailUnsubscribeTokenService`。
Route::get('mail/unsubscribe', 'MailUnsubscribe/show')->completeMatch();
// Web Push 浏览器订阅（docs/contracts/openapi.yaml api-push 标签，阶段 10
// 「通知体系」计划任务包 10D）。不挂 UserAuth——游客也可以订阅站点级推送
// （`user_id=0`），登录态经 `UserAuthService::resolveRequestUser()` 可选
// 解析，见 `app\api\controller\Push`。
Route::post('push/subscribe', 'Push/subscribe')->completeMatch();
Route::delete('push/subscribe', 'Push/unsubscribe')->completeMatch();
Route::get('push/vapid', 'Push/vapid')->completeMatch();
// 储值订单 + 支付方式 + 卡密（docs/contracts/api-trade.md，阶段 11「会员
// 变现」计划任务包 11C）。下单/查单/卡密核销/内容解锁/组升级均需登录，
// 挂 `UserAuth`。`pay/notify/:driver` 是支付网关回调，**不挂鉴权中间件**
// （v11 取舍 5：网关不会带我们的会员 token），限频与验签在
// `OrderService::handleNotify()` 内部处理，路由层只负责把 `:driver` 传下去。
// `GET trade/pay-config`（THM-1）：公开，不挂 `UserAuth`；登录态由 `Trade::payConfig()`
// 经 `resolveRequestUser()` 可选解析。
Route::get('trade/pay-config', 'Trade/payConfig')->completeMatch();
Route::post('trade/orders', 'Trade/createOrder')->completeMatch()->middleware(UserAuth::class);
Route::get('trade/orders/:code', 'Trade/showOrder')->pattern(['code' => '[0-9A-Za-z]{1,30}'])->completeMatch()->middleware(UserAuth::class);
Route::rule('trade/pay/notify/:driver', 'Trade/notify', 'GET|POST')->pattern(['driver' => '[a-z]{1,20}'])->completeMatch();
Route::post('trade/cards/redeem', 'Trade/redeemCard')->completeMatch()->middleware(UserAuth::class);
Route::post('trade/content/unlock', 'Trade/unlockContent')->completeMatch()->middleware(UserAuth::class);
Route::post('trade/groups/upgrade', 'Trade/upgradeGroup')->completeMatch()->middleware(UserAuth::class);

// AI 短视频插件 aivideo 的计划任务地址（docs/contracts/openapi.yaml admin-plugin-aivideo 标签，，v10 addons/mpt Api::cron）：公开，
// 校验插件设置的 cron_token，按 IP 限频。
Route::get('plugins/aivideo/cron', 'PluginAivideo/cron')->completeMatch();

Route::get('plugins/kanjutheme/playlists/explore', 'PluginKanjutheme/playlistsExplore')->completeMatch();
Route::get('plugins/kanjutheme/playlists/by-code/:code', 'PluginKanjutheme/playlistsByCode')->pattern(['code' => '[A-Za-z0-9]{1,16}'])->completeMatch();
Route::get('plugins/kanjutheme/playlists/favorites', 'PluginKanjutheme/playlistsFavorites')->completeMatch()->middleware(UserAuth::class);
Route::get('plugins/kanjutheme/playlists', 'PluginKanjutheme/playlistsIndex')->completeMatch()->middleware(UserAuth::class);
Route::post('plugins/kanjutheme/playlists', 'PluginKanjutheme/playlistsStore')->completeMatch()->middleware(UserAuth::class);
Route::get('plugins/kanjutheme/playlists/:id', 'PluginKanjutheme/playlistsShow')->pattern(['id' => '\d+'])->completeMatch();
Route::patch('plugins/kanjutheme/playlists/:id', 'PluginKanjutheme/playlistsUpdate')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::delete('plugins/kanjutheme/playlists/:id', 'PluginKanjutheme/playlistsDestroy')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::post('plugins/kanjutheme/playlists/:id/items', 'PluginKanjutheme/playlistsAddItem')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::delete('plugins/kanjutheme/playlists/:id/items/:vod_id', 'PluginKanjutheme/playlistsRemoveItem')->pattern(['id' => '\d+', 'vod_id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::post('plugins/kanjutheme/playlists/:id/share', 'PluginKanjutheme/playlistsShare')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::post('plugins/kanjutheme/playlists/:id/favorite', 'PluginKanjutheme/playlistsFavorite')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::delete('plugins/kanjutheme/playlists/:id/favorite', 'PluginKanjutheme/playlistsUnfavorite')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::get('plugins/kanjutheme/watch-calendar/summary', 'PluginKanjutheme/watchCalendarSummary')->completeMatch();
Route::get('plugins/kanjutheme/watch-calendar', 'PluginKanjutheme/watchCalendarIndex')->completeMatch();
Route::get('plugins/kanjutheme/short-drama/feed', 'PluginKanjutheme/shortDramaFeed')->completeMatch();
Route::get('plugins/kanjutheme/midnight/feed', 'PluginKanjutheme/midnightFeed')->completeMatch();
Route::get('plugins/kanjutheme/midnight/gen-covers', 'PluginKanjutheme/midnightGenCovers')->completeMatch();
Route::post('plugins/kanjutheme/midnight/playlists/top/play', 'PluginKanjutheme/midnightPlaylistsTopPlay')->completeMatch()->middleware(UserAuth::class);
Route::post('plugins/kanjutheme/midnight/playlists/random/play', 'PluginKanjutheme/midnightPlaylistsRandomPlay')->completeMatch()->middleware(UserAuth::class);
Route::post('plugins/kanjutheme/midnight/playlists/similar/play', 'PluginKanjutheme/midnightPlaylistsSimilarPlay')->completeMatch()->middleware(UserAuth::class);
Route::post('plugins/kanjutheme/midnight/playlists/smart/play', 'PluginKanjutheme/midnightPlaylistsSmartPlay')->completeMatch()->middleware(UserAuth::class);
Route::get('plugins/kanjutheme/suggest', 'PluginKanjutheme/suggestIndex')->completeMatch();
Route::post('plugins/kanjutheme/reports/batch', 'PluginKanjutheme/reportsBatch')->completeMatch();
Route::get('plugins/kanjutheme/announcements/manifest', 'PluginKanjutheme/announcementsManifest')->completeMatch();
Route::post('plugins/kanjutheme/playback/skip-settings/report', 'PluginKanjutheme/skipSettingsReport')->completeMatch()->middleware(UserAuth::class);
Route::get('plugins/kanjutheme/playback/skip-settings', 'PluginKanjutheme/skipSettingsShow')->completeMatch()->middleware(UserAuth::class);
Route::get('plugins/kanjutheme/preferences', 'PluginKanjutheme/preferencesIndex')->completeMatch();
Route::post('plugins/kanjutheme/users/me/preferences/labels', 'PluginKanjutheme/preferencesLabelsStore')->completeMatch()->middleware(UserAuth::class);
Route::delete('plugins/kanjutheme/users/me/preferences/labels/:id', 'PluginKanjutheme/preferencesLabelsDestroy')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
Route::get('plugins/kanjutheme/collections/today', 'PluginKanjutheme/collectionsToday')->completeMatch();
Route::get('plugins/kanjutheme/users/me/library/status', 'PluginKanjutheme/libraryStatus')->completeMatch()->middleware(UserAuth::class);
Route::post('plugins/kanjutheme/users/me/library/sync', 'PluginKanjutheme/librarySync')->completeMatch()->middleware(UserAuth::class);


// `mpt`（会员付费点播）插件（docs/contracts/openapi.yaml api-mpt 标签，
// 阶段 18「插件体系」计划任务包 18D）：花积分解锁一条按分类/专题批量
// 定价的规则，需登录。与上面 `trade/content/unlock`（阶段 11C 单片
// 解锁）是两个独立入口。
Route::post('mpt/rules/unlock', 'Mpt/unlockRule')->completeMatch()->middleware(UserAuth::class);

// 优惠券（docs/contracts/api-coupon.md，阶段 11「会员变现」计划任务包
// 11D「优惠券 + 秒杀」）：领取/查看均需登录。`coupons/mine` 用独立前缀
// 而不是嵌套在 `coupons/:id` 下，避免跟数字 id 产生路径歧义（同
// `collect-runs`/`cj-contents` 的既定写法）。使用优惠券在
// `POST /api/trade/orders` 的 `coupon_id` 字段，不在本文件。
Route::get('coupons', 'Coupon/index')->completeMatch()->middleware(UserAuth::class);
Route::get('coupons/mine', 'Coupon/mine')->completeMatch()->middleware(UserAuth::class);
Route::post('coupons/:id/claim', 'Coupon/claim')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);

// 秒杀（docs/contracts/api-seckill.md，阶段 11「会员变现」计划任务包
// 11D「优惠券 + 秒杀」）：查看进行中的活动/下单均需登录。
Route::get('seckills', 'Seckill/index')->completeMatch()->middleware(UserAuth::class);
Route::post('seckills/:id/purchase', 'Seckill/purchase')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
// 积分商城（docs/contracts/api-points.md「积分商城」一节，阶段 11「会员
// 变现」计划任务包 11E「积分商城 + 提现」）。商品列表公开（游客也能看
// 兑换需要什么），兑换下单/查单需要登录。
Route::get('mall/goods', 'Mall/goods')->completeMatch();
Route::post('mall/orders', 'Mall/createOrder')->completeMatch()->middleware(UserAuth::class);
Route::get('mall/orders', 'Mall/orders')->completeMatch()->middleware(UserAuth::class);
Route::get('mall/orders/:id', 'Mall/showOrder')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);

// 提现（docs/contracts/api-points.md「提现」一节，阶段 11「会员变现」
// 计划任务包 11E「积分商城 + 提现」）。均需登录。
Route::post('cash/apply', 'Cash/apply')->completeMatch()->middleware(UserAuth::class);
Route::get('cash', 'Cash/index')->completeMatch()->middleware(UserAuth::class);
Route::get('cash/:id', 'Cash/show')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);
// 会员自行撤销待审核提现申请（阶段 19U，见 CashService::cancel() 类文档）。
Route::post('cash/:id/cancel', 'Cash/cancel')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);

// 社交登录（docs/contracts/openapi.yaml api-oauth/api-user-oauth-binding
// 标签，阶段 13「系统设置与外部整合」计划任务包 13D）。`:provider` 限
// 小写字母（同 `trade/pay/notify/:driver` 既定写法），是否已实现由
// `OAuthProviderRegistry` 运行时判定，未登记一律 422
// `oauth_provider_unsupported`。`authorize`/`callback` 不挂 UserAuth——
// 前者匿名可用，后者是第三方浏览器重定向回来的落地点，天然不带
// Authorization 头；登录态下的显式绑定走下面 `user/oauth-bindings` 三个
// 端点，均需登录。
// ：当前对前台可见的第三方登录方式（无鉴权，不含凭据）。
Route::get('oauth/providers', 'OAuth/providers')->completeMatch();
Route::get('oauth/:provider/authorize', 'OAuth/authorize')->pattern(['provider' => '[a-z]{1,20}'])->completeMatch();
Route::get('oauth/:provider/callback', 'OAuth/callback')->pattern(['provider' => '[a-z]{1,20}'])->completeMatch();
Route::post('user/oauth-bindings', 'UserOAuth/create')->completeMatch()->middleware(UserAuth::class);
Route::get('user/oauth-bindings', 'UserOAuth/index')->completeMatch()->middleware(UserAuth::class);
Route::delete('user/oauth-bindings/:id', 'UserOAuth/delete')->pattern(['id' => '\d+'])->completeMatch()->middleware(UserAuth::class);

// SEO 元数据 + robots.txt（docs/contracts/openapi.yaml api-seo/api-robots
// 标签，阶段 14「SEO、静态化、多域名」计划任务包 14C）。均无鉴权，游客
// 可读；域名信息来自 `DomainResolve` 中间件（api 应用全局中间件），两个
// 控制器都不读取 `Host`，见各自类文档"取舍 3"一节。
Route::get('seo/meta', 'Seo/meta')->completeMatch();
Route::get('robots', 'Robots/show')->completeMatch();

// 微信公众号被动回复（docs/contracts/openapi.yaml api-wechat 标签，阶段
// 19「微信公众号对接」计划  §4）。同一路径 GET/POST 两条方法各自独立：GET 是微信公众平台
// 「服务器配置」页面的一次性连通性验证，POST 是日常消息/事件推送。均不
// 挂 `UserAuth`（同 `trade/pay/notify/:driver`/`oauth/:provider/callback`
// 既定的「第三方回调」范式，微信服务器没有本站会话），验签/限频在
// `app\common\service\wechat\WechatSignatureService` 内部处理。
Route::get('wechat', 'Wechat/verify')->completeMatch();
Route::post('wechat', 'Wechat/receive')->completeMatch();
