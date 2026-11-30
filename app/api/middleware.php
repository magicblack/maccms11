<?php

declare(strict_types=1);

// api 应用专属中间件（think-multi-app 'app' 分组），规则同 admin（计划决策 4），
// 但 LangResolver 内部按 app 名判断，api 恒走「lang 参数 > Accept-Language > 站点默认」。

return [
    // ：访问日志要包住应用分组里短路/抛出的响应，必须排第一（见 AccessLogSampler 类文档）
    \app\common\middleware\AccessLogSampler::class,
    \app\common\util\LangResolver::class,
    // ：旧入口 `api.php/*` 提前做 IP 封禁/降速判定（原因见该类文档：本分组先于全局的
    // `IpAccessGuard` 运行，而 `LegacyApiPhpDispatch` 会短路）。放在 LangResolver 之后，拒绝文案才有语言。
    \app\api\middleware\LegacyEntryIpGuard::class,
    // 多域名解析（阶段 14「SEO、静态化、多域名」计划任务包 14A，v11 取舍
    // 3）：把当前请求命中的域名绑定信息写入 $request->domainContext，供
    // 14B 页面缓存/14C SEO 数据读取。只在 api 应用生效，admin 不挂。
    \app\api\middleware\DomainResolve::class,
    // 阶段 19A「维护模式、安全响应头 / CSP、XSS 输入过滤接线」新增，独立
    // 一行追加，不重排以上既有条目，顺序理由同 app/web/middleware.php 的
    // 同名注释。
    \app\common\middleware\SecurityHeaders::class,
    \app\common\middleware\MaintenanceMode::class,
    // 防爬虫限频：只在 API 应用，开关默认全关。
    \app\common\middleware\AntiScrape::class,
    \app\common\middleware\XssInputFilter::class,
    // `api.php/<controller>` 字面量旧入口统一分流（阶段 19L「v10 旧入口
    // 兼容」计划批次一/二/三，验收方裁定路由方案），独立一行追加，不重排
    // 以上既有条目。放最后一条：不以 `api.php/` 开头的请求（含全部原生
    // `/api/*` 端点）第一步判断就不匹配、直接放行，先跑完前面几条中间件
    // 不影响其行为；命中时短路返回响应，后面没有更多中间件可跑。批次三
    // 起把原 `LegacyProvideAlias`（只分流 provide）泛化为本类，新增
    // `receive`/`timming`/`monitor` 三种分流。
    \app\api\middleware\LegacyApiPhpDispatch::class,
];
