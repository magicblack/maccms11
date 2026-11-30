<?php

declare(strict_types=1);

// admin 应用专属中间件（think-multi-app 'app' 分组，先于 think\middleware\LoadLangPack
// 执行，见 app\common\util\LangResolver 的类注释）。
//
// AdminAuditLogger（阶段 17「监控与安全」计划任务包 17A）排在本分组内，
// 包住全部路由级中间件（AdminAuth/AdminPermission）与控制器：$next()
// 返回时 Response 已经是最终结果，且 $request->authUser 已解析完毕，
// 见该类类文档。

return [
    // ：访问日志要包住应用分组里短路/抛出的响应，必须排第一（见 AccessLogSampler 类文档）
    \app\common\middleware\AccessLogSampler::class,
    \app\common\util\LangResolver::class,
    \app\admin\middleware\AdminAuditLogger::class,
    // 阶段 19A「维护模式、安全响应头 / CSP、XSS 输入过滤接线」新增。不挂
    // MaintenanceMode——后台不受维护模式影响，站长打开维护模式后仍要能
    // 登录后台关掉它。XssInputFilter 默认对 admin 不清洗
    // （security.xss_filter_admin 默认 false，见该类类文档），登记进来
    // 只是让站长可以按需打开。
    \app\common\middleware\SecurityHeaders::class,
    \app\common\middleware\XssInputFilter::class,
    // `admin.php`/`admin.php/<any>` 字面量旧入口 301 到 `/admin/`（阶段
    // 19L「v10 旧入口兼容」计划批次一，验收方裁定路由方案），独立一行
    // 追加，不重排以上既有条目。放最后一条：不以 `admin.php` 开头的请求
    // 第一步判断就不匹配、直接放行；命中时短路 301，不需要走 AdminAuditLogger
    // （GET 请求本就不在其 `LOGGED_METHODS` 内）。
    \app\admin\middleware\LegacyPathRedirect::class,
];
