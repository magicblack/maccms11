<?php

declare(strict_types=1);

// web 应用专属中间件（think-multi-app 'app' 分组，只在解析出 web 应用后加载）。
//
// LoadLangPack：web 应用的语言由 URL 前缀决定，是「URL 是语言的唯一权威」
// （规范 11.2）这条硬约束唯一适用的地方；admin/api 的语言选择走
// app\common\util\LangResolver，不用这个（审核 P1 决议第 4 条）。
//
// SessionInit：只有 web 应用的页面渲染需要会话；admin/api 是无状态的 Bearer
// token API，不下发 session cookie，也就不需要在每次请求上都先初始化 session、
// 依赖 Valkey 可达（审核 P1 决议第 7 条）。驱动固定 cache+redis
// （规范第四章无状态铁律，见 config/session.php）。
//
// DomainResolve（阶段 18U「静态生成」新增）：把当前请求命中的域名绑定信息
// 写入 $request->domainContext，供 app\common\util\PageCacheGate 构造页面
// 缓存 key（14B `PageCacheService::buildKey()` 的域名分量）。类本身定义在
// app\api\middleware 命名空间下（14A 交付时只服务 api 应用），本包直接复用
// 同一个类而不复制一份——它不依赖任何 api 专属状态，构造函数只接
// DomainResolver，行为与挂载的 app 无关；该类文档已同步更新，不再断言
// "只在 api 应用生效"。
//
// 阶段 19A「维护模式、安全响应头 / CSP、XSS 输入过滤接线」新增
// SecurityHeaders/MaintenanceMode/XssInputFilter 三项，与 18U 的
// DomainResolve 合并时按以下顺序排列（18U/19A 各自独立开发，两个任务包
// 都只新增、不删除既有条目）：
//
// 1. SecurityHeaders 最外层——对本应用任何响应，包括下面 MaintenanceMode
//    短路产生的 503，都要追加安全头；
// 2. DomainResolve 排在 MaintenanceMode 之前——维护模式的豁免路由判断、
//    以及请求真正进入业务逻辑后 PageCacheGate 构造缓存 key，都可能需要
//    domainContext；即使当前 MaintenanceMode 尚未读它，也不应该让"域名
//    解析"这一通用的前置步骤排在业务短路判断之后，否则将来 MaintenanceMode
//    要按域名区分豁免策略时又要重新调整顺序；
// 3. XssInputFilter 最内层——MaintenanceMode 短路时它根本不会执行，
//    见该类文档。
//
// BrowserJumpGuard：微信 / QQ 内置浏览器的「请用浏览器打开」引导页，
// 出厂关闭。必须排在 MaintenanceMode 之后（v10 构造函数里站点关闭先于它）、PcWapSwitch 之前；PWA 三件套与
// healthz、player 脚本在类内豁免。
//
// PcWapSwitch（阶段 18W「多站（站群）能力」计划任务包 18W-3「请求识别与
// 站点模板落地」新增）：排在 MaintenanceMode 之后——维护模式已经短路的
// 请求没有必要再算一遍 PC/WAP 切换与模板选择（维护页面本身不区分设备），
// 省掉这一份工作；排在 XssInputFilter 之前，两者互不依赖，谁先谁后都
// 不影响对方，沿用"通用前置步骤靠前"的既定排列习惯。命中独立 WAP 域名
// 的 302 跳转会直接在这一层短路，XssInputFilter/控制器/PageCacheGate 都
// 不会执行——这正是"302 响应不得写入页面缓存"的实现方式，见该类文档。
//
// ThemePreviewResolve：识别前台预览态（有效的
// td_preview/td_theme/td_pt），把 activeTemplatePack 改成被预览的包。必须排在 PcWapSwitch 之后
// （它写 activeTemplatePack，本类要覆盖）；令牌无效一律忽略，请求照常按线上模板渲染。
return [
    // ：访问日志要包住应用分组里短路/抛出的响应，必须排第一（见 AccessLogSampler 类文档）
    \app\common\middleware\AccessLogSampler::class,
    \think\middleware\LoadLangPack::class,
    \app\web\middleware\PwaSessionInit::class,
    \app\common\middleware\SecurityHeaders::class,
    \app\api\middleware\DomainResolve::class,
    // ：大陆 IP 限制排在维护模式之前（v10 先 check_ip_limit 后 check_site_status）。
    \app\common\middleware\MainlandIpLimit::class,
    \app\common\middleware\MaintenanceMode::class,
    \app\common\middleware\BrowserJumpGuard::class,
    // ：v10 支付回调旧地址 `index.php/payment/notify/pay_type/<驱动>`。排在上面三项之后（v10 index Base 的
    // IP 限制、关站、内置浏览器引导对它同样生效），PcWapSwitch（回调不能被 302）与 XssInputFilter（回调原文原样验签）之前。
    \app\web\middleware\LegacyIndexPaymentNotify::class,
    // MockEpayGateway 仅本地调试用，不挂全局链（见 app/web/middleware/MockEpayGateway.php）
    \app\common\middleware\PcWapSwitch::class,
    \app\common\middleware\ThemePreviewResolve::class,
    \app\common\middleware\ContentLangRedirectMiddleware::class,
    // ：GET/HEAD 页面按页面 Cookie 识别会员（见类文档）。排在 PopedomFilterResolve 之前，它按会员身份算隐藏分类。
    \app\web\middleware\PageUserResolve::class,
    // 前台列表按会员组可见分类过滤：只在 web 应用解析隐藏分类集合，原生 /api/* 不受影响。
    \app\common\middleware\PopedomFilterResolve::class,
    // ：服务端浏览采集（v10 `analytics.server_track`），拿到响应后执行；维护模式、IP 限制等短路的响应走不到这里。
    \app\web\middleware\ServerPageviewTrack::class,
    \app\web\middleware\SpiderStatTrack::class,
    \app\common\middleware\XssInputFilter::class,
    // ：v10 前台评论、留言板旧接口 `index.php/comment|gbook/<动作>`（含 POST）。排在最后：上面的 IP 限制、关站、
    // 模板选择、请求清洗对它同样生效（v10 `index` 模块同样经过这些）。
    \app\web\middleware\LegacyIndexSocial::class,
    // ：v10 `home.js` POST 调用的 `index.php/ajax/*`（评分）与 `index.php/user/{login,logout}`，排位理由同上。
    \app\web\middleware\LegacyIndexAjaxPost::class,
];
